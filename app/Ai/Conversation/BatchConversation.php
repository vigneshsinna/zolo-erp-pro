<?php

declare(strict_types=1);

namespace App\Ai\Conversation;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Knowledge\IndustryContextResolver;
use App\Ai\Multimodal\Services\OpticalRegisterSales;
use App\Ai\Planning\BatchDependencies;
use App\Ai\Services\ActionProposalService;
use App\Ai\Services\ActionSecurity;
use App\Ai\Services\ActionReadinessService;
use App\Ai\Services\PrepareOperationGuard;
use App\Ai\Skills\CustomerMasterSkill;
use App\Ai\Schemas\CreateCustomerInputSchema;
use App\Models\AiMediaAsset;
use App\Models\AiMediaExtraction;
use App\Models\AiMediaProcessingTask;
use App\Models\Customer;
use App\Services\Commercial\CommercialPermission;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Task-local, deterministic answers. No free-text approval or posting. */
final class BatchConversation
{
    public const CORRECTABLE_FIELDS = [
        'customer_name', 'route',
        'RE.sph', 'RE.cyl', 'RE.axis', 'RE.qty', 'RE.rate', 'RE.query', 'RE.finish', 'RE.identity',
        'LE.sph', 'LE.cyl', 'LE.axis', 'LE.qty', 'LE.rate', 'LE.query', 'LE.finish', 'LE.identity',
    ];

    public function __construct(
        private readonly BatchDependencies $dependencies,
        private readonly ActionProposalService $proposals,
    ) {}

    public function turn(AiPrincipal $actor, string $id, array $input, array $draftOps = []): array
    {
        $owned = app(\App\Ai\Multimodal\Services\MediaProcessingTaskService::class)->findOwnedTask($actor, $id);
        if (!empty($owned->result_ref_json['intake']['waiting'])) {
            $this->dependencies->resume($actor, $id);
        }
        return DB::transaction(function () use ($actor, $id, $input, $draftOps) {
            $task = $this->dependencies->locked($actor, $id);
            $ref = $task->result_ref_json;
            $state = $ref['intake'];
            $orders = $task->extraction->extracted_json['optical_orders'] ?? [];
            // Keep OCR unchanged. Apply corrections only to the current projection.
            $context = app(ActionSecurity::class)->context($actor);
            abort_unless($orders && config('ai_business_knowledge.opticals_enabled')
                && config('ai_multimodal.allow_direct_sales_invoice')
                && app(IndustryContextResolver::class)->isOptical($context), 403);
            app(PrepareOperationGuard::class)->assertAllowed($actor, OpticalRegisterSales::ACTION, 'internal');

            // Verify optional voice confirmation strictly inside tenant/actor scope.
            if (isset($input['voice_confirmation'])) {
                $vc = $input['voice_confirmation'];
                $voiceAsset = AiMediaAsset::query()
                    ->where('id', $vc['media_id'])
                    ->where('company_id', $actor->companyId)
                    ->where('branch_id', $actor->branchId)
                    ->where('financial_year_id', $actor->financialYearId)
                    ->where('actor_id', $actor->actorId)
                    ->where('media_type', 'audio')
                    ->first();
                $voiceExtraction = $voiceAsset ? AiMediaExtraction::query()
                    ->where('id', $vc['extraction_id'])
                    ->where('company_id', $actor->companyId)
                    ->where('media_id', $voiceAsset->id)
                    ->first() : null;
                abort_unless($voiceAsset && $voiceExtraction, 403, 'Voice confirmation media is not accessible.');
                $transcript = trim((string) ($voiceExtraction->extracted_json['transcript_text'] ?? ''));
                if ($transcript === '') {
                    throw ValidationException::withMessages(['voice_confirmation' => 'Voice transcript is empty. Confirm text before submitting.']);
                }
                $state['last_voice_confirmed_media_id'] = $voiceAsset->id;
            }

            $answer = trim($input['answer'] ?? '');
            $links = $ref['optical_proposals'] ?? [];
            $linksChanged = false;
            if (!empty($state['paused']) && ($draftOps || $answer !== '' || (isset($input['command'])
                && !in_array($input['command'], ['continue', 'cancel'], true)))) {
                throw ValidationException::withMessages(['register' => 'Say “continue” to resume this register.']);
            }
            if (isset($input['command'])) {
                abort_unless((int) $input['revision'] === $task->state_version && empty($state['cancelled']), 409);
                if (in_array($input['command'], ['correct', 'update_master'], true)) {
                    unset($state['undo'], $state['undo_rows']);
                }
                if ($input['command'] === 'cancel') {
                    foreach (array_merge($links, $state['waiting']) as $proposalId) {
                        $proposal = $this->proposals->getOwned($actor, $proposalId);
                        if (in_array($proposal['status'], ['pending', 'approved'], true)) {
                            $this->proposals->reject($actor, $proposalId, (int) $proposal['version']);
                        }
                    }
                    $state['cancelled'] = true;
                } elseif (in_array($input['command'], ['pause','continue'], true)) {
                    $state['paused'] = $input['command'] === 'pause';
                } elseif ($input['command'] === 'undo') {
                    $this->undo($actor, $state, $links);
                } elseif ($input['command'] === 'correct') {
                    $linksChanged = $this->applyRowCorrection($actor, $state, $links, (string) ($input['row_key'] ?? ''), (string) ($input['field'] ?? ''), (string) ($input['value'] ?? ''));
                } elseif ($input['command'] === 'update_master') {
                    $this->applyMasterUpdate($actor, $task, $state, (string) ($input['dependency_key'] ?? ''), (array) ($input['fields'] ?? []));
                } else {
                    unset($state['masters_deferred']);
                    foreach ($state['rows'] as &$item) {
                        unset($item['deferred']);
                    }
                    unset($item);
                    foreach ($state['dependencies'] as &$dependency) {
                        unset($dependency['deferred']);
                    }
                    unset($dependency);
                }
            }
            $view = $this->project($actor, $task, $state, $orders, $links);
            if ($draftOps !== []) {
                abort_if((int) ($input['revision'] ?? 0) !== $task->state_version || !empty($state['cancelled']), 409);
                $this->applyDialogue($actor, $task, $state, $orders, $links, $view, $draftOps);
                $linksChanged = $links !== ($ref['optical_proposals'] ?? []);
                $view = $this->project($actor, $task, $state, $orders, $links);
            }
            if ($answer !== '') {
                abort_if((int) ($input['revision'] ?? 0) !== $task->state_version
                    || !$view['question'] || ($input['question_id'] ?? '') !== $view['question']['id'], 409, 'Reload this question.');
                if ($view['question']['type'] === 'customer_details') {
                    $key = $view['question']['key'];
                    $dep = $state['dependencies'][$key];
                    unset($state['undo_rows']);
                    $state['undo'] = [$key => ['details' => $dep['details'] ?? [], 'name' => $dep['details']['name'] ?? '',
                        'provenance' => $dep['provenance'] ?? []]];
                }
                $this->handleCompoundOrSingleAnswer($actor, $task, $state, $view, $orders, $links, $answer);
                $view = $this->project($actor, $task, $state, $orders, $links);
            }
            if (!empty($state['paused'])) {
                $view['question'] = null;
                $view['notice'] = 'Register paused. Say “continue” to resume.';
            }
            $state['focus'] = $view['question'] ? array_intersect_key($view['question'],
                array_flip(['id', 'type', 'field', 'affected_rows', 'message', 'options'])) : array_filter(['message' => $view['notice'] ?? null]);
            if (($state['focus']['type'] ?? null) === 'customer_details') {
                $state['focus'] += array_intersect_key($view['missing_customers'][0]['readiness'],
                    array_flip(['missing_required', 'missing_optional', 'quick_create_allowed']));
            }
            if ($state !== $ref['intake'] || $linksChanged) {
                $updatedRef = $task->result_ref_json;
                $updatedRef['intake'] = $state;
                if ($linksChanged) {
                    $updatedRef['optical_proposals'] = $links;
                }
                $task->update(['result_ref_json' => $updatedRef, 'state_version' => $task->state_version + 1]);
            }
            $canApprove = app(CommercialPermission::class)->allows('ai.action.approve', $context, $actor->actorId);
            return $view + [
                'revision' => $task->state_version,
                'task_id' => $task->id,
                'can_approve' => $canApprove,
                'approval_mode' => $canApprove ? 'direct' : 'escalation_required',
            ];
        });
    }

