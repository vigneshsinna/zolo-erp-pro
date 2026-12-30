<?php

declare(strict_types=1);

namespace App\Ai\Skills;

/**
 * Single source of truth for ERP customer master fields, section prompts,
 * completeness reporting, and deterministic natural-language parsing.
 * Mirrors /customer/create and /customer/{id}/edit without duplicating field lists.
 */
final class CustomerMasterSkill
{
    public const SKILL_ID = 'customer-master-setup';
    public const SKILL_VERSION = 1;
    public const CREATE_ACTION = 'setup.customer.create.v1';
    public const UPDATE_ACTION = 'setup.customer.update.v1';

    /**
     * Canonical ERP customer form sections and editable field metadata.
     *
     * @return array<string, array{label: string, skip_group: ?string, fields: array<string, string>, prompt: string}>
     */
    public function sections(): array
    {
        return [
            'identity' => [
                'label' => 'Customer Details',
                'skip_group' => null,
                'fields' => [
                    'name' => 'Name',
                    'customer_group_id' => 'Customer Group',
                    'company_name' => 'Company Name',
                    'type' => 'Type',
                ],
                'prompt' => 'What is the customer name?',
            ],
            'contact' => [
                'label' => 'Contact & Communication',
                'skip_group' => 'contact',
                'fields' => [
                    'phone_number' => 'Phone Number',
                    'wa_number' => 'WhatsApp Number',
                    'email' => 'Email',
                ],
                'prompt' => 'What contact details should I save? Phone Number, WhatsApp Number, and Email are required in the ERP customer form.',
            ],
            'billing_tax' => [
                'label' => 'Billing Address & GSTIN',
                'skip_group' => 'address',
                'fields' => [
                    'gst_registration_type' => 'GST Registration',
                    'tax_no' => 'GSTIN',
                    'address' => 'Address',
                    'city' => 'City',
                    'state' => 'State',
                    'postal_code' => 'Postal Code',
                    'country' => 'Country',
                ],
                'prompt' => 'What are their billing address and GST details? Address, City, State, Postal Code, and Country are required. Choose GST Registered (with 15-character GSTIN) or Unregistered.',
            ],
            'credit_terms' => [
                'label' => 'Credit Terms & Accounts',
                'skip_group' => 'credit',
                'fields' => [
                    'credit_limit' => 'Credit Limit',
                    'credit_days' => 'Credit Days',
                    'search_alias' => 'Search Alias',
                ],
                'prompt' => 'What credit limit and credit days apply? Enter 0 for unlimited credit or immediate due. Search alias is optional.',
            ],
        ];
    }

    /** @return list<string> */
    public function allowedFields(): array
    {
        $fields = [];
        foreach ($this->sections() as $section) {
            foreach (array_keys($section['fields']) as $field) {
                $fields[] = $field;
            }
        }

        return $fields;
    }

    /** @return array<string, string> */
    public function fieldLabels(): array
    {
        $labels = [];
        foreach ($this->sections() as $section) {
            foreach ($section['fields'] as $field => $label) {
                $labels[$field] = $label;
            }
        }

        return $labels;
    }

    /** @return array{id: string, version: int} */
    public function auditMetadata(): array
    {
        return ['id' => self::SKILL_ID, 'version' => self::SKILL_VERSION];
    }

    /**
     * Summarize missing ERP customer profile fields for previews and prompts.
     *
     * @param array<string, mixed> $slots
     * @return array{missing_required: list<string>, missing_optional: list<string>, summary: string, is_complete: bool}
     */
    public function missingDetails(array $slots): array
    {
        $missingRequired = [];
        $missingOptional = [];

        if ($this->isBlank($slots['name'] ?? null)) {
            $missingRequired[] = 'Name';
        }
        if ($this->isBlank($slots['customer_group_id'] ?? null)) {
            $missingRequired[] = 'Customer Group';
        }
        if ($this->isBlank($slots['phone_number'] ?? null)) {
            $missingRequired[] = 'Phone Number';
        }
        if ($this->isBlank($slots['wa_number'] ?? null)) {
            $missingRequired[] = 'WhatsApp Number';
        }
        if ($this->isBlank($slots['email'] ?? null)) {
            $missingRequired[] = 'Email';
        }

        $gstStatus = \App\Support\CustomerProfileValidator::resolveRegistrationType($slots);
        if ($gstStatus !== 'unregistered' && $this->isBlank($slots['tax_no'] ?? null)) {
            $missingRequired[] = 'GSTIN';
        }

        foreach ([
            'address' => 'Address',
            'city' => 'City',
            'state' => 'State',
            'postal_code' => 'Postal Code',
            'country' => 'Country',
        ] as $addrKey => $addrLabel) {
            if ($this->isBlank($slots[$addrKey] ?? null)) {
                $missingRequired[] = $addrLabel;
            }
        }

        if (!array_key_exists('credit_limit', $slots) || $slots['credit_limit'] === null || $slots['credit_limit'] === '') {
            $missingRequired[] = 'Credit Limit';
        }
        if (!array_key_exists('credit_days', $slots) || $slots['credit_days'] === null || $slots['credit_days'] === '') {
            $missingRequired[] = 'Credit Days';
        }
        if ($this->isBlank($slots['search_alias'] ?? null)) {
            $missingOptional[] = 'Search Alias';
        }

        $all = array_values(array_merge($missingRequired, $missingOptional));

        return [
            'missing_required' => $missingRequired,
            'missing_optional' => $missingOptional,
            'summary' => implode(', ', $all),
            'is_complete' => $all === [],
        ];
    }

