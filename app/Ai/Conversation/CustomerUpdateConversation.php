<?php

declare(strict_types=1);

namespace App\Ai\Conversation;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\DTOs\WorkflowTaskContext;
use App\Ai\Requirements\CustomerUpdateRequirementsProvider;
use App\Ai\Services\ActionProposalService;
use App\Ai\Services\ActionSecurity;
use App\Ai\Services\TaskCorrectionService;
use App\Ai\Services\WorkflowTaskStateService;
use App\Ai\Skills\CustomerMasterSkill;
use App\Models\Customer;
use App\Services\Platform\CompanyContext;
use Illuminate\Support\Facades\DB;

/**
 * Governed conversational workflow for updating and completing existing ERP customers.
 * Uses setup.customer.update.v1 with customers-edit permission and explicit approval.
 */
final class CustomerUpdateConversation
{
    public const KEY = CustomerUpdateRequirementsProvider::KEY;

    public function startFromIntent(
        AiPrincipal $principal,
        string $threadId,
        array $intent,
    ): array {
        app(ActionSecurity::class)->definition(self::KEY, $principal);
        $target = trim((string) ($intent['target_name'] ?? ''));

        $exact = Customer::where('company_id', $principal->companyId)
            ->where('is_active', true)
            ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($target)])
            ->get(['id', 'name', 'city']);

        $matches = $exact->isNotEmpty()
            ? $exact
            : Customer::where('company_id', $principal->companyId)
                ->where('is_active', true)
                ->where('name', 'like', '%' . addcslashes($target, '%_\\') . '%')
                ->limit(10)
                ->get(['id', 'name', 'city']);

        if ($matches->isEmpty()) {
            return [
                'status' => 'needs_input',
                'action_key' => self::KEY,
                'skill' => app(CustomerMasterSkill::class)->auditMetadata(),
                'message' => "No active customer matched \"{$target}\" in this company. Check the spelling or choose the customer in Parties.",
                'can_prepare_proposal' => false,
            ];
        }

        if ($matches->count() > 1) {
            $options = $matches->map(static fn (Customer $c): string => trim($c->name . ($c->city ? " · {$c->city}" : '') . " #{$c->id}"))->implode('; ');
            return [
                'status' => 'needs_input',
                'action_key' => self::KEY,
                'skill' => app(CustomerMasterSkill::class)->auditMetadata(),
                'message' => "Multiple customers matched \"{$target}\": {$options}. Specify the exact customer name to update.",
                'can_prepare_proposal' => false,
            ];
        }

        $customer = Customer::where('company_id', $principal->companyId)
            ->where('is_active', true)
            ->findOrFail($matches->first()->id);

        $state = app(WorkflowTaskStateService::class);
        $task = $state->createTask(
            new WorkflowTaskContext(
                $principal,
                new CompanyContext($principal->companyId, $principal->branchId, $principal->financialYearId),
                threadId: $threadId,
            ),
            self::KEY,
            initialSlots: ['customer_id' => (int) $customer->id],
        );

        return $this->applyTurn($principal, $task, $customer, (array) ($intent['changes'] ?? []), [], null, false, false);
    }

    public function reply(AiPrincipal $principal, array $task, string $message): ?array
    {
        app(ActionSecurity::class)->definition(self::KEY, $principal);
        $slots = json_decode($task['slots_json'], true, flags: JSON_THROW_ON_ERROR);
        $customerId = (int) ($slots['customer_id'] ?? 0);
        $customer = Customer::where('company_id', $principal->companyId)
            ->where('is_active', true)
            ->find($customerId);

        if (!$customer) {
            return $this->result($task, 'needs_input', 'The selected customer is no longer active in this company.');
        }

        $skill = app(CustomerMasterSkill::class);
        $cancel = (bool) preg_match('/^cancel(?:\s+(?:this\s+|the\s+)?customer(?:\s+update|\s+draft)?)?[.!]?$/i', trim($message));
        $preview = (bool) preg_match('/^(?:show\s+|prepare\s+)?preview(?:\s+(?:the\s+)?customer(?:\s+update|\s+proposal)?)?[.!]?$/i', trim($message));
        $skipGroups = $skill->skipGroups($message);
        $gstStatus = null;
        $changes = $cancel || $preview ? [] : $skill->parseDetails($message, false);

        if (!$cancel && !$preview && $changes === [] && $skipGroups === []) {
            $intent = $skill->parseCorrectionIntent($message);
            if ($intent !== null && $intent['changes'] !== []) {
                $changes = $intent['changes'];
            }
        }

        if (preg_match('/\b(?:unregistered|not\s+(?:gst\s+)?registered)\b/i', $message)) {
            $gstStatus = 'unregistered';
            $changes['tax_no'] = null;
        } elseif (preg_match('/\b(?:no\s+gstin|no\s+tax\s+no)\b/i', $message)) {
            $gstStatus = 'unknown';
            $changes['tax_no'] = null;
        } elseif (preg_match('/\bgst\s+registered\b/i', $message) || !empty($changes['tax_no'])) {
            $gstStatus = 'registered';
        }

        if (!$cancel && !$preview && $changes === [] && $skipGroups === [] && $gstStatus === null
            && !preg_match('/^(?:resume|continue|edit)(?:\s+(?:the\s+)?customer(?:\s+update|\s+draft)?)?[.!]?$/i', trim($message))) {
            return null;
        }

        return $this->applyTurn($principal, $task, $customer, $changes, $skipGroups, $gstStatus, $cancel, $preview);
    }

    /**
     * @param array<string, mixed> $changes
     * @param list<string> $skipGroups
     */
    private function applyTurn(
        AiPrincipal $principal,
        array $task,
        Customer $customer,
        array $changes,
        array $skipGroups,
        ?string $gstStatus,
        bool $cancel,
        bool $preview,
    ): array {
        $state = app(WorkflowTaskStateService::class);
        $corrections = app(TaskCorrectionService::class);
        $skill = app(CustomerMasterSkill::class);
        $slots = json_decode($task['slots_json'], true, flags: JSON_THROW_ON_ERROR);

        if (!empty($task['linked_proposal_id']) && ($cancel || $changes !== [] || $gstStatus !== null)) {
            $proposals = app(ActionProposalService::class);
            $proposal = $proposals->getOwned($principal, $task['linked_proposal_id']);
            if (in_array($proposal['status'], ['pending', 'approved'], true)) {
                $proposals->reject($principal, $proposal['id'], (int) $proposal['version']);
            }
            DB::table('ai_workflow_tasks')
                ->where('id', $task['id'])
                ->where('actor_id', $principal->actorId)
                ->update(['linked_proposal_id' => null]);
            $task['linked_proposal_id'] = null;
        }

        if ($cancel) {
            $task = $state->updateTaskState($principal, $task['id'], (int) $task['revision'], $slots, status: 'cancelled');
            return $this->result($task, 'cancelled', "Customer update draft for {$customer->name} cancelled. No ERP records changed.");
        }

        $patch = [];
        foreach ($changes as $field => $value) {
            if ($value === null) {
                continue;
            }
            $patch[] = ['field' => $field, 'value' => $value, 'confirmation' => 'user_edited'];
        }

        $applied = $corrections->applyCorrections($principal, $task['id'], (int) $task['revision'], $patch);
        $task = $applied['task'];
        $currentSlots = json_decode($task['slots_json'], true, flags: JSON_THROW_ON_ERROR);

        if ($skipGroups !== [] || $gstStatus !== null) {
            $skipped = array_values(array_unique(array_merge(
                (array) ($currentSlots['_conversation_skips'] ?? []),
                $skipGroups,
            )));
            $currentSlots['_conversation_skips'] = $skipped;
            if ($gstStatus !== null) {
                $currentSlots['_conversation_gst_status'] = $gstStatus;
            }
            $task = $state->updateTaskState(
                $principal,
                $task['id'],
                (int) $task['revision'],
                $currentSlots,
                patch: [['field' => 'conversation_metadata', 'value' => ['skipped_groups' => $skipGroups, 'gst_status' => $gstStatus]]],
            );
        }

        $projected = $this->projectedAttributes($customer, $currentSlots);
        $missing = $skill->missingDetails($projected);

        $issue = $applied['evaluation']->firstBlockingIssue();
        if ($issue !== null && !$preview && $changes !== []) {
            return $this->result($task, 'needs_input', $issue->reason);
        }

        $hasUpdates = false;
        foreach ($skill->allowedFields() as $field) {
            if (array_key_exists($field, $currentSlots) && $currentSlots[$field] !== null && $currentSlots[$field] !== '') {
                $hasUpdates = true;
                break;
            }
        }

        if (($hasUpdates && $issue === null) || ($preview && $issue === null)) {
            $prepared = $corrections->prepareProposal($principal, $task, $applied['evaluation']);
            $summary = $this->describeChanges($customer, $projected, $skill);
            $missingText = $missing['summary'] !== ''
                ? " Still missing: {$missing['summary']}. Reply with any extra details before approving, or click Approve & Update."
                : ' All key customer fields are filled. Review and click Approve & Update.';

            return array_replace($prepared, [
                'skill' => $skill->auditMetadata(),
                'missing_details' => $missing['summary'],
                'message' => "Prepared update proposal for Customer #{$customer->id} ({$summary}).{$missingText}",
            ]);
        }

        if ($preview && $issue !== null) {
            return $this->result($task, 'needs_input', $issue->reason);
        }

        $next = $skill->nextQuestion($projected, 'update');
        if ($next !== null) {
            return $this->result(
                $task,
                'needs_input',
                "Updating Customer #{$customer->id} ({$customer->name}). {$next}"
            );
        }

        return $this->result(
            $task,
            'needs_input',
            "Updating Customer #{$customer->id} ({$customer->name}). Share any fields to change (e.g., name, phone, email, GSTIN, address, credit days), or say \"cancel\"."
        );
    }

    /**
     * @param array<string, mixed> $slots
     * @return array<string, mixed>
     */
    private function projectedAttributes(Customer $customer, array $slots): array
    {
        $skill = app(CustomerMasterSkill::class);
        $projected = [];
        foreach ($skill->allowedFields() as $field) {
            $projected[$field] = $slots[$field] ?? $customer->{$field};
        }
        $projected['_conversation_skips'] = $slots['_conversation_skips'] ?? [];
        $projected['_conversation_gst_status'] = $slots['_conversation_gst_status'] ?? null;

        return $projected;
    }

    /**
     * @param array<string, mixed> $projected
     */
    private function describeChanges(Customer $customer, array $projected, CustomerMasterSkill $skill): string
    {
        $labels = $skill->fieldLabels();
        $parts = [];
        foreach ($skill->allowedFields() as $field) {
            $before = (string) ($customer->{$field} ?? '');
            $after = (string) ($projected[$field] ?? '');
            if ($before !== $after) {
                $parts[] = ($labels[$field] ?? $field) . ': ' . ($before !== '' ? $before : 'empty') . ' -> ' . $after;
            }
        }

        return implode('; ', $parts);
    }

    private function result(array $task, string $status, string $message): array
    {
        return [
            'status' => $status,
            'task_id' => $task['id'],
            'task_revision' => (int) $task['revision'],
            'action_key' => self::KEY,
            'skill' => app(CustomerMasterSkill::class)->auditMetadata(),
            'message' => $message,
        ];
    }
}