    private function undo(AiPrincipal $actor, array &$state, array $links): void
    {
        if (empty($state['undo']) && empty($state['undo_rows'])) throw ValidationException::withMessages(['undo' => 'No draft correction to undo.']);
        foreach ($state['undo_rows'] ?? [] as $row => $before) {
            $current = $state['rows'][$row] ?? [];
            abort_if(isset($links[$row]) || ($current['revision'] ?? null) !== $before['expected']
                || ($current['customer_id'] ?? null) !== ($before['row']['customer_id'] ?? null), 409);
            $state['rows'][$row] = $before['row'];
            $state['rows'][$row]['revision'] = $current['revision'] + 1;
            $this->syncRowRevision($state, $row);
        }
        foreach ($state['undo'] ?? [] as $key => $prior) {
            $dep = $state['dependencies'][$key] ?? null;
            abort_if(!$dep || isset($dep['resource_id']) || array_intersect_key($dep['members'], $links), 409);
            if (isset($dep['proposal'])) {
                $link = $dep['proposal'];
                $this->proposals->reject($actor, $link['id'], $link['version']);
                $state['waiting'] = array_values(array_diff($state['waiting'], [$link['id']]));
                unset($state['dependencies'][$key]['proposal']);
            }
            $state['dependencies'][$key]['details'] = $prior['details'];
            $state['dependencies'][$key]['provenance'] = $prior['provenance'];
            foreach ($dep['members'] as $row => $_) {
                if ($prior['name'] !== '') $state['rows'][$row]['corrected_name'] = $prior['name'];
            }
        }
        unset($state['undo'], $state['undo_rows']);
    }

    private function syncRowRevision(array &$state, string $row): void
    {
        foreach ($state['dependencies'] as &$dep) {
            if (isset($dep['members'][$row])) $dep['members'][$row] = $state['rows'][$row]['revision'];
        }
        unset($dep);
    }

    /** Only the validated server-side dialogue dispatcher supplies these operations. */
    private function applyDialogue(AiPrincipal $actor, AiMediaProcessingTask $task, array &$state, array $orders,
        array &$links, array $view, array $ops): void
    {
        $permitted = array_column($view['missing_customers'], 'key');
        $stage = $before = $priorRows = [];
        foreach ($ops as $op) {
            $key = $op['key'];
            $row = $op['row'];
            $dep = $state['dependencies'][$key] ?? [];
            abort_unless(isset($dep['members'][$row]) && $dep['entity'] === 'customer', 409);
            if ($op['type'] === 'correct_row') {
                abort_if($op['field'] === 'customer_name' || !isset($state['rows'][$row]['customer_id']), 409);
                $priorRows[$row]['row'] ??= $state['rows'][$row];
                $this->applyRowCorrection($actor, $state, $links, $row, $op['field'], $op['value']);
                $priorRows[$row]['expected'] = $state['rows'][$row]['revision'];
                $state['rows'][$row]['provenance'][$op['field']] = ['source' => 'user_message', 'confirmed' => true];
                $this->syncRowRevision($state, $row);
                continue;
            }
            abort_if(isset($dep['resource_id']) || isset($links[$row]) || isset($state['rows'][$row]['customer_id']), 409);
            if ($op['type'] === 'defer_item') {
                if (isset($dep['proposal'])) {
                    abort_unless(in_array($key, $permitted, true), 409);
                    $this->applyMasterUpdate($actor, $task, $state, $key, [], false);
                }
                $state['rows'][$row]['deferred'] = true;
                continue;
            }
            abort_unless(isset($dep['proposal']) || in_array($key, $permitted, true), 409);
            abort_if(!empty($state['rows'][$row]['deferred']), 409);
            if ($op['type'] === 'update_draft_fields') {
                $before[$key] ??= ['details' => $dep['details'] ?? [], 'provenance' => $dep['provenance'] ?? [],
                    'name' => $state['rows'][$row]['corrected_name'] ?? $orders[(int) substr($row, 4)]['customer'] ?? ''];
                $this->applyMasterUpdate($actor, $task, $state, $key, $op['fields'], false);
                $stage[$key] = true;
            } elseif ($op['type'] === 'stage_proposal') {
                $stage[$key] = true;
            } else {
                throw ValidationException::withMessages(['operation' => 'Unsupported draft operation.']);
            }
        }
        if ($before || $priorRows) {
            $state['undo'] = $before;
            $state['undo_rows'] = $priorRows;
        }
        // Re-resolve changed names before staging. Never silently create a duplicate.
        $after = $this->project($actor, $task, $state, $orders, $links);
        foreach ($after['missing_customers'] as $item) {
            if (isset($stage[$item['key']]) && $item['readiness']['ready_to_stage']) {
                $this->stageIfReady($actor, $task, $state, $item['key']);
            }
        }
    }