    /**
     * Return the next schema-driven section question for customer creation or update.
     *
     * @param array<string, mixed> $slots
     */
    public function nextQuestion(array $slots, string $mode = 'create'): ?string
    {
        $sections = $this->sections();
        $skipped = $slots['_conversation_skips'] ?? [];
        if (!is_array($skipped)) {
            $skipped = [];
        }

        if ($mode === 'create' && $this->isBlank($slots['name'] ?? null)) {
            return $sections['identity']['prompt'];
        }

        if (!in_array('contact', $skipped, true)
            && $this->isBlank($slots['phone_number'] ?? null)
            && $this->isBlank($slots['email'] ?? null)) {
            return $sections['contact']['prompt'];
        }

        if (!in_array('address', $skipped, true)
            && ($this->isBlank($slots['address'] ?? null)
                || $this->isBlank($slots['city'] ?? null)
                || $this->isBlank($slots['state'] ?? null)
                || $this->isBlank($slots['postal_code'] ?? null))) {
            return $sections['billing_tax']['prompt'];
        }

        if (!in_array('tax', $skipped, true)
            && ($slots['_conversation_gst_status'] ?? null) === null
            && $this->isBlank($slots['tax_no'] ?? null)) {
            return 'Is this customer GST registered or unregistered? If registered, please share their 15-character GSTIN.';
        }

        if (($slots['_conversation_gst_status'] ?? null) === 'registered'
            && $this->isBlank($slots['tax_no'] ?? null)) {
            return 'You marked this customer as GST registered. Please share their GSTIN or say "unregistered".';
        }

        if (!in_array('credit', $skipped, true)
            && $this->isBlank($slots['credit_limit'] ?? null)
            && (!array_key_exists('credit_days', $slots) || $slots['credit_days'] === null || $slots['credit_days'] === '')
            && $this->isBlank($slots['search_alias'] ?? null)) {
            return $sections['credit_terms']['prompt'];
        }

        return null;
    }

    /**
     * Parse explicit GST registration status from natural user replies.
     *
     * @return 'registered'|'unregistered'|'unknown'|null
     */
    public function parseGstStatus(string $message, bool $hasTaxNo = false): ?string
    {
        if (preg_match('/\b(?:unregistered|not\s+(?:gst\s+)?registered)\b/iu', $message)) {
            return 'unregistered';
        }
        if (preg_match('/\b(?:no\s+gstin|no\s+tax\s+no)\b/iu', $message)) {
            return 'unknown';
        }
        if (preg_match('/\bgst\s+registered\b/iu', $message) || $hasTaxNo) {
            return 'registered';
        }

        return null;
    }

    /** @return list<string> */
    public function skipGroups(string $message): array
    {
        $trimmed = trim($message);
        if (preg_match('/^skip\s+(?:all\s+|the\s+)?(?:optional|remaining)(?:\s+details)?[.!]?$/i', $trimmed)) {
            return ['contact', 'address', 'tax', 'credit'];
        }

        return match (true) {
            (bool) preg_match('/^skip\s+(?:the\s+)?contact(?:\s+details)?[.!]?$/i', $trimmed) => ['contact'],
            (bool) preg_match('/^skip\s+(?:the\s+)?(?:address|billing)(?:\s+details)?[.!]?$/i', $trimmed) => ['address'],
            (bool) preg_match('/^skip\s+(?:the\s+)?(?:gst|tax|gstin)[.!]?$/i', $trimmed) => ['tax'],
            (bool) preg_match('/^skip\s+(?:the\s+)?credit(?:\s+terms)?[.!]?$/i', $trimmed) => ['credit'],
            default => [],
        };
    }

