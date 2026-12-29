<?php

declare(strict_types=1);

namespace App\Ai\Deterministic;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Skills\CustomerMasterSkill;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deterministic, read-only, company-scoped ERP master-reference and field-help lookup.
 * Answers mid-workflow questions (e.g. "what is Customer group id?") without spending
 * model tokens or mutating any active draft or optical batch.
 */
final class MasterReferenceHelp
{
    public static function match(string $utterance): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $utterance));
        if ($text === '' || mb_strlen($text) > 200) {
            return null;
        }

        // Never swallow write, approval, or mutation requests.
        if (preg_match('/\b(?:create|add|edit|update|change|rename|delete|remove|approve|post|prepare|draft|record|set|assign|pay|send)\b/iu', $text)) {
            return null;
        }

        if (preg_match('/^(?:what\s+(?:is|are)|which|show|list|get|display|explain)\b.*\bcustomer\s+groups?(?:\s+id)?\b\??$/iu', $text)
            || preg_match('/^customer\s+groups?(?:\s+id)?\??$/iu', $text)) {
            return 'customer_groups';
        }

        if (preg_match('/^(?:what\s+(?:is|are)|which|show|list|get|display|explain)\b.*\bwarehouses?\b\??$/iu', $text)) {
            return 'warehouses';
        }

        if (preg_match('/^(?:what|which|explain|list|show)\b.*\b(?:customer\s+(?:fields|details|required|mandatory|optional)|required\s+(?:customer\s+)?details|gstin|gst\s+(?:status|registered|unregistered)|unregistered\s+customer|postal\s+code|pin\s*code|credit\s+(?:terms|limit|days)|search\s+alias)\b/iu', $text)) {
            return match (true) {
                (bool) preg_match('/\b(?:gstin|gst\s+(?:status|registered|unregistered)|unregistered\s+customer)\b/iu', $text) => 'customer_gst',
                (bool) preg_match('/\bcredit\s+(?:terms|limit|days)\b/iu', $text) => 'customer_credit',
                (bool) preg_match('/\b(?:postal\s+code|pin\s*code)\b/iu', $text) => 'customer_address',
                (bool) preg_match('/\bsearch\s+alias\b/iu', $text) => 'search_alias',
                default => 'customer_fields',
            };
        }

        return null;
    }

    /**
     * @return array{message: string, answer_status: string, facts: array<int, array<string, mixed>>, sources: array<string, array{title: string, href: string}>}
     */
    public static function answer(AiPrincipal $principal, string $topic): array
    {
        return match ($topic) {
            'customer_groups' => self::customerGroups($principal),
            'warehouses' => self::warehouses($principal),
            'customer_gst' => [
                'message' => 'GSTIN / Tax Number is optional for unregistered customers. Say "unregistered" when the customer is not GST registered, or say "GST registered" and provide their 15-character GSTIN (validated for format and checksum).',
                'answer_status' => 'verified',
                'facts' => [],
                'sources' => [],
            ],
            'customer_credit' => [
                'message' => 'Credit Limit (₹) caps outstanding receivables allowed for the customer; Credit Days sets default invoice due days (0 means due immediately). Both are optional profile fields on the ERP customer record.',
                'answer_status' => 'verified',
                'facts' => [],
                'sources' => [],
            ],
            'customer_address' => [
                'message' => 'Billing address fields are Address, City, State, Postal Code (PIN code), and Country (defaults to India). Providing State and PIN helps accurate GST place-of-supply and dispatch labels.',
                'answer_status' => 'verified',
                'facts' => [],
                'sources' => [],
            ],
            'search_alias' => [
                'message' => 'Search Alias is an optional short lookup code (e.g. AG-BUYER, TIR-01) used to find the party faster on voucher and billing desks.',
                'answer_status' => 'verified',
                'facts' => [],
                'sources' => [],
            ],
            default => self::customerFields(),
        };
    }

    /**
     * @return array{message: string, answer_status: string, facts: array<int, array<string, mixed>>, sources: array<string, array{title: string, href: string}>}
     */
    private static function customerGroups(AiPrincipal $principal): array
    {
        $rows = Schema::hasTable('customer_groups')
            ? DB::table('customer_groups')
                ->where('company_id', $principal->companyId)
                ->where('is_active', true)
                ->orderBy('id')
                ->limit(25)
                ->get(['id', 'name'])
            : collect();

        $intro = 'Customer Group classifies customers for pricing, discount plans, and reporting. It is required when creating a new customer in ERP.';
        if ($rows->isEmpty()) {
            return [
                'message' => $intro . ' No active customer groups were found for this company. Create or activate one under Parties → Customer Groups.',
                'answer_status' => 'no_data',
                'facts' => [],
                'sources' => ['/customer_group' => ['title' => 'Customer Groups', 'href' => '/customer_group']],
            ];
        }

        $list = $rows->map(static fn ($g): string => "{$g->name} (#{$g->id})")->implode(', ');

        return [
            'message' => "{$intro}\nActive customer groups for your company: {$list}. You can reply with the group name (for example, \"{$rows->first()->name}\") in the active register.",
            'answer_status' => 'verified',
            'facts' => [[
                'tool' => 'erp.master_reference.customer_groups',
                'data' => $rows->map(static fn ($g): array => ['id' => (int) $g->id, 'name' => (string) $g->name])->all(),
                'reconciled' => true,
            ]],
            'sources' => ['/customer_group' => ['title' => 'Customer Groups', 'href' => '/customer_group']],
        ];
    }

    /**
     * @return array{message: string, answer_status: string, facts: array<int, array<string, mixed>>, sources: array<string, array{title: string, href: string}>}
     */
    private static function warehouses(AiPrincipal $principal): array
    {
        $rows = Schema::hasTable('warehouses')
            ? DB::table('warehouses')
                ->where('company_id', $principal->companyId)
                ->where('branch_id', $principal->branchId)
                ->where('is_active', true)
                ->where('is_quarantine', false)
                ->whereNull('external_job_order_id')
                ->orderBy('id')
                ->limit(25)
                ->get(['id', 'name'])
            : collect();

        if ($rows->isEmpty()) {
            return [
                'message' => 'No active sales warehouses were found for your current branch.',
                'answer_status' => 'no_data',
                'facts' => [],
                'sources' => [],
            ];
        }

        $list = $rows->map(static fn ($w): string => "{$w->name} (#{$w->id})")->implode(', ');

        return [
            'message' => "Active warehouses in your current branch: {$list}.",
            'answer_status' => 'verified',
            'facts' => [[
                'tool' => 'erp.master_reference.warehouses',
                'data' => $rows->map(static fn ($w): array => ['id' => (int) $w->id, 'name' => (string) $w->name])->all(),
                'reconciled' => true,
            ]],
            'sources' => [],
        ];
    }

    /**
     * @return array{message: string, answer_status: string, facts: array<int, array<string, mixed>>, sources: array<string, array{title: string, href: string}>}
     */
    private static function customerFields(): array
    {
        $sections = app(CustomerMasterSkill::class)->sections();
        $lines = [
            'ERP customer form fields (matching Parties → Customers):',
            '- Required to stage a new customer: Name, Customer Group, Phone Number (plus GSTIN only if marked GST registered).',
        ];
        foreach ($sections as $section) {
            $lines[] = '- ' . $section['label'] . ': ' . implode(', ', array_values($section['fields'])) . '.';
        }
        $lines[] = 'Say "unregistered" if the customer has no GSTIN, share any address/PIN/country/credit terms you want stored, or say "skip optional" to proceed with required fields only. Your active draft stays untouched.';

        return [
            'message' => implode("\n", $lines),
            'answer_status' => 'verified',
            'facts' => [],
            'sources' => [],
        ];
    }
}