    private function applyRowCorrection(AiPrincipal $actor, array &$state, array &$links, string $rowKey, string $field, string $value): bool
    {
        if (!isset($state['rows'][$rowKey])) {
            throw ValidationException::withMessages(['row_key' => 'Unknown order row.']);
        }
        if (!in_array($field, self::CORRECTABLE_FIELDS, true)) {
            throw ValidationException::withMessages(['field' => 'This field cannot be edited here.']);
        }
        $trimmed = trim($value);
        if ($field === 'customer_name') {
            validator(['value' => $trimmed], ['value' => 'required|string|max:120'])->validate();
        } elseif ($field === 'route') {
            validator(['value' => $trimmed], ['value' => 'required|in:stock,internal_lab,external_purchase,external_job_work,customer_frame_job'])->validate();
        } else {
            [, $slot] = explode('.', $field);
            $rules = match ($slot) {
                'sph', 'cyl' => ['required', 'regex:/^(?:[+-]\d{1,2}(?:\.\d{1,2})?|0(?:\.0{1,2})?)$/D'],
                'axis' => 'nullable|integer|min:0|max:180',
                'qty' => 'required|numeric|gt:0|max:99999|decimal:0,4',
                'rate' => 'required|numeric|gt:0|max:99999999|decimal:0,4',
                'finish', 'query' => 'required|string|max:80',
                default => 'required',
            };
            validator(['value' => $trimmed], ['value' => $rules])->validate();
        }

        // Check existing proposal on this row only (other rows stay intact).
        $linksChanged = false;
        if (isset($links[$rowKey])) {
            $proposalId = $links[$rowKey];
            $proposal = $this->proposals->getOwned($actor, $proposalId);
            if (in_array($proposal['status'], ['completed', 'executing'], true)) {
                throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException(
                    'Cannot edit a row with an already committed ERP record. Use an authorized reversal instead.'
                );
            }
            if (in_array($proposal['status'], ['pending', 'approved'], true)) {
                $this->proposals->reject($actor, $proposalId, (int) $proposal['version']);
            }
            unset($links[$rowKey]);
            $linksChanged = true;
        }

        $row = &$state['rows'][$rowKey];
        if ($field === 'customer_name') {
            $row['corrected_name'] = $trimmed;
            unset($row['customer_id']);
            // Detach row from any shared dependency group without mutating sibling rows.
            foreach ($state['dependencies'] as $depKey => &$dep) {
                if (($dep['entity'] ?? '') === 'customer' && isset($dep['members'][$rowKey])) {
                    unset($dep['members'][$rowKey]);
                    if (empty($dep['members']) && empty($dep['proposal'])) {
                        unset($state['dependencies'][$depKey]);
                    }
                }
            }
            unset($dep);
            $newRevision = ((int) $row['revision']) + 1;
            $row['revision'] = $newRevision;
            $state['dependencies']['corrected-'.$rowKey.'-'.$newRevision] = [
                'entity' => 'customer',
                'members' => [$rowKey => $newRevision],
            ];
            return $linksChanged;
        }

        if ($field === 'route') {
            $row['route'] = $trimmed;
            if ($trimmed !== 'stock') {
                foreach (array_keys($row['eyes'] ?? []) as $side) {
                    $row['eyes'][$side] = array_diff_key($row['eyes'][$side], array_flip(['identity', 'qty', 'price_source', 'rate']));
                }
            }
        } else {
            [$eye, $slot] = explode('.', $field);
            if (in_array($slot, ['query', 'identity'], true)) {
                unset($row['eyes'][$eye]['identity'], $row['eyes'][$eye]['qty'], $row['eyes'][$eye]['price_source'], $row['eyes'][$eye]['rate']);
            }
            $row['eyes'][$eye][$slot] = $trimmed;
            if ($slot === 'rate') {
                $row['eyes'][$eye]['price_source'] = 'agreed';
            }
        }
        $row['revision'] = ((int) $row['revision']) + 1;
        return $linksChanged;
    }

