<?php

declare(strict_types=1);

namespace App\Ai\Conversation;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Knowledge\IndustryContextResolver;
use App\Ai\Planning\BatchDependencies;
use App\Ai\Planning\BatchIntake;
use App\Ai\Planning\ShortageProcurement;
use App\Ai\Skills\CapabilityComposition;
use App\Ai\Services\ActionProposalService;
use App\Ai\Services\ActionSecurity;
use App\Ai\Services\ActionReadinessService;
use App\Ai\Services\PrepareOperationGuard;
use App\Ai\Skills\CustomerMasterSkill;
use App\Ai\Schemas\CreateCustomerInputSchema;
use App\Models\AiMediaAsset;
use App\Models\AiMediaExtraction;
use App\Models\AiMediaProcessingTask;
use App\Services\Commercial\CommercialPermission;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Task-local, deterministic answers. No free-text approval or posting. */
final class BatchConversation
{
    public const CORRECTABLE_FIELDS = [
        'customer_name', 'route', 'remember',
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
        // The agent runs outside the write transaction. Only a verified answer can enter
        // the normal, revision-checked transition below, including for a historical edit.
        $instruction = null;
        if (isset($input['instruction'])) {
            abort_if((int) $input['revision'] !== $owned->state_version, 409);
            $edit = isset($input['history_index']);
            $preview = $this->turn($actor, $id, $edit ? [
                'command' => 'revise', 'history_index' => $input['history_index'], 'revision' => $input['revision'],
            ] : []);
            $q = $edit ? $preview['edit_question'] : $preview['question'];
            abort_unless($q && $preview['revision'] === (int) $input['revision'] && $q['id'] === $input['question_id'], 409);
            if ($q['type'] === 'customer_details') {
                $customer = collect($preview['missing_customers'])->firstWhere('key', $input['customer_key'] ?? '');
                abort_unless($customer, 409, 'Refresh the customer questions.');
                $q['affected_rows'] = $customer['orders'];
                $q['message'] = $customer['name'].' — '.$customer['readiness']['next_action'];
            }
            $instruction = app(BatchQuestionInstruction::class)->resolve($actor, $owned->thread_id, $q, $input['instruction']);
            if (isset($customer)) {
                abort_unless($owned->refresh()->state_version === $preview['revision'], 409);
                // Contact fields stay editable in the tab. A corrected name also requires a fresh ERP lookup.
                $name = $instruction['fields']['name'] ?? $customer['name'];
                if ($name === $customer['name']) {
                    return ['customer_draft' => ['key' => $customer['key']] + $instruction, 'revision' => $preview['revision']];
                }
                $instruction['names'] = [$customer['orders'][0] => $name];
            }
            if ($edit) $input['command'] = 'revise';
            $input[$edit ? 'value' : 'answer'] = $instruction['answer'] ?? reset($instruction['names']);
        }
        if (!empty($owned->result_ref_json['intake']['waiting'])) {
            $this->dependencies->resume($actor, $id);
        }
        return DB::transaction(function () use ($actor, $id, $input, $draftOps, $instruction) {
            $task = $this->dependencies->locked($actor, $id);
            $ref = $task->result_ref_json;
            $state = $ref['intake'];
            if (BatchIntake::action($state) === BatchIntake::ORDER && !isset($state['resolve_shortage'])
                && \App\Ai\Skills\RuntimeSkillSelector::requestsFulfilment((string) $task->getCompanionText())) {
                $state['resolve_shortage'] = true;
            }
            $orders = $task->extraction->extracted_json['optical_orders'] ?? [];
            // Keep OCR unchanged. Apply corrections only to the current projection.
            $context = app(ActionSecurity::class)->context($actor);
            abort_unless($orders && config('ai_business_knowledge.opticals_enabled')
                && (BatchIntake::action($state) === BatchIntake::ORDER || config('ai_multimodal.allow_direct_sales_invoice'))
                && app(IndustryContextResolver::class)->isOptical($context), 403);
            app(PrepareOperationGuard::class)->assertAllowed($actor, BatchIntake::action($state), $actor->turnScope?->channel ?: 'internal');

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
                    foreach (array_merge($links, $state['waiting'], array_filter([$state['procurement']['link']['id'] ?? null])) as $proposalId) {
                        $proposal = $this->proposals->getOwned($actor, $proposalId);
                        if (in_array($proposal['status'], ['pending', 'approved'], true)) {
                            $this->proposals->reject($actor, $proposalId, (int) $proposal['version']);
                        }
                    }
                    $state['cancelled'] = true;
                } elseif ($input['command'] === 'resolve_shortage') {
                    abort_unless(BatchIntake::action($state) === BatchIntake::ORDER && empty($state['procurement']['link']), 409);
                    unset($state['route_choice'], $state['procurement']);
                    $state['resolve_shortage'] = true;
                    $state['procure_shortage'] = false;
                } elseif ($input['command'] === 'procure_shortage') {
                    abort_unless(BatchIntake::action($state) === BatchIntake::ORDER, 409);
                    $state['procure_shortage'] = true;
                } elseif ($input['command'] === 'revise') {
                    abort_if($draftOps || isset($input['voice_confirmation']) || !BatchQuestionHistory::open($state, $links), 409);
                } elseif ($input['command'] === 'forget_memory') {
                    abort_unless(BatchQuestionHistory::open($state, $links), 409);
                    $memId = (string) ($input['memory_id'] ?? '');
                    app(\App\Ai\Services\AnswerMemoryService::class)->forget($actor, $memId);
                    $savedHistory = $state['question_history'] ?? [];
                    foreach ($savedHistory as $idx => $hEntry) {
                        if (($hEntry['memory_id'] ?? null) === $memId) {
                            if (!empty($hEntry['memory_scope']) && !empty($hEntry['memory_key'])) {
                                $state['memory_ignored'][$hEntry['memory_scope'].':'.$hEntry['memory_key']] = true;
                            }
                            $state['question_history'] = $savedHistory;
                            BatchQuestionHistory::reopen($state, $idx);
                            $savedHistory = $state['question_history'];
                            break;
                        }
                    }
                } elseif (in_array($input['command'], ['pause','continue'], true)) {
                    $state['paused'] = $input['command'] === 'pause';
                } elseif ($input['command'] === 'undo') {
                    $this->undo($actor, $state, $links);
                } elseif ($input['command'] === 'correct') {
                    $linksChanged = $this->applyRowCorrection($actor, $state, $links, (string) ($input['row_key'] ?? ''), (string) ($input['field'] ?? ''), (string) ($input['value'] ?? ''));
                } elseif ($input['command'] === 'update_master') {
                    $key = (string) ($input['dependency_key'] ?? '');
                    $draft = $state['dependencies'][$key] ?? [];
                    abort_unless(isset($draft['proposal']) || !empty($draft['details']['customer_group_id']), 409);
                    $this->applyMasterUpdate($actor, $task, $state, $key, (array) ($input['fields'] ?? []));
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
            $allowMemory = $answer === '' && !isset($input['customer_answers']) && $draftOps === []
                && !isset($input['command'])
                && empty($state['cancelled']) && empty($state['paused']);
            $view = $this->project($actor, $task, $state, $orders, $links, $allowMemory);
            // Seed older registers only on an answer. Opening history must not change the task revision.
            $history = $state['question_history'] ?? (isset($ref['intake']['focus'])
                ? BatchQuestionHistory::savedDecisions($actor, $view) : []);
            if (($input['command'] ?? null) === 'revise') {
                $index = (int) $input['history_index'];
                abort_unless(BatchQuestionHistory::display($history, true)[$index]['editable'] ?? false, 409);
                $state['question_history'] = $history;
                $entry = BatchQuestionHistory::reopen($state, $index);
                $edit = $this->revisionQuestion($actor, $task, $state, $orders, $links, $entry);
                if (!isset($input['value'])) {
                    return ['edit_question' => $edit, 'revision' => $task->state_version];
                }
                abort_unless(($input['question_id'] ?? '') === $edit['id'], 409, 'The choices changed. Reopen this answer.');
                if ($instruction !== null) $edit['instruction'] = $input['instruction'];
                $this->answer($actor, $task, $state, $edit, trim($input['value']), $links, $instruction['names'] ?? []);
                $replacement = array_pop($state['question_history']);
                array_splice($state['question_history'], $index, 0, [$replacement]);
                $view = $this->project($actor, $task, $state, $orders, $links, false);
            }
            if ($answer !== '' || isset($input['customer_answers']) || $draftOps) {
                $state['question_history'] = $history;
            }
            if ($draftOps !== []) {
                abort_if((int) ($input['revision'] ?? 0) !== $task->state_version || !empty($state['cancelled']), 409);
                $this->applyDialogue($actor, $task, $state, $orders, $links, $view, $draftOps);
                $linksChanged = $links !== ($ref['optical_proposals'] ?? []);
                $view = $this->project($actor, $task, $state, $orders, $links);
            }
            if (isset($input['customer_answers'])) {
                abort_if($draftOps || $answer !== '' || isset($input['command']) || !empty($state['paused'])
                    || !empty($state['cancelled']) || (int) ($input['revision'] ?? 0) !== $task->state_version
                    || ($view['question']['type'] ?? '') !== 'customer_details'
                    || ($input['question_id'] ?? '') !== $view['question']['id'], 409, 'Refresh the customer questions before submitting.');
                $this->submitCustomerAnswers($actor, $task, $state, $view, $input['customer_answers']);
                $state['answers_submitted'] = true;
                $customers = array_column($view['missing_customers'], null, 'key');
                foreach ($input['customer_answers'] as $item) {
                    $customer = $customers[$item['key']];
                    BatchQuestionHistory::record($state, [
                        'type' => 'customer_details', 'message' => $customer['name'], 'affected_rows' => $customer['orders'],
                    ], $item['defer'] ? 'Deferred' : implode(' · ', array_filter([
                        ($item['fields']['name'] ?? $customer['name']) !== $customer['name'] ? $item['fields']['name'] : '',
                        $item['fields']['phone_number'] ?? $customer['details']['phone_number'] ?? 'Submitted',
                    ])));
                    if (isset($state['dependencies'][$item['key']]['proposal']) && !empty($item['fields'])) {
                        $savedFields = array_filter($item['fields'], static fn ($v) => $v !== null && $v !== '');
                        $saveName = (string) ($item['fields']['name'] ?? $customer['name']);
                        if ($savedFields && $saveName !== '') {
                            app(\App\Ai\Services\AnswerMemoryService::class)->remember(
                                $actor,
                                \App\Ai\Services\AnswerMemoryService::SCOPE_REGISTER_CUSTOMER_DETAILS,
                                $saveName,
                                'customer_details',
                                'Customer details for '.$saveName,
                                'prefilled',
                                'Saved details ('.count($savedFields).' fields)',
                                $savedFields,
                                $task->id,
                                $task->thread_id,
                            );
                        }
                    }
                }
                $view = $this->project($actor, $task, $state, $orders, $links, false);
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
                if (isset($instruction['fields']['name'])) {
                    $target = collect($view['missing_customers'])->firstWhere('key', $input['customer_key']);
                    abort_unless($target && BatchQuestionHistory::open($state, $links), 409);
                    $rename = $this->question('name', $target['key'], 'Correct the customer name for '.$target['name'],
                        [], [], $target['orders']);
                    $rename['instruction'] = $input['instruction'];
                    $state['question_history'][] = $rename;
                    BatchQuestionHistory::reopen($state, array_key_last($state['question_history']));
                    $this->answer($actor, $task, $state, $rename, $answer, $links, $instruction['names']);
                    $changedCustomer = ['key' => $target['key'], 'orders' => $target['orders'], 'fields' => $instruction['fields']];
                } elseif ($instruction !== null) {
                    $this->answer($actor, $task, $state, $view['question'] + ['instruction' => $input['instruction']],
                        $answer, $links, $instruction['names'] ?? []);
                } else {
                    $this->handleCompoundOrSingleAnswer($actor, $task, $state, $view, $orders, $links, $answer);
                }
                $view = $this->project($actor, $task, $state, $orders, $links);
            }
            if (!empty($state['paused'])) {
                $view['question'] = null;
                $view['notice'] = 'Register paused. Say “continue” to resume.';
            }
            $state['focus'] = $view['question'] ? array_intersect_key($view['question'],
                array_flip(['id', 'type', 'field', 'affected_rows', 'message', 'options', 'codes', 'sku_entry'])) : array_filter(['message' => $view['notice'] ?? null]);
            $state['focus']['stage'] = $view['stage'];
            $state['focus']['action_key'] = $view['action_key'];
            if (($state['focus']['type'] ?? null) === 'customer_details') {
                $state['focus'] += array_intersect_key($view['missing_customers'][0]['readiness'],
                    array_flip(['missing_required', 'missing_optional', 'quick_create_allowed']));
            }
            // MySQL reorders object keys. A read-only refresh must not advance the revision.
            if (self::ordered($state) !== self::ordered($ref['intake']) || $linksChanged) {
                $updatedRef = $task->result_ref_json;
                $updatedRef['intake'] = $state;
                if ($linksChanged) {
                    $updatedRef['optical_proposals'] = $links;
                }
                $task->update(['result_ref_json' => $updatedRef, 'state_version' => $task->state_version + 1]);
            }
            $canApprove = app(CommercialPermission::class)->allows('ai.action.approve', $context, $actor->actorId);
            if (isset($changedCustomer)) $view['changed_customer'] = $changedCustomer;
            $displayHistory = BatchQuestionHistory::display($state['question_history'] ?? $history, BatchQuestionHistory::open($state, $links));
            $rememberedAnswers = array_values(array_filter(
                $displayHistory,
                static fn (array $entry): bool => ($entry['source'] ?? null) === 'answer_memory'
            ));
            return $view + [
                'question_history' => $displayHistory,
                'remembered_answers' => $rememberedAnswers,
                'remembered_count' => count($rememberedAnswers),
                'revision' => $task->state_version,
                'task_id' => $task->id,
                'can_approve' => $canApprove,
                'approval_mode' => $canApprove ? 'direct' : 'escalation_required',
            ];
        });
    }