    /**
     * Deterministically parse customer field assignments from natural user text.
     *
     * @return array<string, mixed>
     */
    public function parseDetails(string $message, bool $needsName = false): array
    {
        $fields = [
            'customer name' => 'name',
            'name' => 'name',
            'company name' => 'company_name',
            'customer type' => 'type',
            'type' => 'type',
            'phone number' => 'phone_number',
            'phone' => 'phone_number',
            'mobile' => 'phone_number',
            'whatsapp number' => 'wa_number',
            'whatsapp' => 'wa_number',
            'wa number' => 'wa_number',
            'e-mail' => 'email',
            'email' => 'email',
            'gst registration' => 'gst_registration_type',
            'gst status' => 'gst_registration_type',
            'gstin' => 'tax_no',
            'gst number' => 'tax_no',
            'gst' => 'tax_no',
            'tax no' => 'tax_no',
            'address' => 'address',
            'city' => 'city',
            'state' => 'state',
            'postal code' => 'postal_code',
            'pin code' => 'postal_code',
            'pincode' => 'postal_code',
            'pin' => 'postal_code',
            'zip' => 'postal_code',
            'country' => 'country',
            'credit limit' => 'credit_limit',
            'credit days' => 'credit_days',
            'search alias' => 'search_alias',
            'alias' => 'search_alias',
        ];

        $labels = implode('|', array_keys($fields));
        $pattern = '/(?:^|[.;,\n]\s*|\s+and\s+|\s+)(?:and\s+)?(?:change\s+(?:the\s+)?|set\s+|update\s+)?(' . $labels . ')\b(?:\s*[:=]\s*|\s+(?:is|to)\s+|\s+)/iu';
        preg_match_all($pattern, $message, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        $changes = [];
        foreach ($matches as $index => [$match, $label]) {
            $start = $match[1] + strlen($match[0]);
            $end = $matches[$index + 1][0][1] ?? strlen($message);
            $value = trim(substr($message, $start, $end - $start), " \t\n\r.;,");
            $value = trim((string) preg_replace('/(?:[,.;\s]+(?:unregistered|not\s+(?:gst\s+)?registered|gst\s+registered|no\s+gstin|no\s+tax\s+no))+$/iu', '', $value), " \t\n\r.;,");
            $key = $fields[strtolower($label[0])];

            if ($value === '') {
                continue;
            }
            if ($key === 'credit_days') {
                if (preg_match('/^(\d+)(?:\s*days?)?$/i', $value, $dm)) {
                    $changes[$key] = (int) $dm[1];
                }
                continue;
            }
            if ($key === 'credit_limit') {
                $cleanNum = str_replace([',', '₹', 'INR', 'Rs.', 'Rs', ' '], '', $value);
                if (is_numeric($cleanNum)) {
                    $changes[$key] = number_format((float) $cleanNum, 2, '.', '');
                }
                continue;
            }
            if ($key === 'gst_registration_type') {
                $normalized = strtolower($value);
                if (str_contains($normalized, 'unreg')) {
                    $changes[$key] = 'unregistered';
                    $changes['tax_no'] = null;
                } elseif (str_contains($normalized, 'reg')) {
                    $changes[$key] = 'registered';
                }
                continue;
            }
            $changes[$key] = $key === 'tax_no' ? strtoupper($value) : $value;
        }

        if (preg_match('/\b(?:no\s+gstin|skip\s+gstin|remove\s+gstin|no\s+tax\s+no)\b/i', $message)) {
            $changes['tax_no'] = null;
        }

        if ($changes === []
            && $needsName
            && preg_match('/^[\p{L}\p{N}][\p{L}\p{N} &.,\x27()-]{1,180}$/uD', trim($message))
            && !preg_match('/^(?:resume|continue|edit|calculate|create|add|skip|cancel|preview)\b/i', trim($message))) {
            $changes['name'] = trim($message);
        }

        return $changes;
    }

    /**
     * Deterministically parse natural-language customer rename/update/completion commands.
     * Never matches standalone read-only queries.
     *
     * @return array{target_name: string, changes: array<string, mixed>, mode: string}|null
     */
    public function parseCorrectionIntent(string $message): ?array
    {
        $text = trim($message);
        if ($text === '' || preg_match('/^(?:show|list|how\s+much|what|who|where|when|why|receivables|payables|stock|sales\s+summary|trial\s+balance|balance\s+sheet|profit)\b/i', $text)) {
            return null;
        }

        // Pattern 1a: "customer name is wrong for X, it should be changed to Y"
        if (preg_match('/^(?:the\s+)?customer\s+name\s+(?:is\s+)?wrong\s+(?:for|of)\s+([^\r\n,.;]{1,120}?)\s*[,.;]?\s*(?:it\s+)?(?:should|must|needs?\s+to)\s+be\s+(?:changed|updated|renamed|corrected)\s+to\s+([^\r\n]{1,120}?)[.!?]?$/iu', $text, $m)) {
            $target = $this->cleanName($m[1]);
            $newName = $this->cleanName($m[2]);
            if ($target !== '' && $newName !== '') {
                return ['target_name' => $target, 'changes' => ['name' => $newName], 'mode' => 'rename'];
            }
        }

        // Pattern 1b: "Can you change/update/correct/rename [the] [customer] [name] [for|of] X to Y?"
        if (preg_match('/^(?:(?:can|could|would)\s+you\s+)?(?:please\s+)?(?:change|update|correct|rename)\s+(?:the\s+)?customer\s+(?:name\s+(?:for|of)\s+|(?:for|of)\s+)?([^\r\n]{1,120}?)\s+to\s+([^\r\n]{1,120}?)[.!?]?$/iu', $text, $m)) {
            $target = $this->cleanName($m[1]);
            $newName = $this->cleanName($m[2]);
            if ($target !== '' && $newName !== '' && !preg_match('/\b(?:phone|mobile|whatsapp|email|gstin|gst|address|city|state|postal|pin|credit|alias)\b/i', $target)) {
                return ['target_name' => $target, 'changes' => ['name' => $newName], 'mode' => 'rename'];
            }
        }

        // Pattern 1c: "X should be changed/renamed/corrected to Y" (explicit customer mention)
        if (preg_match('/^(?:customer\s+)?([^\r\n,.;]{2,120}?)\s+should\s+be\s+(?:changed|updated|renamed|corrected)\s+to\s+([^\r\n]{1,120}?)[.!?]?$/iu', $text, $m)) {
            $target = $this->cleanName($m[1]);
            $newName = $this->cleanName($m[2]);
            if ($target !== '' && $newName !== '' && stripos($text, 'customer') !== false) {
                return ['target_name' => $target, 'changes' => ['name' => $newName], 'mode' => 'rename'];
            }
        }

        // Pattern 2: "update/edit/change/set [field] for [customer] X to Y"
        if (preg_match('/^(?:(?:can|could|would)\s+you\s+)?(?:please\s+)?(?:update|edit|change|set|add)\s+(?:the\s+)?(phone(?:\s+number)?|mobile|whatsapp(?:\s+number)?|wa\s+number|email|e-mail|gstin|gst(?:\s+number)?|tax\s+no|address|city|state|postal\s+code|pincode|pin\s+code|pin|country|credit\s+limit|credit\s+days|search\s+alias|alias|company\s+name)\s+(?:for|of)\s+(?:customer\s+)?([^\r\n:,;]{1,120}?)\s+(?:to|as|is)\s+([^\r\n]{1,200}?)[.!?]?$/iu', $text, $m)) {
            $parsed = $this->parseDetails($m[1] . ' ' . $m[3]);
            $target = $this->cleanName($m[2]);
            if ($target !== '' && $parsed !== []) {
                return ['target_name' => $target, 'changes' => $parsed, 'mode' => 'update'];
            }
        }

        // Pattern 3: "update/edit/complete/fill [customer] details for X [: , ...] [details]"
        if (preg_match('/^(?:(?:can|could|would)\s+you\s+)?(?:please\s+)?(?:update|edit|complete|fill)\s+(?:the\s+)?customer(?:\s+details)?\s+(?:for|of)\s+([^\r\n:,;]{1,120}?)(?:\s*[:;,]\s*([^\r\n]+))?[.!?]?$/iu', $text, $m)) {
            $target = $this->cleanName($m[1]);
            $tail = trim($m[2] ?? '');
            $changes = $tail !== '' ? $this->parseDetails($tail) : [];
            if ($target !== '') {
                return [
                    'target_name' => $target,
                    'changes' => $changes,
                    'mode' => $changes !== [] ? 'update' : 'complete',
                ];
            }
        }

        // Pattern 4: "complete/edit/update customer X"
        if (preg_match('/^(?:(?:can|could|would)\s+you\s+)?(?:please\s+)?(?:complete|edit|update)\s+customer\s+([^\r\n:,;]{2,120}?)(?:\s*[:;,]\s*([^\r\n]+))?[.!?]?$/iu', $text, $m)) {
            $target = $this->cleanName($m[1]);
            $tail = trim($m[2] ?? '');
            $changes = $tail !== '' ? $this->parseDetails($tail) : [];
            if ($target !== '' && !in_array(strtolower($target), ['details', 'draft', 'proposal', 'record'], true)) {
                return [
                    'target_name' => $target,
                    'changes' => $changes,
                    'mode' => $changes !== [] ? 'update' : 'complete',
                ];
            }
        }

        return null;
    }

    private function cleanName(string $raw): string
    {
        return trim($raw, " \t\n\r\"'“”‘’.,;:");
    }

    private function isBlank(mixed $value): bool
    {
        return $value === null || (is_string($value) && trim($value) === '');
    }
}