    private function handleCompoundOrSingleAnswer(
        AiPrincipal $actor,
        AiMediaProcessingTask $task,
        array &$state,
        array $view,
        array $orders,
        array &$links,
        string $rawAnswer
    ): void {
        // Always reject unsafe auto-write or bulk approval directives immediately.
        if (preg_match('/\b(?:post|approve|execute|submit)\s+(?:all|everything|automatically|without\s+review)\b/i', $rawAnswer)) {
            throw ValidationException::withMessages(['answer' => 'Choose one displayed answer or say “defer”. No changes were made.']);
        }

        // Split compound replies on sentence/newline boundaries, bounded to max 5 steps (zero LLM calls).
        $clauses = array_values(array_filter(array_map('trim', preg_split('/[.;\n]+/', $rawAnswer) ?: []), static fn (string $c): bool => $c !== ''));
        if (count($clauses) === 1 && !preg_match('/\b(?:leave|defer|skip)\s+(?:row|order)\s+\d+/i', $clauses[0])) {
            $this->answer($actor, $task, $state, $view['question'], $rawAnswer, $links);
            return;
        }

        $applied = 0;
        $remainingClauses = [];
        foreach (array_slice($clauses, 0, 5) as $clause) {
            if (preg_match('/^(?:please\s+)?(?:leave|defer|skip)\s+(?:row|order)\s+(\d+)(?:\s+for\s+later)?$/i', $clause, $m)) {
                $rowKey = 'row-'.((int) $m[1] - 1);
                if (isset($state['rows'][$rowKey])) {
                    $state['rows'][$rowKey]['deferred'] = true;
                    $applied++;
                    continue;
                }
            }
            $remainingClauses[] = $clause;
        }

        $currentView = $this->project($actor, $task, $state, $orders, $links);
        $unmatched = [];
        foreach ($remainingClauses as $clause) {
            if (!$currentView['question']) {
                break;
            }
            try {
                $this->answer($actor, $task, $state, $currentView['question'], $clause, $links);
                $applied++;
                $currentView = $this->project($actor, $task, $state, $orders, $links);
            } catch (ValidationException) {
                $unmatched[] = $clause;
            }
        }
        // Retry once for reordered clauses (e.g. "Custom lab orders. Yes, same customer.")
        if ($unmatched && $currentView['question']) {
            foreach ($unmatched as $clause) {
                if (!$currentView['question']) {
                    break;
                }
                try {
                    $this->answer($actor, $task, $state, $currentView['question'], $clause, $links);
                    $applied++;
                    $currentView = $this->project($actor, $task, $state, $orders, $links);
                } catch (ValidationException) {
                    // Ignore unmatched second-pass clause if other valid clauses succeeded.
                }
            }
        }

        if ($applied === 0) {
            throw ValidationException::withMessages(['answer' => 'Choose one displayed answer or say “defer”. No changes were made.']);
        }
    }