    private static function ordered(array $state): array
    {
        if (!array_is_list($state)) ksort($state);
        foreach ($state as $key => $value) {
            if (is_array($value)) $state[$key] = self::ordered($value);
        }
        return $state;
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
        $permitted = $view['stage'] === 'customer_details' ? array_column($view['missing_customers'], 'key') : [];
        $stage = $before = $priorRows = [];
        foreach ($ops as $op) {
            $key = $op['key'];
            $row = $op['row'];
            $dep = $state['dependencies'][$key] ?? [];
            abort_unless(isset($dep['members'][$row]) && $dep['entity'] === 'customer', 409);
            if ($op['type'] === 'correct_row') {
                abort_if(in_array($op['field'], ['customer_name', 'remember'], true) || !isset($state['rows'][$row]['customer_id']), 409);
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
                $labels = app(CustomerMasterSkill::class)->fieldLabels();
                $changes = [];
                foreach ($op['fields'] as $field => $value) {
                    if (filled($value)) $changes[] = ($labels[$field] ?? $field).' · '.$value;
                }
                if ($changes) {
                    BatchQuestionHistory::record($state, ['type' => 'customer_details', 'message' => $before[$key]['name'],
                        'affected_rows' => array_map(fn ($member) => 1 + (int) substr($member, 4), array_keys($dep['members']))],
                        implode(' / ', $changes));
                }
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
        if ($field === 'remember') {
            abort_if(isset($links[$rowKey]), 409);
            validator(['value' => $trimmed], ['value' => 'required|in:0,1'])->validate();
            $state['rows'][$rowKey]['remember'] = $trimmed === '1';
            $state['rows'][$rowKey]['revision']++;
            $this->syncRowRevision($state, $rowKey);
            return false;
        }
        if ($field === 'customer_name') {
            validator(['value' => $trimmed], ['value' => 'required|string|max:120'])->validate();
        } elseif ($field === 'route') {
            validator(['value' => $trimmed], ['value' => 'required|in:stock,internal_lab,external_purchase,external_job_work,customer_frame_job'])->validate();
        } else {
            [, $slot] = explode('.', $field);
            if (in_array($slot, ['sph', 'cyl'], true)) {
                $trimmed = \App\Ai\Skills\OpticalPrescription::reading($trimmed);
                if (!\App\Ai\Skills\OpticalPrescription::signedPower($trimmed)) {
                    throw ValidationException::withMessages(['value' => 'Enter a signed power or verified zero.']);
                }
            }
            $rules = match ($slot) {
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
            if (in_array($proposal['status'], ['completed', 'executing', 'requires_reconciliation', 'uncertain'], true)) {
                throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException(
                    'Cannot edit a row with an already committed ERP record. Use an authorized reversal instead.'
                );
            }
            if (in_array($proposal['status'], ['pending', 'approved'], true)) {
                $this->proposals->reject($actor, $proposalId, (int) $proposal['version']);
            }
            unset($links[$rowKey], $state['order_claims'][$rowKey]);
            $linksChanged = true;
        }

        $row = &$state['rows'][$rowKey];
        unset($row['remember']);
        if ($field === 'customer_name') {
            $row['corrected_name'] = $trimmed;
            unset($row['customer_id'], $row['sku_search']);
            foreach (array_keys($row['eyes'] ?? []) as $side) {
                if (isset($row['eyes'][$side]['identity']) || isset($row['eyes'][$side]['product_id'])) {
                    unset($row['eyes'][$side]['query'], $row['eyes'][$side]['identity'], $row['eyes'][$side]['product_id'],
                        $row['eyes'][$side]['qty'], $row['eyes'][$side]['rate'], $row['eyes'][$side]['price_source']);
                }
            }
            // Detach row from any shared dependency group without mutating sibling rows.
            foreach ($state['dependencies'] as $depKey => &$dep) {
                if (($dep['entity'] ?? '') === 'customer' && isset($dep['members'][$rowKey])) {
                    unset($dep['members'][$rowKey]);
                    if (empty($dep['members'])) {
                        $prior = $dep['proposal'] ?? null;
                        if ($prior && in_array($prior['id'], $state['waiting'], true)) {
                            $this->proposals->reject($actor, $prior['id'], (int) $prior['version']);
                            $state['waiting'] = array_values(array_diff($state['waiting'], [$prior['id']]));
                        }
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
            unset($row['product_search'], $row['custom_only'], $row['sku_search']);
            foreach (array_keys($row['eyes'] ?? []) as $side) {
                unset($row['eyes'][$side]['product_id']);
            }
            if ($trimmed !== 'stock') {
                foreach (array_keys($row['eyes'] ?? []) as $side) {
                    $row['eyes'][$side] = array_diff_key($row['eyes'][$side], array_flip(['identity', 'qty', 'price_source', 'rate']));
                }
            }
        } else {
            [$eye, $slot] = explode('.', $field);
            if (in_array($slot, ['query', 'finish', 'sph', 'cyl', 'axis'], true)) {
                unset($row['eyes'][$eye]['product_id'], $row['custom_only'][$eye], $row['product_search'][$eye], $row['sku_search'][$eye]);
            }
            if (in_array($slot, ['query', 'identity', 'sph', 'cyl', 'axis', 'finish'], true)) {
                unset($row['eyes'][$eye]['identity'], $row['eyes'][$eye]['qty'], $row['eyes'][$eye]['price_source'], $row['eyes'][$eye]['rate']);
            }
            $row['eyes'][$eye][$slot] = $trimmed;
            if ($slot === 'rate') {
                $row['eyes'][$eye]['price_source'] = 'agreed';
            }
        }
        $row['revision'] = ((int) $row['revision']) + 1;
        $this->syncRowRevision($state, $rowKey);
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

        if (isset($view['question']['product_context'])) {
            // A product name or SKU can contain punctuation. Never split it into more answers.
            $this->answer($actor, $task, $state, $view['question'], $rawAnswer, $links);
            return;
        }

        // Split compound replies on sentence/newline boundaries, bounded to max 5 steps (zero LLM calls).
        $clauses = array_values(array_filter(array_map('trim', preg_split('/(?:\.(?=\s|$)|[;\n])+/', $rawAnswer) ?: []), static fn (string $c): bool => $c !== ''));
        if ($view['question']['type'] === 'customer_details' && preg_match('/^row\s+\d+\s+phone\b/i', $rawAnswer)) {
            abort_if(count($clauses) > 10, 422);
            $changes = [];
            foreach ($clauses as $clause) {
                abort_unless(preg_match('/^row\s+(\d+)\s+phone\s+(\+?\d{7,15})$/iD', $clause, $parts), 422);
                $customer = collect($view['missing_customers'])->first(fn ($item) => in_array((int) $parts[1], $item['orders'], true));
                abort_unless($customer && (!isset($changes[$customer['key']]) || $changes[$customer['key']] === $parts[2]),
                    422, 'Specify one phone number per confirmed customer.');
                $changes[$customer['key']] = $parts[2];
            }
            foreach ($changes as $key => $phone) {
                $this->applyMasterUpdate($actor, $task, $state, $key, ['phone_number' => $phone], false);
                $this->stageIfReady($actor, $task, $state, $key);
                $item = collect($view['missing_customers'])->firstWhere('key', $key);
                BatchQuestionHistory::record($state, ['type' => 'customer_details', 'message' => $item['name'],
                    'affected_rows' => $item['orders']], $phone);
            }
            return;
        }
        if (count($clauses) === 1 && !preg_match('/\b(?:leave|defer|skip)\s+(?:row|order)\s+\d+/i', $clauses[0])) {
            $this->answer($actor, $task, $state, $view['question'], $rawAnswer, $links);
            return;
        }

        abort_if(count($clauses) > 5, 422, 'Send up to five answers at a time.');
        $applied = 0;
        $remainingClauses = [];
        foreach (array_slice($clauses, 0, 5) as $clause) {
            if (preg_match('/^(?:please\s+)?(?:leave|defer|skip)\s+(?:row|order)\s+(\d+)(?:\s+for\s+later)?$/i', $clause, $m)) {
                $rowKey = 'row-'.((int) $m[1] - 1);
                if (isset($state['rows'][$rowKey])) {
                    $state['rows'][$rowKey]['deferred'] = true;
                    BatchQuestionHistory::record($state, ['type' => 'defer', 'message' => 'Order '.$m[1], 'affected_rows' => [(int) $m[1]]], 'Deferred');
                    $applied++;
                    continue;
                }
            }
            $remainingClauses[] = $clause;
        }

        $currentView = $this->project($actor, $task, $state, $orders, $links);
        // A later clause cannot accept an identity that was never displayed.
        $unseenMatch = static fn ($q) => $q && $q['id'] !== $view['question']['id']
            && ($q['type'] === 'match' || isset($q['product_context']) || ($q['field'] ?? '') === 'product_type');
        $unmatched = [];
        foreach ($remainingClauses as $clause) {
            if (!$currentView['question'] || $unseenMatch($currentView['question'])) {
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
                if (!$currentView['question'] || $unseenMatch($currentView['question'])) {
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

    private function project(AiPrincipal $actor, AiMediaProcessingTask $task, array &$state, array $orders, array $links, bool $allowMemory = true): array
    {
        // Submitted decisions stay locked. Later forms may still show saved details for review.
        $prefill = $allowMemory && empty($state['cancelled']) && empty($state['paused'])
            ? app(\App\Ai\Services\AnswerMemoryService::class)
            : null;
        $memory = empty($state['answers_submitted']) ? $prefill : null;
        $ignored = $state['memory_ignored'] ?? [];
        $question = $duplicateQuestion = $nameQuestion = $matchQuestion = null;
        $missing = $proposals = $choices = $transactions = [];
        $sharedCustomers = [];
        $missingCustomers = [];
        $blockedCustomers = [];
        $definition = BatchIntake::action($state) === BatchIntake::ORDER
            ? app(\App\Ai\Skills\RuntimeSkillRegistry::class)->composition($actor, BatchIntake::ORDER) : null;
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
            if ($receipt && $proposal['action_key'] === BatchIntake::ORDER) {
                $claim = $state['order_claims'][$row] ?? [];
                if (($claim['proposal'] ?? null) !== $proposalId || $receipt->erp_resource_type !== 'sales_order'
                    || !DB::table('sales_orders')->where(['company_id' => $actor->companyId, 'branch_id' => $actor->branchId,
                        'financial_year_id' => $actor->financialYearId, 'id' => $receipt->erp_resource_id, 'customer_id' => $state['rows'][$row]['customer_id'],
                        'warehouse_id' => $claim['warehouse']])->exists()) {
                    $receipt = null;
                }
                $state['order_claims'][$row]['status'] = $receipt ? 'completed' : 'requires_reconciliation';
            }
            $transactions[$row] = [
                'id' => $proposalId, 'version' => $proposal['version'], 'action' => $proposal['action_key'],
                'status' => $status === 'completed' && !$receipt ? 'requires_reconciliation' : $status,
                'preview' => json_decode($proposal['preview_json'], true, flags: JSON_THROW_ON_ERROR),
                'receipt' => $receipt,
            ];
        }
        $names = [];
        $ocrNames = [];
        foreach ($orders as $i => $order) {
            $orders[$i] = ($state['rows']['row-'.$i]['verified_source'] ?? []) + $order;
            $ocrNames['row-'.$i] = trim((string) ($order['customer'] ?? ''));
            $name = trim((string) ($state['rows']['row-'.$i]['corrected_name'] ?? $order['customer'] ?? ''));
            $names['row-'.$i] = $orders[$i]['customer'] = $name;
        }
        $skill = $cancelled ? null : app(CapabilityComposition::class)->batchSkill($actor, BatchIntake::action($state));
        $sourceQuestion = $skill?->sourceQuestion($task, $state, $orders, $links);
        $opticalRules = app(\App\Services\Optical\OpticalRegisterRules::class);
        $companyCtx = app(ActionSecurity::class)->context($actor);
        $customers = $opticalRules->customerPool($companyCtx);
        $cache = $pendingMatches = [];
        $resolve = static function (string $value) use (&$cache, $opticalRules, $companyCtx, $customers): array {
            return $cache[$value] ??= $opticalRules->resolveCustomer($companyCtx, $value, $customers);
        };
        // JSON object key order is not source order. Keep each stage stable on reload.
        $queue = $state['dependencies'];
        $firstRow = static fn (array $dep) => min(array_map(static fn ($row) => (int) substr($row, 4), array_keys($dep['members'])) ?: [PHP_INT_MAX]);
        uasort($queue, static fn ($a, $b) => $firstRow($a) <=> $firstRow($b));
        foreach ($queue as $key => $dependency) {
            $entity = $dependency['entity'] ?? '';
            if ($entity === 'customer') {
                $allMemberKeys = array_keys($dependency['members'] ?? []);
                if (count($allMemberKeys) > 1) {
                    $allAffectedRows = array_map(static fn (string $row): int => 1 + (int) substr($row, 4), $allMemberKeys);
                    sort($allAffectedRows);
                    $dupName = $names[$allMemberKeys[0]] ?? '';
                    $dupDbMatch = $customers->find($resolve($dupName)['id']);
                    $dupStatus = !empty($dependency['deferred'])
                        ? 'deferred'
                        : (!empty($dependency['resource_id'])
                            ? 'linked'
                            : (!empty($dependency['confirmed']) ? 'confirmed' : 'pending_confirmation'));
                    $sharedCustomers[] = [
                        'key' => $key,
                        'name' => $dupName,
                        'orders' => $allAffectedRows,
                        'status' => $dupStatus,
                        'resource_id' => $dependency['resource_id'] ?? null,
                        'db_match_id' => $dupDbMatch ? (int) $dupDbMatch->id : null,
                        'db_match_name' => $dupDbMatch ? (string) $dupDbMatch->name : null,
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
                    foreach (array_keys($dependency['members']) as $member) {
                        unset($state['rows'][$member]['family_proposal_id']);
                    }
                }
                $proposals[] = [
                    'id' => $proposal['id'], 'version' => $proposal['version'], 'status' => $status,
                    'action_key' => $proposal['action_key'], 'entity' => 'product',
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
                        $conflict = $this->customerConflict($actor, $key, $details, $check, $members, $extractionId);
                        if ($conflict) {
                            $matchQuestion ??= $conflict;
                            foreach ($members as $member) $pendingMatches[$member] = [];
                            continue;
                        }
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
                    'action_key' => $proposal['action_key'], 'entity' => 'customer',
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
            $unclear = array_filter($members, static fn ($row) => !isset($state['rows'][$row]['corrected_name'])
                && in_array('customer', $orders[(int) substr($row, 4)]['uncertain_fields'] ?? [], true));
            if ($name === '' || !empty($dependency['split'])) {
                $nameQuestion ??= $this->question('name', $key, "What is the full customer name for order {$number}?", [], [], $affectedRows, 'customer', 'Required to resolve or create the party record.', $extractionId);
                continue;
            }
            $resolution = $resolve($name);
            // Repeated handwriting always needs confirmation before reuse.
            $numbers = implode(', ', $affectedRows);
            $normCustKey = \App\Ai\Services\AnswerMemoryService::normalizeKey($name);
            if (count($dependency['members']) > 1 && empty($dependency['confirmed'])) {
                $dupReason = 'Repeated handwritten names are never merged silently.';
                if ($memory && $normCustKey !== '' && empty($ignored['register_duplicate:'.$normCustKey])) {
                    $savedDup = $memory->find($actor, \App\Ai\Services\AnswerMemoryService::SCOPE_REGISTER_DUPLICATE, $normCustKey);
                    if ($savedDup && $savedDup['answer_value'] === 'Yes') {
                        $state['dependencies'][$key]['confirmed'] = true;
                        $dependency['confirmed'] = true;
                        $memory->markUsed($actor, $savedDup['id']);
                        $dupQ = $this->question('shared', $key, "Rows {$numbers} say “{$name}”. Is this the same customer?", ['Yes', 'No'], [], $affectedRows, 'customer', $dupReason, $extractionId);
                        BatchQuestionHistory::record($state, $dupQ, 'Yes', null, [
                            'source' => 'answer_memory', 'memory_id' => $savedDup['id'],
                            'memory_scope' => \App\Ai\Services\AnswerMemoryService::SCOPE_REGISTER_DUPLICATE, 'memory_key' => $normCustKey,
                        ]);
                        if ($sharedCustomers) {
                            $sharedCustomers[array_key_last($sharedCustomers)]['status'] = 'confirmed';
                        }
                    } elseif ($savedDup && $savedDup['answer_value'] === 'No') {
                        $dupReason = 'Previously answered: No (different customers). Verify before merging.';
                    }
                }
                if (empty($dependency['confirmed'])) {
                    $duplicateQuestion ??= $this->question('shared', $key, "Rows {$numbers} say “{$name}”. Is this the same customer?", ['Yes', 'No'], [], $affectedRows, 'customer', $dupReason, $extractionId);
                    continue;
                }
            }
            if ($unclear && empty($dependency['details'])) {
                $nameQuestion ??= $this->question('name', $key, "Check “{$name}” against the original. What customer name appears on orders {$numbers}?",
                    [], [], $affectedRows, 'customer', 'Enter the verified name before matching.', $extractionId);
                continue;
            }
            if ($sourceQuestion && empty($dependency['details'])) continue;
            if ($resolution['id'] && empty($dependency['declined_match']) && empty($dependency['details'])) {
                $this->dependencies->bind($state, $key, $resolution['id'], $links);
                continue;
            }
            if (empty($dependency['declined_match']) && empty($dependency['details'])) {
                [$choices, $candidates] = $this->customerChoices($companyCtx, $name, $resolution);
                if ($memory && $normCustKey !== '' && empty($ignored['register_customer:'.$normCustKey])) {
                    $savedMatch = $memory->find($actor, \App\Ai\Services\AnswerMemoryService::SCOPE_REGISTER_CUSTOMER, $normCustKey);
                    // A previous rejection only applied to that list. Never skip new candidates.
                    $savedId = (int) ($savedMatch['answer_value'] ?? 0);
                    if ($savedId && isset($choices[$savedId])) {
                        $this->dependencies->bind($state, $key, $savedId, $links);
                        $memory->markUsed($actor, $savedMatch['id']);
                        $matchQ = $this->question('match', $key, "Which customer matches “{$name}” on order {$numbers}?", $choices, [], $affectedRows, 'customer', 'Reused from saved memory.', $extractionId);
                        BatchQuestionHistory::record($state, $matchQ, (string) $savedId, null, [
                            'source' => 'answer_memory', 'memory_id' => $savedMatch['id'],
                            'memory_scope' => \App\Ai\Services\AnswerMemoryService::SCOPE_REGISTER_CUSTOMER, 'memory_key' => $normCustKey,
                        ]);
                        continue;
                    }
                }
                if ($choices) {
                    foreach ($members as $member) {
                        $pendingMatches[$member] = $candidates;
                    }
                    $matchQuestion ??= $this->question('match', $key, "Which customer matches “{$name}” on order {$numbers}?", $choices, [], $affectedRows, 'customer', 'Confirm the ERP customer before linking this order.', $extractionId);
                    continue;
                }
            }
            if (empty($dependency['split'])) {
                if ($definition && !isset($definition['alternatives']['customer_id'])) {
                    array_push($blockedCustomers, ...$affectedRows);
                    continue;
                }
                $missing[$key] = $name;
                $details = ($dependency['details'] ?? []) + ['name' => $name];
                $rememberedDetails = null;
                if ($prefill && $normCustKey !== '' && empty($dependency['correct_conflict'])) {
                    $savedDetails = $prefill->find($actor, \App\Ai\Services\AnswerMemoryService::SCOPE_REGISTER_CUSTOMER_DETAILS, $normCustKey);
                    if ($savedDetails && is_array($savedDetails['answer_payload'])) {
                        $rememberedDetails = [
                            'memory_id' => $savedDetails['id'],
                            'fields' => $savedDetails['answer_payload'],
                            'updated_at' => $savedDetails['updated_at'],
                        ];
                    }
                }
                $inspectSlots = $details + array_filter(['_conversation_gst_status' => $dependency['gst_status'] ?? null]);
                $check = app(ActionReadinessService::class)->inspect($actor, CustomerSetupConversation::KEY, $inspectSlots, $task->thread_id);
                if (empty($dependency['correct_conflict']) && ($conflict = $this->customerConflict($actor, $key, $details, $check, $members, $extractionId))) {
                    unset($missing[$key]);
                    $matchQuestion ??= $conflict;
                    foreach ($members as $member) $pendingMatches[$member] = [];
                    continue;
                }
                $missingCustomers[$key] = [
                    'readiness' => $check, 'details' => $details + array_filter(['gst_registration_type' => $details['gst_registration_type'] ?? ($dependency['gst_status'] ?? null)]), 'key' => $key,
                    'provenance' => $dependency['provenance'] ?? [],
                    'name' => $name,
                    'orders' => $affectedRows,
                    'suggestions' => [],
                ] + ($rememberedDetails ? ['remembered_details' => $rememberedDetails] : []);
            }
        }
        $question = $duplicateQuestion ?? $nameQuestion ?? $sourceQuestion ?? $matchQuestion;
        $pending = array_filter($proposals, static fn ($p) => in_array($p['status'], ['pending', 'approved', 'executing'], true));
        $awaitingCustomers = array_filter($pending, static fn ($p) => $p['entity'] === 'customer');
        $ungrouped = array_filter($missing, fn ($name, $key) => empty($missingCustomers[$key]['details']['customer_group_id']), ARRAY_FILTER_USE_BOTH);
        if (!$question && !$awaitingCustomers && $ungrouped && empty($state['masters_deferred']) && $memory && empty($ignored['register_group:default'])) {
            $groups = DB::table('customer_groups')->where('company_id', $actor->companyId)->where('is_active', true)->orderBy('id')->limit(25)->pluck('name', 'id')->all();
            $savedGroup = $groups ? $memory->find($actor, \App\Ai\Services\AnswerMemoryService::SCOPE_REGISTER_GROUP, 'default') : null;
            if ($savedGroup && isset($groups[(int) $savedGroup['answer_value']])) {
                $groupId = (int) $savedGroup['answer_value'];
                $targets = array_slice($ungrouped, 0, 10, true);
                $affectedMissingRows = [];
                foreach (array_keys($targets) as $missingKey) {
                    foreach (array_keys($state['dependencies'][$missingKey]['members'] ?? []) as $memberRow) {
                        $affectedMissingRows[] = 1 + (int) substr($memberRow, 4);
                    }
                    $savedDetails = (array) ($state['dependencies'][$missingKey]['details'] ?? []);
                    $state['dependencies'][$missingKey]['details'] = array_merge($savedDetails, [
                        'name' => $savedDetails['name'] ?? $ungrouped[$missingKey],
                        'customer_group_id' => $groupId,
                        'state' => $savedDetails['state'] ?? '',
                    ]);
                    $state['dependencies'][$missingKey]['provenance']['customer_group_id'] = ['source' => 'answer_memory', 'confirmed' => true];
                    $missingCustomers[$missingKey]['details']['customer_group_id'] = $groupId;
                    $missingCustomers[$missingKey]['readiness'] = app(ActionReadinessService::class)->inspect(
                        $actor, CustomerSetupConversation::KEY, $missingCustomers[$missingKey]['details'], $task->thread_id
                    );
                }
                sort($affectedMissingRows);
                $memory->markUsed($actor, $savedGroup['id']);
                $groupPrompt = $this->question('masters', '', 'Which customer group should I use for the '.count($targets).' missing records?', $groups, $targets, $affectedMissingRows, 'customer_group', 'Reused from saved memory.', $extractionId);
                BatchQuestionHistory::record($state, $groupPrompt, (string) $groupId, null, [
                    'source' => 'answer_memory', 'memory_id' => $savedGroup['id'],
                    'memory_scope' => \App\Ai\Services\AnswerMemoryService::SCOPE_REGISTER_GROUP, 'memory_key' => 'default',
                ]);
                $ungrouped = array_diff_key($ungrouped, $targets);
            }
        }
        if (!$question && !$awaitingCustomers && $missing && !$ungrouped && empty($state['masters_deferred'])) {
            $key = array_key_first($missing);
            $first = $missingCustomers[$key];
            $check = $first['readiness'];
            $prompt = $first['name'].' — '.$check['next_action'].' Review this customer or say “defer” to continue without them.';
            if ($check['quick_create_allowed'] && in_array('phone_number', $check['missing_required'], true)) {
                $prompt .= ' You can also say “stage minimal drafts now, complete later”.';
            }
            $question = $this->question('customer_details', $key, $prompt, [], $missing, $first['orders'], 'customer', $check['next_action'], $extractionId);
        }
        if (!$question && !$awaitingCustomers && $ungrouped && empty($state['masters_deferred'])) {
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
        $review = $question || $cancelled || !empty($state['paused']) ? null : (collect($awaitingCustomers ?: $pending)->first());
        $stage = match (true) {
            $cancelled => 'cancelled',
            !empty($state['paused']) => 'paused',
            isset($duplicateQuestion) || isset($nameQuestion) || isset($sourceQuestion) => 'extraction',
            isset($matchQuestion) => 'customer_matching',
            isset($review) => $review['entity'].'_approval',
            isset($question) || ($missing && empty($state['masters_deferred'])) => 'customer_details',
            default => 'products',
        };
        // Inspection can apply remembered product decisions. Only run it once customers are settled.
        $inspection = $stage === 'products'
            ? $skill->inspect($actor, $task, $state, $orders, $links, $definition['alternatives'] ?? null, $allowMemory)
            : ['question' => null, 'checks' => []];
        $question ??= $inspection['question'];
        $procurement = $fulfilment = null;
        if ($stage === 'products' && $definition && !empty($state['resolve_shortage']) && empty($state['procure_shortage'])) {
            $fulfilment = app(FulfilmentDialogue::class)->project($actor, $state, $inspection['checks'], $transactions);
            if (!empty($fulfilment['options'])) {
                $numbers = array_map(fn ($row) => (int) substr($row, 4) + 1, $fulfilment['waiting']);
                $question ??= $this->question('fulfilment', $fulfilment['revision'], $fulfilment['message'],
                    $fulfilment['options'], [], $numbers, 'fulfilment', 'Only currently permitted routes are shown.', $extractionId);
            }
        }
        if ($stage === 'products' && $definition && !empty($state['procure_shortage'])) {
            $procurement = app(ShortageProcurement::class)->project($actor, $definition, $state, $inspection['checks'], $transactions);
            if (isset($procurement['field'])) {
                $numbers = array_map(fn ($row) => (int) substr($row, 4) + 1, $procurement['waiting']);
                $question ??= $this->question('shortage', $procurement['fingerprint'], $procurement['message'], [],
                    [], $numbers, 'purchase_order', 'Only the uncovered quantity will be proposed.', $extractionId)
                    + ['field' => $procurement['field']];
            }
        }
        foreach ($inspection['checks'] as $row => $check) {
            $state['rows'][$row]['state'] = isset($check['check']) ? 'validated' : 'needs_input';
        }
        $counts = [];
        if ($definition) {
            abort_unless($definition['batch_source_check'], 409, 'The reviewed source check is unavailable.');
            $counts = app($definition['batch_source_check'])->project($definition, $state, $inspection['checks'], $transactions);
        }
        $procurementMessage = in_array($question['type'] ?? '', ['shortage', 'fulfilment'], true)
            ? null : ($procurement['message'] ?? $fulfilment['message'] ?? null);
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
        if ($counts) {
            $deferredCount = $counts['deferred'] ?? 0;
        }
        $validatedCount = count(array_filter($inspection['checks'], static fn (array $c): bool => !empty($c['check']))) + count($transactions);
        $waitingCount = max(0, count($orders) - $proposalsPrepared - $recordsCreated - $deferredCount - $exceptionCount);

        $hasLabRoute = (($state['route'] ?? 'stock') !== 'stock')
            || count(array_filter($state['rows'], static fn (array $r): bool => isset($r['route']) && $r['route'] !== 'stock')) > 0;
        $originalGoalStatus = (in_array($state['goal'] ?? 'process', ['invoice', 'sales_order'], true) && $hasLabRoute)
            ? 'waiting_for_fulfilment'
            : null;

        $pendingDupRows = [];
        $matchedExistingNames = 0;
        foreach ($sharedCustomers as $sharedItem) {
            if (($sharedItem['status'] ?? '') === 'pending_confirmation') {
                foreach ($sharedItem['orders'] ?? [] as $ordNum) {
                    $pendingDupRows[(int) $ordNum] = true;
                }
                if (!empty($sharedItem['db_match_id'])) {
                    $matchedExistingNames++;
                }
            }
        }
        $missingRowSet = [];
        foreach (array_intersect_key($missingCustomers, $missing) as $mc) {
            foreach ($mc['orders'] ?? [] as $ordNum) {
                $missingRowSet[(int) $ordNum] = true;
            }
        }
        $customerKeys = [];
        foreach ($state['dependencies'] as $depKey => $dep) {
            if ($dep['entity'] === 'customer') $customerKeys += array_fill_keys(array_keys($dep['members']), $depKey);
        }
        $extractedOrdersView = [];
        foreach ($orders as $i => $order) {
            $rowKey = 'row-'.$i;
            $rowState = $state['rows'][$rowKey] ?? [];
            $ordNum = $i + 1;
            $tx = $transactions[$rowKey] ?? null;
            $rowStatus = match (true) {
                !empty($tx['receipt']) => 'created',
                !empty($tx) => 'prepared',
                !empty($rowState['deferred']) => 'deferred',
                !empty($inspection['checks'][$rowKey]['check']) => 'validated',
                isset($pendingDupRows[$ordNum]) => 'duplicate_check',
                isset($pendingMatches[$rowKey]) => 'needs_confirmation',
                !empty($rowState['customer_id']) => 'linked',
                isset($missingRowSet[$ordNum]) => 'needs_details',
                default => 'pending',
            };
            $extractedOrdersView[] = [
                'index' => $i,
                'row_key' => $rowKey,
                'no' => $order['no'] ?? null,
                'ocr_customer' => $ocrNames[$rowKey] ?? '',
                'customer' => $names[$rowKey] ?? '',
                'type' => $order['type'] ?? null,
                'finish' => $order['finish'] ?? null,
                'qty' => $order['qty'] ?? null,
                'remark' => $order['remark'] ?? null,
                'RE' => $order['RE'] ?? [null, null, null, null],
                'LE' => $order['LE'] ?? [null, null, null, null],
                'confidence' => $order['confidence'] ?? null,
                'uncertain_fields' => $order['uncertain_fields'] ?? [],
                'rx_warnings' => $order['rx_warnings'] ?? [],
                'status' => $rowStatus,
                'customer_id' => $rowState['customer_id'] ?? null,
                'suggestions' => $pendingMatches[$rowKey] ?? [],
                'type_choice' => $rowState['type_choice'] ?? null,
                'customer_key' => $customerKeys[$rowKey] ?? null,
                'linked_customer' => isset($rowState['customer_id']) ? $customers->find($rowState['customer_id'])?->name : null,
            ];
        }

        // The server owns both the active capability and the only proposal currently offered for review.
        $action = $review['action_key'] ?? $question['action_key'] ?? match (true) {
            $stage === 'customer_details' => $definition['alternatives']['customer_id'] ?? CustomerSetupConversation::KEY,
            ($question['type'] ?? '') === 'shortage' => ShortageProcurement::ACTION,
            default => BatchIntake::action($state),
        };
        return [
            'stage' => $stage,
            'action_key' => $action,
            'review_proposal_id' => $review['id'] ?? null,
            'question' => $cancelled ? null : $question,
            'masters' => $proposals,
            'rows' => $state['rows'],
            'extracted_orders' => $extractedOrdersView,
            'cancelled' => $cancelled,
            'transactions' => $transactions, 'procurement' => $procurement, 'fulfilment' => $fulfilment,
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
            'notice' => match (true) {
                $stage === 'customer_approval' => 'Review the pending customer before continuing. Saved matches and completed approvals will be kept.',
                $stage === 'product_approval' => 'Review the pending product before continuing with lens selection.',
                isset($procurementMessage) => $procurementMessage,
                (bool) $blockedCustomers => 'Customer creation is unavailable for rows '.implode(', ', $blockedCustomers)
                    .'. Supply an existing customer or ask an authorised user to register one.',
                $stage === 'customer_details' && !$question => 'Create or activate a customer group in ERP, then reopen this register to select it.',
                $stage === 'products' && !$resolved => 'No linked customers. Resume a deferred order to continue with products.',
                default => null,
            },
            'goal' => $state['goal'] ?? 'process',
            'outcomes' => $state['composition']['outcomes'] ?? [],
            'summary' => [
                'counts' => $counts,
                'extracted' => count($orders),
                'resolved' => $resolved,
                'pending_duplicate_confirmation' => count($pendingDupRows),
                'pending_customer_matches' => count($pendingMatches),
                'matched_existing_names' => $matchedExistingNames,
                'unmatched_customers' => count($missingRowSet),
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

    /** A previously valid draft can collide with a customer created since submission. */
    private function customerConflict(AiPrincipal $actor, string $key, array $details, array $check, array $members, string $source): ?array
    {
        if (!isset($check['invalid_fields']['name'])) return null;
        $fields = array_filter(array_intersect_key($details, array_flip(['name', 'company_name', 'tax_no'])), 'filled');
        if (!$fields) return null;
        $matches = \App\Models\Customer::where('company_id', $actor->companyId)->where('is_active', true)
            ->where(function ($query) use ($fields) {
                foreach ($fields as $column => $value) $query->orWhere($column, $value);
            })->orderBy('id')->limit(5)->get(['id', 'name', 'company_name', 'tax_no']);
        if ($matches->isEmpty()) return null;
        $choices = [];
        foreach ($matches as $customer) {
            $reason = match (true) {
                isset($fields['tax_no']) && strcasecmp($customer->tax_no ?? '', $fields['tax_no']) === 0 => 'Same GSTIN',
                isset($fields['company_name']) && strcasecmp($customer->company_name ?? '', $fields['company_name']) === 0 => 'Same company name',
                default => 'Same customer name',
            };
            $choices[$customer->id] = $customer->name.' #'.$customer->id.' · '.$reason;
        }
        $choices['none'] = 'Correct saved details';
        $numbers = array_map(static fn ($row) => 1 + (int) substr($row, 4), $members);
        sort($numbers);
        return $this->question('match', $key, "The details for “{$details['name']}” match an existing customer. Which record should these orders use?",
            $choices, [], $numbers, 'customer', 'Link only if this is the same customer. Otherwise correct the saved details or defer. This replaces the conflicting draft.', $source)
            + ['conflict' => true];
    }

    private function customerChoices(\App\Services\Platform\CompanyContext $companyCtx, string $name, array $resolution): array
    {
        $choices = [];
        $candidates = array_slice($resolution['candidates'], 0, 3);
        foreach ($candidates as $candidate) {
            $choices[$candidate['id']] = $candidate['name'].' · '.$candidate['city'].' #'.$candidate['id'].' · '.$candidate['reason'];
        }
        if (!$choices && strpbrk($name, '%_') === false) {
            $choices = app(\App\Services\Optical\OpticalRegisterRules::class)->customers($companyCtx, $name)
                ->mapWithKeys(fn ($c) => [$c->id => $c->name.' · '.$c->city.' #'.$c->id])->all();
        }
        if ($choices) $choices['none'] = 'None of these';
        return [$choices, $candidates];
    }

    private function revisionQuestion(AiPrincipal $actor, AiMediaProcessingTask $task, array &$state, array $orders, array $links, array $entry): array
    {
        $type = $entry['type'];
        $numbers = $entry['affected_rows'];
        if (isset($entry['before'])) {
            $question = $this->project($actor, $task, $state, $orders, $links, false)['question'];
            if ($entry['field'] === 'route' && !empty($question['route_options'])) {
                $question = $this->question('detail', '', 'Default fulfilment for unassigned orders',
                    $question['route_options'], [], $numbers, 'route') + ['field' => 'route'];
            }
            abort_unless($question && $question['type'] === $type && ($question['field'] ?? null) === $entry['field']
                && $question['affected_rows'] === $numbers, 409, 'The order requirements have changed. Refresh the register.');
            return $question;
        }
        $list = implode(', ', $numbers);
        $key = $entry['key'] ?? '';
        $row = $numbers[0] - 1;
        $name = trim($state['rows']['row-'.$row]['corrected_name'] ?? $orders[$row]['customer'] ?? '');
        $options = [];
        if ($type === 'masters') {
            $options = DB::table('customer_groups')->where('company_id', $actor->companyId)->where('is_active', true)
                ->orderBy('id')->limit(25)->pluck('name', 'id')->all();
            $message = "Which group should I use for orders {$list}?";
        } elseif ($type === 'shared') {
            $options = ['Yes', 'No'];
            $message = "Rows {$list} say “{$name}”. Is this the same customer?";
        } elseif ($type === 'match') {
            $ctx = app(ActionSecurity::class)->context($actor);
            $rules = app(\App\Services\Optical\OpticalRegisterRules::class);
            $pool = $rules->customerPool($ctx);
            $resolution = $rules->resolveCustomer($ctx, $name, $pool);
            [$options] = $this->customerChoices($ctx, $name, $resolution);
            if ($exact = $pool->find($resolution['id'])) $options[$exact->id] = $exact->name.' #'.$exact->id;
            $options['none'] = 'None of these';
            $message = "Which customer matches “{$name}” on order {$list}?";
        } else {
            $message = "What is the full customer name for order {$list}?";
        }
        return $this->question($type, $key, $message, $options, $entry['targets'] ?? [], $numbers);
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

    private function answer(AiPrincipal $actor, AiMediaProcessingTask $task, array &$state, array $q, string $answer, array $links, array $names = []): void
    {
        if ($names) {
            abort_if(!empty($q['conflict']), 422, 'Choose an existing customer or correct the saved details.');
            validator(['names' => $names], ['names.*' => 'required|string|max:120'])->validate();
            abort_unless(in_array($q['type'], ['shared','match','name'], true)
                && !array_diff(array_keys($names), $q['affected_rows']), 409);
            $key = $q['key'];
            $split = $q['type'] === 'shared' && $answer === 'No';
            if ($q['type'] === 'shared') {
                $this->applyAnswer($actor, $task, $state, $q, $answer, $links);
            }
            $labels = [];
            foreach ($q['affected_rows'] as $number) {
                $row = 'row-'.($number - 1);
                $dependency = $split ? $key.'-'.$row : $key;
                abort_unless(isset($state['dependencies'][$dependency]['members'][$row])
                    && !isset($links[$row]) && !isset($state['rows'][$row]['customer_id']), 409);
                $name = $split ? $names[$number] : reset($names);
                $state['rows'][$row]['corrected_name'] = $name;
                $state['rows'][$row]['revision']++;
                unset($state['rows'][$row]['remember'], $state['dependencies'][$dependency]['split'],
                    $state['dependencies'][$dependency]['declined_match']);
                $this->syncRowRevision($state, $row);
                if ($split) $labels[] = 'Order '.$number.' · '.$name;
            }
            $label = $split ? implode(' / ', $labels) : reset($names);
            if ($q['type'] === 'match') {
                $orderNumbers = $q['affected_rows'];
                $orderLabel = (count($orderNumbers) === 1 ? 'order ' : 'orders ').implode(', ', $orderNumbers);
                $q['type'] = 'name';
                $q['message'] = "Which customer name should I use for {$orderLabel}?";
                $q['options'] = [];
            }
            BatchQuestionHistory::record($state, $q, ($q['type'] === 'shared' ? $answer.' · ' : '').$label);
            return;
        }
        // A manual fulfilment choice applies to the remaining unassigned orders, never to a selected SKU.
        if (!empty($q['route_options'])) {
            $choice = mb_strtolower(trim($answer));
            $route = isset($q['route_options'][$choice]) ? $choice
                : array_search($choice, array_map('mb_strtolower', $q['route_options']), true);
            if ($route !== false) {
                $answer = $route;
                $q = $this->question('detail', '', 'Default fulfilment for unassigned orders', $q['route_options'], [],
                    $q['affected_rows'], 'route') + ['field' => 'route'];
            }
        }
        $before = BatchQuestionHistory::open($state, $links) ? BatchQuestionHistory::before($state, $q) : null;
        $this->applyAnswer($actor, $task, $state, $q, $answer, $links);
        $label = !empty($q['sku_entry']) && str_starts_with($answer, 'sku:') ? substr($answer, 4) : $answer;
        BatchQuestionHistory::record($state, $q, $label, $before);
        if (empty($q['conflict'])) $this->rememberAnswer($actor, $task, $state, $q, $answer);
    }

    private function rememberAnswer(AiPrincipal $actor, AiMediaProcessingTask $task, array $state, array $q, string $answer): void
    {
        $reply = mb_strtolower(trim($answer, " \t\n\r.!"));
        if (in_array($reply, ['defer', 'skip'], true) || !empty($q['instruction'])) {
            return;
        }
        $memory = app(\App\Ai\Services\AnswerMemoryService::class);
        if (!$memory->available()) {
            return;
        }
        $type = $q['type'] ?? '';
        $rows = $q['affected_rows'] ?? [];
        $orders = $task->extraction?->extracted_json['optical_orders'] ?? [];
        $firstOrder = $rows ? ($orders[$rows[0] - 1] ?? []) : [];
        $ocrName = trim((string) ($state['rows']['row-'.(($rows[0] ?? 1) - 1)]['corrected_name'] ?? $firstOrder['customer'] ?? ''));

        if ($type === 'shared' && $ocrName !== '') {
            $yes = in_array($reply, ['yes', 'same', 'same customer', 'yes, same customer', 'ஆம்', 'ஆமாம்', 'aama', 'aamam', 'ama'], true);
            $no = in_array($reply, ['no', 'different', 'different customers', 'இல்லை', 'illai', 'illa'], true);
            if ($yes || $no) {
                $memory->remember(
                    $actor,
                    \App\Ai\Services\AnswerMemoryService::SCOPE_REGISTER_DUPLICATE,
                    $ocrName,
                    'shared',
                    'Duplicate check for “'.$ocrName.'”',
                    $yes ? 'Yes' : 'No',
                    $yes ? 'Yes · Same customer' : 'No · Different customers',
                    taskId: $task->id,
                    threadId: $task->thread_id,
                );
            }
            return;
        }

        if ($type === 'match' && $ocrName !== '') {
            $selectedId = null;
            $selectedLabel = null;
            foreach ($q['options'] ?? [] as $optId => $optLabel) {
                if (strcasecmp((string) $optId, trim($answer)) === 0 || strcasecmp((string) $optLabel, trim($answer)) === 0) {
                    $selectedId = (string) $optId;
                    $selectedLabel = (string) $optLabel;
                    break;
                }
            }
            if ($selectedId !== null && $selectedLabel !== null) {
                $memory->remember(
                    $actor,
                    \App\Ai\Services\AnswerMemoryService::SCOPE_REGISTER_CUSTOMER,
                    $ocrName,
                    'match',
                    'Customer match for “'.$ocrName.'”',
                    $selectedId,
                    $selectedId === 'none' ? 'None of these (new customer)' : $selectedLabel,
                    taskId: $task->id,
                    threadId: $task->thread_id,
                );
            }
            return;
        }

        if ($type === 'masters' && !empty($q['options'])) {
            $selectedId = null;
            $selectedLabel = null;
            if (count($q['options']) === 1 && in_array($reply, ['yes', 'use the default customer group', 'yes, use the default customer group'], true)) {
                $selectedId = (string) array_key_first($q['options']);
                $selectedLabel = (string) reset($q['options']);
            } else {
                foreach ($q['options'] as $optId => $optLabel) {
                    if (strcasecmp((string) $optId, trim($answer)) === 0 || strcasecmp((string) $optLabel, trim($answer)) === 0) {
                        $selectedId = (string) $optId;
                        $selectedLabel = (string) $optLabel;
                        break;
                    }
                }
            }
            if ($selectedId !== null && $selectedLabel !== null) {
                $memory->remember(
                    $actor,
                    \App\Ai\Services\AnswerMemoryService::SCOPE_REGISTER_GROUP,
                    'default',
                    'masters',
                    'Default customer group',
                    $selectedId,
                    $selectedLabel,
                    taskId: $task->id,
                    threadId: $task->thread_id,
                );
            }
            return;
        }

        if ($type === 'detail') {
            $field = (string) ($q['field'] ?? '');
            if ($field === 'route' && !empty($q['options'][$state['route'] ?? ''])) {
                $memory->remember(
                    $actor,
                    \App\Ai\Services\AnswerMemoryService::SCOPE_REGISTER_ROUTE,
                    'default',
                    'route',
                    'Default fulfilment route',
                    (string) $state['route'],
                    (string) $q['options'][$state['route']],
                    taskId: $task->id,
                    threadId: $task->thread_id,
                );
            } elseif ($field === 'warehouse_id' && !empty($q['options'][$state['warehouse_id'] ?? ''])) {
                $memory->remember(
                    $actor,
                    \App\Ai\Services\AnswerMemoryService::SCOPE_REGISTER_WAREHOUSE,
                    'default',
                    'warehouse_id',
                    'Default warehouse',
                    (string) $state['warehouse_id'],
                    (string) $q['options'][$state['warehouse_id']],
                    taskId: $task->id,
                    threadId: $task->thread_id,
                );
            } elseif ($field === 'product_type') {
                $ocrType = trim((string) ($firstOrder['type'] ?? ''));
                $rowChoice = $state['rows'][$q['key'] ?? '']['type_choice'] ?? null;
                if ($ocrType !== '' && is_array($rowChoice)) {
                    $isOrig = !empty($rowChoice['original']);
                    $memory->remember(
                        $actor,
                        \App\Ai\Services\AnswerMemoryService::SCOPE_REGISTER_TYPE,
                        $ocrType,
                        'product_type',
                        'Product type for “'.$ocrType.'”',
                        $isOrig ? 'original' : (string) $rowChoice['id'],
                        $isOrig ? 'Keep original text' : (string) $rowChoice['name'],
                        taskId: $task->id,
                        threadId: $task->thread_id,
                    );
                }
            }
        }
    }

    private function applyAnswer(AiPrincipal $actor, AiMediaProcessingTask $task, array &$state, array $q, string $answer, array $links): void
    {
        if ($q['type'] === 'fulfilment') {
            $choice = mb_strtolower(trim($answer));
            $id = array_key_exists($choice, $q['options']) ? $choice : array_search($choice, array_map('mb_strtolower', $q['options']), true);
            if ($id === false) throw ValidationException::withMessages(['route' => 'Choose a displayed fulfilment route.']);
            $recovery = $state['recovery'];
            abort_unless($recovery['revision'] === $q['key'] && isset($recovery['paths'][$id]), 409);
            $first = $recovery['paths'][$id]['steps'][0];
            if (isset($first['register_route'])) {
                foreach ($recovery['waiting'] as $row) {
                    abort_if(isset($links[$row]), 409);
                    $this->applyRowCorrection($actor, $state, $links, $row, 'route', $first['register_route']);
                }
            } elseif (ShortageProcurement::supports($recovery['paths'][$id]['steps'])) {
                $state['procure_shortage'] = true;
                unset($state['recovery']);
            } else {
                $state['route_choice'] = ['id' => $id, 'revision' => $recovery['revision']];
            }
            return;
        }
        if ($q['type'] === 'shortage') {
            app(ShortageProcurement::class)->answer($actor, $task, $state, $q['field'], $answer);
            return;
        }
        $key = $q['key'];
        $reply = mb_strtolower(trim($answer, " \t\n\r.!"));
        $yes = in_array($reply, ['yes', 'ஆம்', 'ஆமாம்', 'aama', 'aamam', 'ama'], true)
            || ($q['type'] === 'shared' && in_array($reply, ['same', 'same customer', 'yes, same customer'], true))
            || ($q['type'] === 'masters' && in_array($reply, ['use the default customer group', 'yes, use the default customer group'], true));
        if ($q['type'] === 'detail') {
            if ($key !== '' && in_array($reply, ['skip', 'defer'], true)) {
                if (!empty($q['sku_entry']) || $q['field'] === 'lab_route') {
                    foreach ($q['affected_rows'] as $number) $state['rows']['row-'.($number - 1)]['deferred'] = true;
                } else {
                    $state['rows'][$key]['deferred'] = true;
                }
                return;
            }
            app(CapabilityComposition::class)->batchSkill($actor, BatchIntake::action($state))
                ->answerWithActor($state, $q, $answer, $actor, $task);
            if ($key !== '') {
                foreach ($q['affected_rows'] ?? [] as $number) {
                    $this->syncRowRevision($state, 'row-'.($number - 1));
                }
            }
            return;
        }
        if ($reply === 'defer' || $reply === 'skip') {
            if ($key !== '') {
                if (($q['type'] === 'customer_details' || !empty($q['conflict'])) && isset($state['dependencies'][$key]['proposal'])) {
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
            $customerSkill = app(CustomerMasterSkill::class);
            $fields = $customerSkill->parseDetails($answer, false);
            $gstStatus = $customerSkill->parseGstStatus($answer, !empty($fields['tax_no']));
            if (!$fields && preg_match('/^\+?[\d ()-]{7,22}$/D', $answer)) {
                $fields = ['phone_number' => $answer];
            }
            if (!$fields && $gstStatus === null) {
                throw ValidationException::withMessages(['answer' => $q['message']]);
            }
            if ($gstStatus !== null) {
                $state['dependencies'][$key]['gst_status'] = $gstStatus;
                if (in_array($gstStatus, ['unregistered', 'unknown'], true)) {
                    $fields['tax_no'] = null;
                    unset($state['dependencies'][$key]['details']['tax_no']);
                }
            }
            if ($fields !== []) {
                $this->applyMasterUpdate($actor, $task, $state, $key, $fields, false);
            }
            $this->stageIfReady($actor, $task, $state, $key);
            return;
        }
        if ($q['type'] === 'name') {
            validator(['name' => $answer], ['name' => 'required|string|max:120'])->validate();
            foreach (array_keys($state['dependencies'][$key]['members']) as $row) {
                $state['rows'][$row]['corrected_name'] = $answer;
                unset($state['rows'][$row]['remember']);
                $state['rows'][$row]['revision']++;
                $this->syncRowRevision($state, $row);
            }
            $state['dependencies'][$key]['split'] = false;
            return;
        }
        if ($q['type'] === 'shared' && $yes) {
            $state['dependencies'][$key]['confirmed'] = true;
            return;
        }
        if ($q['type'] === 'shared' && in_array($reply, ['no', 'இல்லை', 'illai', 'illa', 'different', 'different customers'], true)) {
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
            if (!empty($q['conflict'])) {
                if (isset($state['dependencies'][$key]['proposal'])) {
                    $this->applyMasterUpdate($actor, $task, $state, $key, [], false);
                }
                if ($selected === 'none') {
                    $state['dependencies'][$key]['correct_conflict'] = true;
                    return;
                }
                $name = \App\Models\Customer::where('company_id', $actor->companyId)
                    ->where('is_active', true)->findOrFail($selected)->name;
                foreach ($state['dependencies'][$key]['members'] as $row => $_) {
                    $state['rows'][$row]['corrected_name'] = $name;
                }
                unset($state['dependencies'][$key]['details'], $state['dependencies'][$key]['provenance']);
            }
            if ($selected === 'none') {
                $state['dependencies'][$key]['declined_match'] = true;
                return;
            }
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
        $inspectSlots = $data + array_filter(['_conversation_gst_status' => $state['dependencies'][$key]['gst_status'] ?? null]);
        $check = app(ActionReadinessService::class)->inspect($actor, CustomerSetupConversation::KEY, $inspectSlots, $task->thread_id, $minimal);
        if ($check['ready_to_stage']) {
            if (isset($state['dependencies'][$key]['proposal'])) {
                $this->applyMasterUpdate($actor, $task, $state, $key, [], false);
                $data = $state['dependencies'][$key]['details'];
            }
            $this->dependencies->propose($actor, $task, $state, $key, $data, $minimal);
        }
    }

    /** Validate the complete question set under the existing task lock and transaction. */
    private function submitCustomerAnswers(AiPrincipal $actor, AiMediaProcessingTask $task, array &$state, array $view, array $answers): void
    {
        $pending = array_column($view['missing_customers'], null, 'key');
        $keys = array_column($answers, 'key');
        // The guided form submits the current customer. Older clients can still submit the complete set atomically.
        abort_unless($keys === [$view['question']['key']] || (count($keys) === count($pending) && !array_diff(array_keys($pending), $keys)),
            409, 'The customer list changed. Refresh and review the current questions.');
        unset($state['undo'], $state['undo_rows']);
        $ready = app(ActionReadinessService::class);
        $seen = [];
        foreach ($answers as $index => $answer) {
            $key = $answer['key'];
            $fields = $answer['fields'] ?? [];
            try {
                if ($answer['defer']) {
                    if ($fields) {
                        throw ValidationException::withMessages(['fields' => 'Deferred customers cannot include changes.']);
                    }
                    if (isset($state['dependencies'][$key]['proposal'])) {
                        $this->applyMasterUpdate($actor, $task, $state, $key, [], false);
                    }
                    $state['dependencies'][$key]['deferred'] = true;
                    continue;
                }
                if (!$fields || array_key_exists('customer_group_id', $fields)) {
                    throw ValidationException::withMessages(['fields' => 'Provide customer details for the selected group.']);
                }
                $this->applyMasterUpdate($actor, $task, $state, $key, $fields, false);
                unset($state['dependencies'][$key]['correct_conflict']);
                $dep = $state['dependencies'][$key];
                $slots = $dep['details'] + array_filter(['_conversation_gst_status' => $dep['gst_status'] ?? null]);
                $check = $ready->inspect($actor, CustomerSetupConversation::KEY, $slots, $task->thread_id);
                if (!$check['ready_to_stage']) {
                    if (count($answers) === 1 && $this->customerConflict($actor, $key, $slots, $check, array_keys($dep['members']), $task->extraction_id)) {
                        return;
                    }
                    throw ValidationException::withMessages($check['invalid_fields'] ?: ['fields' => $check['next_action']]);
                }
                foreach (['name' => 'customer name', 'company_name' => 'company name', 'tax_no' => 'GSTIN'] as $field => $label) {
                    $value = mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) ($slots[$field] ?? ''))));
                    if ($value === '') continue;
                    if (isset($seen[$field][$value])) {
                        throw ValidationException::withMessages([$field => "Same {$label} as {$seen[$field][$value]}. Correct it or defer this customer."]);
                    }
                    $seen[$field][$value] = $slots['name'];
                }
            } catch (ValidationException $e) {
                throw ValidationException::withMessages(["customer_answers.$index" => $pending[$key]['name'].' · '.collect($e->errors())->flatten()->first()]);
            }
        }
        foreach ($answers as $answer) {
            if (!$answer['defer']) {
                $this->stageIfReady($actor, $task, $state, $answer['key']);
            }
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
        if (array_key_exists('company_name', $filtered) && blank($filtered['company_name'])) {
            unset($merged['company_name']);
        }
        if (($filtered['gst_registration_type'] ?? null) === 'unregistered') {
            $merged['gst_registration_type'] = 'unregistered';
            unset($merged['tax_no']);
            $dependency['gst_status'] = 'unregistered';
        } elseif (($filtered['gst_registration_type'] ?? null) === 'registered' || !empty($merged['tax_no'])) {
            $merged['gst_registration_type'] = 'registered';
            $dependency['gst_status'] = 'registered';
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
        }
        if ($restage) $this->stageIfReady($actor, $task, $state, $dependencyKey);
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
            if (($dep['entity'] ?? '') !== 'customer' || !empty($dep['resource_id'])
                || (!isset($dep['proposal']) && empty($dep['details']['customer_group_id']))) {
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
        $draft = collect($updated['missing_customers'])->firstWhere('key', $matchedKey);
        $newName = $master['preview']['name'] ?? $draft['name'] ?? $changes['name'] ?? $matchedCurrentName;
        $next = $updated['question']['message'] ?? $updated['notice'] ?? 'Review the register.';
        $summary = $master
            ? "Customer draft for “{$newName}” is ready for approval."
            : "Updated draft customer details for “{$newName}”.";

        return [
            'status' => $master ? 'proposal_created' : 'needs_input',
            'action_key' => $updated['action_key'],
            'stage' => $updated['stage'],
            'batch_task_id' => $task->id,
            'dependency_key' => $matchedKey,
            'revision' => $updated['revision'],
            'skill' => $skill->auditMetadata(),
            'missing_details' => $master['missing_details'] ?? ($draft ? $skill->missingDetails($draft['details'])['summary'] : ''),
            'message' => $summary.' '.$next,
            'can_prepare_proposal' => false,
        ];
    }
}