    private function project(AiPrincipal $actor, AiMediaProcessingTask $task, array &$state, array $orders, array $links): array
    {
        $question = null;
        $missing = $proposals = $choices = $transactions = [];
        $sharedCustomers = [];
        $missingCustomers = [];
        $cancelled = !empty($state['cancelled']);
        $extractionId = $task->extraction_id;
        foreach ($links as $row => $proposalId) {
            $proposal = $this->proposals->getOwned($actor, $proposalId);
            $status = $proposal['status'];
            if (in_array($status, ['pending', 'approved'], true) && now('UTC')->gte($proposal['expires_at'])) {
                $status = 'expired';
            }
            if (in_array($status, ['cancelled', 'rejected', 'expired'], true) && !$cancelled) {
                unset($links[$row]);
                continue;
            }
            $receipt = DB::table('ai_action_executions')->where([
                'company_id' => $actor->companyId, 'proposal_id' => $proposalId,
                'version' => $proposal['version'], 'status' => 'completed',
            ])->first(['erp_resource_type', 'erp_resource_id']);
            $transactions[$row] = [
                'id' => $proposalId, 'version' => $proposal['version'], 'action' => $proposal['action_key'],
                'status' => $status === 'completed' && !$receipt ? 'requires_reconciliation' : $status,
                'preview' => json_decode($proposal['preview_json'], true, flags: JSON_THROW_ON_ERROR),
                'receipt' => $receipt,
            ];
        }
        $names = [];
        foreach ($orders as $i => $order) {
            $name = trim((string) ($state['rows']['row-'.$i]['corrected_name'] ?? $order['customer'] ?? ''));
            $names['row-'.$i] = $orders[$i]['customer'] = $name;
        }
        $customers = Customer::where('company_id', $actor->companyId)->where('is_active', true)
            ->whereIn('name', array_values(array_filter($names)))->get(['id', 'name', 'city']);
        foreach ($state['dependencies'] as $key => $dependency) {
            $entity = $dependency['entity'] ?? '';
            if ($entity === 'customer') {
                $allMemberKeys = array_keys($dependency['members'] ?? []);
                if (count($allMemberKeys) > 1) {
                    $allAffectedRows = array_map(static fn (string $row): int => 1 + (int) substr($row, 4), $allMemberKeys);
                    sort($allAffectedRows);
                    $dupStatus = !empty($dependency['deferred'])
                        ? 'deferred'
                        : (!empty($dependency['resource_id'])
                            ? 'linked'
                            : (!empty($dependency['confirmed']) ? 'confirmed' : 'pending_confirmation'));
                    $sharedCustomers[] = [
                        'key' => $key,
                        'name' => $names[$allMemberKeys[0]] ?? '',
                        'orders' => $allAffectedRows,
                        'status' => $dupStatus,
                        'resource_id' => $dependency['resource_id'] ?? null,
                    ];
                }
            }
            if ($cancelled && !isset($dependency['proposal'])) {
                continue;
            }
            if ($entity === 'product' && isset($dependency['proposal'])) {
                $proposal = $this->proposals->getOwned($actor, $dependency['proposal']['id']);
                $status = $proposal['status'];
                if (in_array($status, ['pending', 'approved'], true) && now('UTC')->gte($proposal['expires_at'])) {
                    $status = 'expired';
                }
                if (in_array($status, ['cancelled', 'rejected', 'expired'], true)) {
                    $state['waiting'] = array_values(array_diff($state['waiting'], [$proposal['id']]));
                    unset($state['dependencies'][$key]['proposal']);
                }
                $proposals[] = [
                    'id' => $proposal['id'], 'version' => $proposal['version'], 'status' => $status,
                    'entity' => 'product',
                    'preview' => json_decode($proposal['preview_json'], true, flags: JSON_THROW_ON_ERROR),
                    'resource_id' => $dependency['resource_id'] ?? null,
                    'orders' => array_map(fn ($row) => 1 + (int) substr($row, 4), array_keys($dependency['members'])),
                ];
                continue;
            }
            if ($entity !== 'customer' || !empty($dependency['deferred'])) {
                continue;
            }
            $members = array_keys(array_diff_key($dependency['members'], $links));
            $members = array_values(array_filter($members, fn ($row) => empty($state['rows'][$row]['deferred'])));
            if (!$members && !isset($dependency['proposal'])) {
                continue;
            }
            if (isset($dependency['proposal'])) {
                $proposal = $this->proposals->getOwned($actor, $dependency['proposal']['id']);
                $status = $proposal['status'];
                if (in_array($status, ['pending', 'approved'], true) && now('UTC')->gte($proposal['expires_at'])) {
                    $status = 'expired';
                }
                if (in_array($status, ['cancelled', 'rejected', 'expired'], true)) {
                    $state['waiting'] = array_values(array_diff($state['waiting'], [$proposal['id']]));
                    if (!$cancelled) {
                        $state['dependencies'][$key]['deferred'] = true;
                        unset($state['dependencies'][$key]['proposal']);
                    }
                }
                if (!$cancelled && $members && in_array($status, ['pending', 'approved'], true)) {
                    // Keep the sealed proposal intact on reopen. An explicit correction
                    // will replace it using the existing cancellation and staging path.
                    $details = json_decode($proposal['payload_json'], true, flags: JSON_THROW_ON_ERROR);
                    $check = app(ActionReadinessService::class)->inspect($actor, CustomerSetupConversation::KEY,
                        $details, $task->thread_id, !empty($dependency['proposal']['quick_create']));
                    if (!$check['ready_to_stage']) {
                        $state['dependencies'][$key]['details'] = $details;
                        $missing[$key] = $details['name'];
                        $missingCustomers[$key] = [
                            'name' => $details['name'], 'key' => $key, 'details' => $details, 'readiness' => $check,
                            'orders' => array_map(fn ($row) => 1 + (int) substr($row, 4), $members),
                            'provenance' => $dependency['provenance'] ?? [],
                        ];
                        continue;
                    }
                }
                $masterPreview = json_decode($proposal['preview_json'], true, flags: JSON_THROW_ON_ERROR);
                $proposals[] = [
                    'id' => $proposal['id'], 'version' => $proposal['version'], 'status' => $status,
                    'entity' => 'customer',
                    'dependency_key' => $key,
                    'preview' => $masterPreview,
                    'missing_details' => $masterPreview['missing_details'] ?? app(CustomerMasterSkill::class)->missingDetails($masterPreview)['summary'],
                    'details' => $masterPreview,
                    'resource_id' => $dependency['resource_id'] ?? null,
                    'orders' => array_map(fn ($row) => 1 + (int) substr($row, 4), array_keys($dependency['members'])),
                ];
                continue;
            }
            if (isset($dependency['resource_id'])) {
                continue;
            }
            $name = $names[$members[0]];
            $affectedRows = array_map(fn ($row) => 1 + (int) substr($row, 4), $members);
            sort($affectedRows);
            $number = $affectedRows[0];
            if ($name === '' || !empty($dependency['split'])) {
                $question ??= $this->question('name', $key, "What is the full customer name for order {$number}?", [], [], $affectedRows, 'customer', 'Required to resolve or create the party record.', $extractionId);
                continue;
            }
            $matches = $customers->filter(fn ($c) => mb_strtolower($c->name) === mb_strtolower($name));
            // Repeated handwriting always needs confirmation before reuse.
            $numbers = implode(', ', $affectedRows);
            if (count($dependency['members']) > 1 && empty($dependency['confirmed'])) {
                $question ??= $this->question('shared', $key, "Rows {$numbers} say “{$name}”. Is this the same customer?", ['Yes', 'No'], [], $affectedRows, 'customer', 'Repeated handwritten names are never merged silently.', $extractionId);
                continue;
            }
            if ($matches->count() === 1 && empty($dependency['split']) && empty($dependency['details'])) {
                $this->dependencies->bind($state, $key, (int) $matches->first()->id, $links);
                continue;
            }
            if ($matches->isEmpty() && !is_numeric($name) && strpbrk($name, '%_') === false) {
                $matches = app(\App\Services\Optical\OpticalRegisterRules::class)->customers(
                    new \App\Services\Platform\CompanyContext($actor->companyId, $actor->branchId, $actor->financialYearId), $name
                );
            }
            if ($matches->isNotEmpty()) {
                $choices = $matches->mapWithKeys(fn ($c) => [$c->id => $c->name.' · '.$c->city.' #'.$c->id])->all();
                $question ??= $this->question('match', $key, "Which customer belongs to row {$numbers}?", $choices, [], $affectedRows, 'customer', 'Multiple similar customers exist in your company.', $extractionId);
                continue;
            }
            if (empty($dependency['split'])) {
                $missing[$key] = $name;
                $details = ($dependency['details'] ?? []) + ['name' => $name];
                $check = app(ActionReadinessService::class)->inspect($actor, CustomerSetupConversation::KEY, $details, $task->thread_id);
                $missingCustomers[$key] = [
                    'readiness' => $check, 'details' => $details, 'key' => $key,
                    'provenance' => $dependency['provenance'] ?? [],
                    'name' => $name,
                    'orders' => $affectedRows,
                ];
            }
        }
        $ungrouped = array_filter($missing, fn ($name, $key) => empty($missingCustomers[$key]['details']['customer_group_id']), ARRAY_FILTER_USE_BOTH);
        if (!$question && $missing && !$ungrouped && empty($state['masters_deferred'])) {
            $key = array_key_first($missing);
            $first = $missingCustomers[$key];
            $check = $first['readiness'];
            $prompt = (count($missing) > 1 ? count($missing).' customers awaiting details. ' : '').$first['name'].' — '.$check['next_action'].' Reply by row or paste several customers together. Say “defer” to skip this customer.';
            if ($check['quick_create_allowed'] && $check['missing_required'] === ['phone_number']) {
                $prompt .= ' You can also say “stage minimal drafts now, complete later”.';
            }
            $question = $this->question('customer_details', $key, $prompt, [], $missing, $first['orders'], 'customer', $check['next_action'], $extractionId);
        }
        if (!$question && $ungrouped && empty($state['masters_deferred'])) {
            $groups = DB::table('customer_groups')->where('company_id', $actor->companyId)->where('is_active', true)->orderBy('id')->limit(25)->pluck('name', 'id')->all();
            if ($groups) {
                $targets = array_slice($ungrouped, 0, 10, true);
                $affectedMissingRows = [];
                foreach (array_keys($targets) as $missingKey) {
                    foreach (array_keys($state['dependencies'][$missingKey]['members'] ?? []) as $memberRow) {
                        $affectedMissingRows[] = 1 + (int) substr($memberRow, 4);
                    }
                }
                sort($affectedMissingRows);
                $text = count($groups) === 1
                    ? 'Use “'.reset($groups).'” for '.count($targets).' customers? I’ll check required details before preparing proposals.'
                    : 'Which customer group should I use for the '.count($targets).' missing records?';
                $question = $this->question('masters', '', $text, $groups, $targets, $affectedMissingRows, 'customer_group', 'Missing customer records must be assigned a company customer group before proposal staging.', $extractionId);
            }
        }
        $inspection = $cancelled ? ['question' => null, 'checks' => []]
            : app(\App\Ai\Skills\OpticalIntakeSkill::class)->inspect($actor, $task, $state, $orders, $links);
        $question ??= $inspection['question'];
        foreach ($inspection['checks'] as $row => $check) {
            $state['rows'][$row]['state'] = isset($check['check']) ? 'validated' : 'needs_input';
        }
        $resolved = count(array_column($state['rows'], 'customer_id'));

        $proposalsPrepared = 0;
        $recordsCreated = 0;
        foreach ($transactions as $tx) {
            if (!empty($tx['receipt'])) {
                $recordsCreated++;
            } elseif (in_array($tx['status'], ['pending', 'approved'], true)) {
                $proposalsPrepared++;
            }
        }
        $deferredCount = count(array_filter($state['rows'], static fn (array $r): bool => !empty($r['deferred'])));
        $exceptionCount = count(array_filter($inspection['checks'], static fn (array $c): bool => !empty($c['exception'])));
        $validatedCount = count(array_filter($inspection['checks'], static fn (array $c): bool => !empty($c['check']))) + count($transactions);
        $waitingCount = max(0, count($orders) - $proposalsPrepared - $recordsCreated - $deferredCount - $exceptionCount);

        $hasLabRoute = (($state['route'] ?? 'stock') !== 'stock')
            || count(array_filter($state['rows'], static fn (array $r): bool => isset($r['route']) && $r['route'] !== 'stock')) > 0;
        $originalGoalStatus = (($state['goal'] ?? 'process') === 'invoice' && $hasLabRoute)
            ? 'waiting_for_fulfilment'
            : null;

        return [
            'question' => $cancelled ? null : $question,
            'masters' => $proposals,
            'rows' => $state['rows'],
            'cancelled' => $cancelled,
            'transactions' => $transactions,
            'deferred' => !empty($state['masters_deferred']) || array_filter(array_column($state['dependencies'], 'deferred')) !== []
                || array_filter(array_column($state['rows'], 'deferred')) !== [],
            'missing' => array_values($missing),
            'shared_customers' => $sharedCustomers,
            'missing_customers' => array_values(array_intersect_key($missingCustomers, $missing)),
            'total' => count($orders),
            'resolved' => $resolved,
            'checks' => $inspection['checks'],
            'route' => $state['route'] ?? null,
            'date' => $state['date'] ?? null,
            'warehouse_id' => $state['warehouse_id'] ?? null,
            'notice' => $missing && !$question && !$state['waiting'] && empty($state['masters_deferred']) && !$cancelled
                ? 'Create or activate a customer group in ERP, then reopen this register to select it.' : null,
            'summary' => [
                'extracted' => count($orders),
                'resolved' => $resolved,
                'validated' => $validatedCount,
                'proposals_prepared' => $proposalsPrepared,
                'records_created' => $recordsCreated,
                'waiting' => $waitingCount,
                'deferred' => $deferredCount,
                'exceptions' => $exceptionCount,
                'original_goal_status' => $originalGoalStatus,
            ],
        ];
    }

    private function question(
        string $type,
        string $key,
        string $message,
        array $options,
        array $targets = [],
        array $affectedRows = [],
        string $entity = '',
        string $reason = '',
        ?string $extractionId = null
    ): array {
        $id = hash('sha256', json_encode([$type, $key, $message, $options, $targets], JSON_THROW_ON_ERROR));
        return compact('type', 'key', 'message', 'options', 'targets', 'id') + [
            'affected_rows' => $affectedRows,
            'entity' => $entity,
            'reason' => $reason,
            'source_ref' => ['extraction_id' => $extractionId, 'rows' => $affectedRows],
        ];
    }

    private function answer(AiPrincipal $actor, AiMediaProcessingTask $task, array &$state, array $q, string $answer, array $links): void
    {
        $key = $q['key'];
        $reply = mb_strtolower(trim($answer, " \t\n\r.!"));
        $yes = $reply === 'yes'
            || ($q['type'] === 'shared' && in_array($reply, ['same', 'same customer', 'yes, same customer'], true))
            || ($q['type'] === 'masters' && in_array($reply, ['use the default customer group', 'yes, use the default customer group'], true));
        if ($q['type'] === 'detail') {
            if ($key !== '' && in_array($reply, ['skip', 'defer'], true)) {
                $state['rows'][$key]['deferred'] = true;
                return;
            }
            app(\App\Ai\Skills\OpticalIntakeSkill::class)->answerWithActor($state, $q, $answer, $actor, $task);
            return;
        }
        if ($reply === 'defer' || $reply === 'skip') {
            if ($key !== '') {
                if ($q['type'] === 'customer_details' && isset($state['dependencies'][$key]['proposal'])) {
                    $this->applyMasterUpdate($actor, $task, $state, $key, [], false);
                }
                $state['dependencies'][$key]['deferred'] = true;
            } else {
                $state['masters_deferred'] = true;
            }
            return;
        }
        if ($q['type'] === 'customer_details') {
            if ($reply === 'stage minimal drafts now, complete later') {
                if (!in_array((string) $actor->companyId, config('erp_ai.quick_customer_companies', []), true)) {
                    throw ValidationException::withMessages(['answer' => 'Company policy requires all mandatory details.']);
                }
                foreach (array_keys(array_slice($q['targets'], 0, 10, true)) as $target) {
                    $this->stageIfReady($actor, $task, $state, $target, true);
                }
                return;
            }
            $fields = app(CustomerMasterSkill::class)->parseDetails($answer, false);
            if (!$fields && preg_match('/^\+?[\d ()-]{7,22}$/D', $answer)) {
                $fields = ['phone_number' => $answer];
            }
            if (!$fields) {
                throw ValidationException::withMessages(['answer' => $q['message']]);
            }
            $this->applyMasterUpdate($actor, $task, $state, $key, $fields, false);
            $this->stageIfReady($actor, $task, $state, $key);
            return;
        }
        if ($q['type'] === 'name') {
            validator(['name' => $answer], ['name' => 'required|string|max:120'])->validate();
            $row = array_key_first($state['dependencies'][$key]['members']);
            $state['rows'][$row]['corrected_name'] = $answer;
            $state['dependencies'][$key]['split'] = false;
            return;
        }
        if ($q['type'] === 'shared' && $yes) {
            $state['dependencies'][$key]['confirmed'] = true;
            return;
        }
        if ($q['type'] === 'shared' && in_array($reply, ['no', 'different', 'different customers'], true)) {
            foreach ($state['dependencies'][$key]['members'] as $row => $revision) {
                $state['dependencies'][$key.'-'.$row] = ['entity' => 'customer', 'members' => [$row => $revision], 'split' => true];
            }
            unset($state['dependencies'][$key]);
            return;
        }
        $selected = $yes && count($q['options']) === 1 ? array_key_first($q['options']) : null;
        foreach ($q['options'] as $id => $label) {
            if ($reply === (string) $id || mb_strtolower($label) === $reply) {
                $selected = $id;
            }
        }
        if (!$selected) {
            throw ValidationException::withMessages(['answer' => 'Choose one displayed answer or say “defer”. No changes were made.']);
        }
        if ($q['type'] === 'match') {
            $this->dependencies->bind($state, $key, (int) $selected, $links);
        } elseif ($q['type'] === 'masters') {
            foreach (array_slice($q['targets'], 0, 10, true) as $target => $name) {
                $savedDetails = (array) ($state['dependencies'][$target]['details'] ?? []);
                $proposalData = array_merge($savedDetails, [
                    'name' => $savedDetails['name'] ?? $name,
                    'customer_group_id' => (int) $selected,
                    'state' => $savedDetails['state'] ?? '',
                ]);
                $state['dependencies'][$target]['details'] = $proposalData;
                $state['dependencies'][$target]['provenance']['name'] ??= ['source' => 'document_ocr', 'confirmed' => false];
                $state['dependencies'][$target]['provenance']['customer_group_id'] = ['source' => 'user_choice', 'confirmed' => true];
                $this->stageIfReady($actor, $task, $state, $target);
            }
        } else {
            throw ValidationException::withMessages(['answer' => 'Confirm whether these rows share one identity.']);
        }
    }

    /** Incomplete details remain in intake until ready for human review. */
    private function stageIfReady(AiPrincipal $actor, AiMediaProcessingTask $task, array &$state, string $key, bool $minimal = false): void
    {
        $data = $state['dependencies'][$key]['details'] ?? [];
        $check = app(ActionReadinessService::class)->inspect($actor, CustomerSetupConversation::KEY, $data, $task->thread_id, $minimal);
        if ($check['ready_to_stage']) {
            if (isset($state['dependencies'][$key]['proposal'])) {
                $this->applyMasterUpdate($actor, $task, $state, $key, [], false);
                $data = $state['dependencies'][$key]['details'];
            }
            $this->dependencies->propose($actor, $task, $state, $key, $data, $minimal);
        }
    }

    private function applyMasterUpdate(
        AiPrincipal $actor,
        AiMediaProcessingTask $task,
        array &$state,
        string $dependencyKey,
        array $fields,
        bool $restage = true,
    ): void {
        if (!isset($state['dependencies'][$dependencyKey])) {
            throw ValidationException::withMessages(['dependency_key' => 'Customer dependency not found in this batch.']);
        }
        $dependency = &$state['dependencies'][$dependencyKey];
        if (($dependency['entity'] ?? '') !== 'customer') {
            throw ValidationException::withMessages(['dependency_key' => 'Only pending customer proposals can be edited here.']);
        }
        if (!empty($dependency['resource_id'])) {
            throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException(
                'This customer is already created in ERP. Use a customer update request instead.'
            );
        }

        $skill = app(CustomerMasterSkill::class);
        $allowed = array_flip($skill->allowedFields());
        $existingDetails = (array) ($dependency['details'] ?? []);
        $existingProposalData = [];
        $hadProposal = isset($dependency['proposal']);

        if ($hadProposal) {
            $oldProposal = $this->proposals->getOwned($actor, $dependency['proposal']['id']);
            if (!in_array($oldProposal['status'], ['pending', 'approved'], true)) {
                throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException(
                    'This customer proposal has already been executed in ERP.'
                );
            }
            $existingProposalData = json_decode((string) ($oldProposal['preview_json'] ?? '{}'), true) ?: [];
        }

        if (array_diff_key($fields, $allowed)) {
            throw ValidationException::withMessages(['fields' => 'Unsupported customer field.']);
        }
        if (isset($fields['customer_group_id'])) {
            validator($fields, ['customer_group_id' => ['integer', \Illuminate\Validation\Rule::exists('customer_groups', 'id')
                ->where('company_id', $actor->companyId)->where('is_active', true)]])->validate();
        }
        $filtered = array_intersect_key($fields, $allowed);
        $merged = [];
        foreach (array_merge($existingProposalData, $existingDetails) as $k => $v) {
            if (isset($allowed[$k]) && $v !== null && $v !== '') {
                $merged[$k] = $v;
            }
        }
        foreach ($filtered as $k => $v) {
            if ($v === null || (is_string($v) && trim($v) === '')) {
                continue;
            }
            $merged[$k] = is_string($v) ? trim($v) : $v;
        }
        if (empty($merged['name'])) {
            $memberRow = array_key_first($dependency['members'] ?? []);
            $merged['name'] = $memberRow !== null
                ? trim((string) ($state['rows'][$memberRow]['corrected_name'] ?? $task->extraction?->extracted_json['optical_orders'][(int) substr($memberRow, 4)]['customer'] ?? ''))
                : '';
        }

        $rules = (new CreateCustomerInputSchema())->rules();
        $validated = validator($merged, $rules)->validate();

        // Update member row corrected_name when renamed so every linked order stays synchronized.
        if (isset($validated['name']) && trim((string) $validated['name']) !== '') {
            $newName = trim((string) $validated['name']);
            foreach (array_keys($dependency['members'] ?? []) as $memberKey) {
                if (isset($state['rows'][$memberKey])) {
                    $state['rows'][$memberKey]['corrected_name'] = $newName;
                }
            }
        }

        $dependency['details'] = $validated;
        foreach ($filtered as $field => $value) {
            if (filled($value)) $dependency['provenance'][$field] = ['source' => 'user_message', 'confirmed' => true];
        }

        if ($hadProposal) {
            $oldProposal = $this->proposals->getOwned($actor, $dependency['proposal']['id']);
            if (in_array($oldProposal['status'], ['pending', 'approved'], true)) {
                $this->proposals->reject($actor, $oldProposal['id'], (int) $oldProposal['version']);
            }
            $state['waiting'] = array_values(array_diff($state['waiting'] ?? [], [$oldProposal['id']]));
            unset($dependency['proposal']);

            if ($restage) $this->stageIfReady($actor, $task, $state, $dependencyKey);
        }
    }

    /**
     * Route a natural-language customer correction to a still-pending dependency
     * inside an active guided batch. Returns null when the customer is not pending
     * in this batch (for example, already created in ERP).
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>|null
     */
    public function applyNaturalCustomerCorrection(
        AiPrincipal $actor,
        string $taskId,
        string $targetName,
        array $changes,
    ): ?array {
        $needle = mb_strtolower(trim($targetName));
        if ($needle === '') {
            return null;
        }

        $task = AiMediaProcessingTask::where([
            'id' => $taskId,
            'actor_id' => $actor->actorId,
            'company_id' => $actor->companyId,
            'branch_id' => $actor->branchId,
            'financial_year_id' => $actor->financialYearId,
            'state' => 'review_ready',
        ])->whereNull('cancel_requested_at')->first();

        if (!$task || empty($task->result_ref_json['intake']['dependencies'])) {
            return null;
        }

        $state = $task->result_ref_json['intake'];
        if (!empty($state['cancelled'])) {
            return null;
        }

        $orders = $task->extraction?->extracted_json['optical_orders'] ?? [];
        $matchedKey = null;
        $matchedCurrentName = null;

        foreach ($state['dependencies'] as $depKey => $dep) {
            if (($dep['entity'] ?? '') !== 'customer' || !empty($dep['resource_id'])) {
                continue;
            }
            if (isset($dep['proposal'])) {
                $prop = $this->proposals->getOwned($actor, $dep['proposal']['id']);
                if ($prop['status'] === 'completed') {
                    continue;
                }
            }
            $memberRow = array_key_first($dep['members'] ?? []);
            if ($memberRow === null) {
                continue;
            }
            $rowIndex = (int) substr($memberRow, 4);
            $currentName = trim((string) (
                $dep['details']['name']
                ?? $state['rows'][$memberRow]['corrected_name']
                ?? $orders[$rowIndex]['customer']
                ?? ''
            ));
            if ($currentName !== '' && mb_strtolower($currentName) === $needle) {
                $matchedKey = $depKey;
                $matchedCurrentName = $currentName;
                break;
            }
        }

        if ($matchedKey === null) {
            return null;
        }

        $skill = app(CustomerMasterSkill::class);
        if ($changes === []) {
            $depDetails = (array) ($state['dependencies'][$matchedKey]['details'] ?? ['name' => $matchedCurrentName]);
            $next = $skill->nextQuestion($depDetails, 'create');
            return [
                'status' => 'needs_input',
                'action_key' => CustomerMasterSkill::CREATE_ACTION,
                'batch_task_id' => $task->id,
                'dependency_key' => $matchedKey,
                'skill' => $skill->auditMetadata(),
                'message' => $next !== null
                    ? "Completing draft customer \"{$matchedCurrentName}\" in your order batch. {$next}"
                    : "Draft customer \"{$matchedCurrentName}\" is ready in your order batch. Review the details in chat before approval.",
                'can_prepare_proposal' => false,
            ];
        }

        $updated = $this->turn($actor, $task->id, [
            'command' => 'update_master',
            'revision' => (int) $task->state_version,
            'dependency_key' => $matchedKey,
            'fields' => $changes,
        ]);

        $master = collect($updated['masters'] ?? [])->firstWhere('dependency_key', $matchedKey);
        $newName = (string) ($master['preview']['name'] ?? $changes['name'] ?? $matchedCurrentName);
        $missing = (string) ($master['missing_details'] ?? $skill->missingDetails($changes + ['name' => $newName])['summary']);
        $missingText = $missing !== ''
            ? " Still blank: {$missing}. Share those details in chat before approving."
            : ' All key customer details are filled.';

        $summaryMsg = $newName !== $matchedCurrentName
            ? "Updated pending customer proposal from \"{$matchedCurrentName}\" to \"{$newName}\""
            : "Updated pending customer proposal for \"{$newName}\"";

        return [
            'status' => $master ? 'proposal_created' : 'needs_input',
            'action_key' => CustomerMasterSkill::CREATE_ACTION,
            'batch_task_id' => $task->id,
            'dependency_key' => $matchedKey,
            'revision' => $updated['revision'],
            'skill' => $skill->auditMetadata(),
            'missing_details' => $missing,
            'message' => $master
                ? "{$summaryMsg} (previous draft rejected, no ERP record created yet).{$missingText}"
                : "Updated draft customer details for \"{$newName}\".{$missingText}",
            'can_prepare_proposal' => false,
        ];
    }
}
