<?php

declare(strict_types=1);

namespace App\Ai\Conversation;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\DTOs\WorkflowTaskContext;
use App\Ai\Knowledge\BusinessWorkflowPlanner;
use App\Ai\Services\ActionSecurity;
use App\Ai\Services\PrepareOperationGuard;
use App\Ai\Services\TaskCorrectionService;
use App\Ai\Services\WorkflowTaskStateService;
use App\Ai\Skills\CustomerMasterSkill;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class DialogueDraftDispatcher
{
    public function __construct(private ActiveThreadContextResolver $resolver, private TaskCorrectionService $corrections,
        private WorkflowTaskStateService $state) {}

    public function apply(AiPrincipal $actor, string $thread, array $input, array $plan): array
    {
        if (isset($plan['reply'])) return $this->reply($plan['reply']);
        $target = $plan['target'];
        $control = $plan['control'] ?? '';
        $id = $target['id'];
        $ops = $plan['ops'] ?? [];
        if ($target['kind'] === 'plans') {
            $planner = app(BusinessWorkflowPlanner::class);
            $current = $planner->inspect($actor, $id);
            if ($current['revision'] !== $target['revision']) throw new ConflictHttpException('Workflow changed.');
            match ($control) {
                'pause' => $planner->pause($actor, $id, $target['revision']),
                'resume','continue' => $planner->resume($actor, $id, $target['revision']),
                'cancel' => $planner->cancel($actor, $id, $target['revision']),
                default => throw ValidationException::withMessages(['workflow' => 'Only draft corrections can be undone.']),
            };
            return $this->reply('Workflow '.$planner->inspect($actor, $id)['status'].'.');
        }
        if (in_array($target['focus']['type'] ?? '', ['shortage', 'fulfilment'], true) && in_array('answer_question', array_column($ops, 'type'), true)) {
            return $this->reply($target['focus']['type'] === 'fulfilment'
                ? 'Choose one of the fulfilment routes shown in the register.'
                : 'Enter the supplier, unit cost or payment terms requested in the current purchase question.');
        }
        $buying = ($target['kind'] ?? '') === 'batches' && ($target['focus']['type'] ?? '') === 'shortage'
            && isset($plan['answer']);
        $key = match (true) {
            $buying => \App\Ai\Planning\ShortageProcurement::ACTION,
            in_array($control, ['resolve_shortage', 'procure_shortage'], true),
            ($target['focus']['type'] ?? '') === 'fulfilment', isset($plan['prepare_row']) => \App\Ai\Planning\BatchIntake::ORDER,
            $target['kind'] === 'batches' => $target['focus']['action_key'] ?? \App\Ai\Planning\BatchIntake::action($target),
            default => $target['action'] ?? CustomerSetupConversation::KEY,
        };
        abort_unless($this->resolver->allowed($actor, $key), 403);
        app(PrepareOperationGuard::class)->assertAllowed($actor, $key, $actor->turnScope?->channel ?: 'sdk');
        if (count($ops) === 1 && $ops[0]['type'] === 'lookup_customers') {
            $query = trim($ops[0]['value']);
            abort_unless($target['kind'] === 'batches' && mb_strlen($query) >= 2 && !strpbrk($query, '%_'), 422);
            $matches = app(\App\Services\Optical\OpticalRegisterRules::class)->customers(app(ActionSecurity::class)->context($actor), $query);
            return $this->reply($matches->take(5)->map(fn ($c) => $c->name.' #'.$c->id)->implode(', ') ?: 'No active customer matched.');
        }
        if ($target['kind'] === 'batches') return $this->batch($actor, $thread, $target, $input, $plan);
        if ($target['kind'] === 'recent') {
            $customer = \App\Models\Customer::where('company_id', $actor->companyId)->where('is_active', true)
                ->whereKey($id)->lockForUpdate()->first();
            if (!$customer || (isset($target['name']) && mb_strtolower(trim($customer->name)) !== mb_strtolower(trim($target['name'])))) {
                throw new ConflictHttpException('Customer changed. Check the current customer name and try again.');
            }
            $task = $this->state->createTask(new WorkflowTaskContext($actor, app(ActionSecurity::class)->context($actor),
                threadId: $thread), $key, initialSlots: ['customer_id' => $id]);
            $id = $task['id'];
            $target['revision'] = (int) $task['revision'];
        }
        $task = $this->state->getTask($actor, $id, true);
        if ($task['thread_id'] !== $thread || $task['action_key'] !== $key || (int) $task['revision'] !== $target['revision']
            || !app(ActiveWorkflowTaskResolver::class)->activeTasks($actor, $thread, $id)->exists()) {
            throw new ConflictHttpException('Draft changed. Reload the current draft.');
        }
        $slots = json_decode($task['slots_json'], true, flags: JSON_THROW_ON_ERROR);
        if ($control === 'cancel') {
            $this->state->cancelTask($actor, $id);
            return ['status' => 'cancelled', 'message' => 'Draft cancelled.', 'task_id' => $id, 'task_revision' => $target['revision'] + 1, 'action_key' => $key];
        }
        if (in_array($control, ['pause','resume','continue'], true)) {
            $slots['_dialogue_paused'] = $control === 'pause';
            $updated = $this->state->updateTaskState($actor, $id, $target['revision'], $slots);
            return $this->reply($control === 'pause' ? 'Draft paused.' : $target['readiness']['next_action'])
                + ['task_id' => $id, 'task_revision' => $updated['revision'], 'action_key' => $key];
        }
        $patch = [];
        $reverse = [];
        $provenance = json_decode($task['provenance_json'] ?: '{}', true, flags: JSON_THROW_ON_ERROR);
        $stage = false;
        $newLines = [];
        $allowed = $this->resolver->fields($key);
        if (str_starts_with($control, 'undo')) {
            $last = $provenance['dialogue_undo'] ?? null;
            if (!$last || $last['revision'] !== $target['revision']) return $this->reply('No recent draft correction can be undone.');
            $patch = $last['patch'];
        }
        foreach ($ops as $op) {
            if ($op['type'] === 'stage_proposal') {
                $stage = true;
                continue;
            }
            $field = $op['field'];
            $properties = $op['row'] > 0 ? $allowed['line_fields'] : $allowed['fields'];
            if (!in_array($field, $properties, true)) {
                throw ValidationException::withMessages(['field' => 'That field is not available for this draft.']);
            }
            if ($op['type'] === 'add_line') {
                abort_unless($op['row'] > 0 && $op['value'] !== '' && !isset($newLines[$op['row']][$field]), 422);
                $newLines[$op['row']][$field] = $op['value'];
                continue;
            }
            abort_unless($op['type'] === 'update_draft_fields' && $op['value'] !== '' && !str_starts_with($field, '_')
                && !($field === 'customer_id' && $key === CustomerUpdateConversation::KEY), 422);
            if ($op['row'] > 0) {
                $line = $slots['items'][$op['row']-1]['client_line_id'] ?? null;
                abort_unless($line && preg_match('/^\w+$/D', $field), 422);
                $field = 'items['.$line.'].'.$field;
            }
            $prior = $op['row'] > 0 ? ($slots['items'][$op['row']-1][$op['field']] ?? null) : ($slots[$field] ?? null);
            $reverse[] = ['field' => $field, 'value' => $prior, 'confirmation' => 'user_edited'];
            $patch[] = ['field' => $field, 'value' => $this->value($actor, $field, $op['value']), 'confirmation' => 'model_extracted'];
        }
        foreach ($newLines as $line) {
            $lineId = 'line-'.\Illuminate\Support\Str::uuid();
            $patch[] = ['operation' => 'add_line', 'field' => 'items', 'value' => ['client_line_id' => $lineId] + $line];
            $reverse[] = ['operation' => 'remove_line', 'field' => 'items', 'line_id' => $lineId];
        }
        abort_unless($patch || $stage, 422);
        $result = $this->corrections->applyCorrections($actor, $id, $target['revision'], $patch, $input['client_turn_id'] ?? null);
        $task = $result['task'];
        $evaluation = $result['evaluation'];
        if ($patch) {
            if ($reverse) {
                $provenance['dialogue_undo'] = ['revision' => (int) $task['revision'], 'patch' => $reverse,
                    'fields' => $provenance['dialogue_fields'] ?? []];
                foreach ($patch as $change) {
                    $provenance['dialogue_fields'][$change['field']] = ['source' => isset($input['voice_source']) ? 'voice' : 'user_message',
                        'confirmed' => true, 'revision' => (int) $task['revision']];
                }
            } else {
                $provenance['dialogue_fields'] = $last['fields'];
                unset($provenance['dialogue_undo']);
            }
            DB::table('ai_workflow_tasks')->where(['id' => $id, 'actor_id' => $actor->actorId,
                'company_id' => $actor->companyId, 'revision' => $task['revision']])
                ->update(['provenance_json' => json_encode($provenance, JSON_THROW_ON_ERROR)]);
        }
        $readiness = app(\App\Ai\Services\ActionReadinessService::class)->inspect($actor, $key,
            json_decode($task['slots_json'], true, flags: JSON_THROW_ON_ERROR), $thread);
        if (!$readiness['ready_to_stage'] && $evaluation->isReady()) {
            return $this->reply($readiness['next_action']) + ['task_id' => $id, 'task_revision' => (int) $task['revision'],
                'action_key' => $key, 'readiness' => $readiness, 'can_prepare_proposal' => false];
        }
        if ($stage && $evaluation->isReady()) {
            $result = $this->corrections->prepareProposal($actor, $task, $evaluation);
            if (isset($customer) && count($ops) === 2 && ($ops[0]['field'] ?? '') === 'name') {
                $result['message'] = 'Review the name change for Customer #'.$customer->id.' from “'.$customer->name
                    .'” to “'.$ops[0]['value'].'”. The ERP record will change only after approval.';
            }
            return $result;
        }
        $issue = $evaluation->firstBlockingIssue();
        return $this->reply($issue ? $issue->label.' — '.$issue->reason : 'Draft ready. Say “prepare for review” to stage it.')
            + ['task_id' => $id, 'task_revision' => (int) $task['revision'], 'action_key' => $key,
                'required_inputs' => $evaluation->issuesArray(), 'readiness' => $readiness, 'can_prepare_proposal' => $evaluation->isReady(),
                'skill' => ['id' => app(\App\Ai\Skills\RequirementSkills::class)->forAction($key)->id, 'version' => 1]];
    }

    private function value(AiPrincipal $actor, string $field, string $value): string|int
    {
        if ($field !== 'customer_group_id') return $value;
        $groups = DB::table('customer_groups')->where('company_id', $actor->companyId)->where('is_active', true);
        $ids = (ctype_digit($value) ? $groups->where('id', $value) : $groups->where('name', $value))->limit(2)->pluck('id');
        if ($ids->count() !== 1) throw ValidationException::withMessages(['group' => 'Specify one current customer group.']);
        return (int) $ids->first();
    }

    private function batch(AiPrincipal $actor, string $thread, array $target, array $input, array $plan): array
    {
        if (isset($plan['prepare_row'])) {
            return DB::transaction(function () use ($actor, $target, $thread, $plan) {
                $task = app(\App\Ai\Planning\BatchDependencies::class)->locked($actor, $target['id']);
                abort_unless($task->thread_id === $thread && $task->state_version === $target['revision'], 409);
                $view = app(BatchConversation::class)->turn($actor, $task->id, []);
                $index = $plan['prepare_row'] - 1;
                $key = 'row-'.$index;
                $check = $view['checks'][$key] ?? [];
                if ($view['goal'] !== 'sales_order' || ($view['outcomes'][$key] ?? null) !== 'ready'
                    || !isset($check['check']) || $view['revision'] !== $target['revision']) {
                    return $this->reply($check['issue'] ?? 'Review this row in the current register before preparing it.');
                }
                $result = app(\App\Ai\Multimodal\Services\OpticalRegisterSales::class)->review(
                    $actor, $task->id, $index, ['mode' => 'prepare', 'confirmed' => true, 'check' => $check['check']] + $check['input']);
                $view = app(BatchConversation::class)->turn($actor, $task->id, []);
                return $this->reply('Sales order for row '.$plan['prepare_row'].' prepared for approval. '
                    .($view['question']['message'] ?? 'Review the pending proposal.')) + [
                    'action_key' => \App\Ai\Planning\BatchIntake::ORDER, 'batch_task_id' => $task->id,
                    'batch_revision' => $view['revision'], 'summary' => $view['summary'],
                    'proposal_id' => $result['proposal']['id'],
                ];
            });
        }
        $data = ['revision' => $target['revision']];
        $ops = [];
        if (isset($plan['control'])) {
            $data['command'] = match ($plan['control']) {
                'undo', 'undo last correction' => 'undo',
                'resume deferred' => 'resume',
                'resume','continue' => !empty($target['paused']) ? 'continue' : 'resume',
                default => $plan['control'],
            };
        }
        // Never let a model supply a missing sign. The register accepts direct signed replies.
        $powers = ['RE.sph', 'RE.cyl', 'LE.sph', 'LE.cyl'];
        if (in_array($target['focus']['field'] ?? '', $powers, true)
            && (isset($plan['answer']) || in_array('answer_question', array_column($plan['ops'] ?? [], 'type'), true))) {
            $value = \App\Ai\Skills\OpticalPrescription::reading($input['message'] ?? '');
            if (!\App\Ai\Skills\OpticalPrescription::signedPower($value)) {
                return $this->reply('Choose the signed value in the register or enter it exactly as written.');
            }
            $plan['answer'] = $value;
            $plan['ops'] = [];
        }
        if (isset($plan['answer'])) {
            $data += ['answer' => $plan['answer'], 'question_id' => $target['focus']['id']];
        }
        foreach ($plan['ops'] ?? [] as $op) {
            if ($op['type'] === 'answer_question' && count($plan['ops']) === 1) {
                if (($target['focus']['type'] ?? null) === 'match') {
                    return $this->reply('Choose a displayed customer or enter its ID in the current question.');
                }
                if (!empty($target['focus']['sku_entry']) || in_array($target['focus']['field'] ?? null, ['product_type', 'RE.identity', 'LE.identity', 'RE.product_id', 'LE.product_id', 'family.confirm'], true)) {
                    return $this->reply('Confirm the product using the current question in the register.');
                }
                if (($target['focus']['type'] ?? null) === 'customer_details') {
                    return $this->reply('Specify the row and the customer details to change.');
                }
                abort_unless($op['value'] !== '' && isset($target['focus']['id']), 422);
                $data += ['answer' => $op['value'], 'question_id' => $target['focus']['id']];
                continue;
            }
            $numbers = [$op['row']];
            if ($op['row'] === 0 && $op['field'] === 'customer_group_id' && $op['type'] === 'update_draft_fields'
                && preg_match('/\b(?:all|everyone|ellarukum|ellarukkum)\b|அனைவரு|எல்லா/iu', $input['message'])) {
                $numbers = array_keys(array_filter($target['rows'], fn ($r) => !$r['linked'] && !$r['pending'] && !$r['deferred']));
                if (count($numbers) > 20) return $this->reply('Please select up to 20 rows at a time.');
            }
            foreach ($numbers as $n) {
                if (!in_array($n, $target['visible'], true)) return $this->reply('Which register row should I change?');
                $row = $target['rows'][$n];
                $key = $row['key'];
                $binding = ['row' => 'row-'.($n-1), 'key' => $key, 'type' => $op['type']];
                if ($op['type'] === 'update_draft_fields') {
                    $field = $op['field'];
                    abort_unless(in_array($field, app(CustomerMasterSkill::class)->allowedFields(), true) && $op['value'] !== '', 422);
                    $value = $this->value($actor, $field, $op['value']);
                    if (isset($ops[$key]['fields'][$field]) && $ops[$key]['fields'][$field] !== $value) {
                        return $this->reply('Two values refer to the same customer. Which value should I keep?');
                    }
                    $ops[$key] ??= $binding;
                    $ops[$key]['fields'][$field] = $value;
                } else {
                    abort_unless(in_array($op['type'], ['correct_row','stage_proposal','defer_item'], true), 422);
                    if ($op['type'] === 'correct_row' && in_array($op['field'], $powers, true)) {
                        return $this->reply('Use the register to correct the signed power for this eye.');
                    }
                    abort_if($op['type'] === 'correct_row' && in_array($op['field'], ['RE.identity','LE.identity'], true), 422);
                    $ops[] = $binding + $op;
                }
            }
        }
        if (!empty($ops)) {
            $linkedCustomerOps = array_values(array_filter($ops, static fn (array $op): bool => ($op['type'] ?? '') === 'update_draft_fields'));
            if (count($linkedCustomerOps) === 1 && count($ops) === 1) {
                $rowIdx = 1 + (int) substr((string) $linkedCustomerOps[0]['row'], 4);
                $linkedRow = $target['rows'][$rowIdx] ?? [];
                if (!empty($linkedRow['linked']) && !empty($linkedRow['customer_id'])) {
                    if (!$this->resolver->allowed($actor, CustomerUpdateConversation::KEY)) {
                        return $this->reply('Customer #'.$linkedRow['customer_id'].' is already created. Customer updates require edit access.');
                    }
                    return app(CustomerUpdateConversation::class)->startFromIntent($actor, $thread, [
                        'target_name' => (string) ($linkedRow['name'] ?? ''),
                        'changes' => (array) ($linkedCustomerOps[0]['fields'] ?? []),
                        'mode' => 'update',
                    ]);
                }
            }
            $conflicting = array_intersect(array_column(array_filter($ops, fn ($op) => $op['type'] === 'defer_item'), 'key'),
                array_column(array_filter($ops, fn ($op) => $op['type'] !== 'defer_item'), 'key'));
            if ($conflicting) return $this->reply('Should I change this customer or defer it?');
        }
        $view = app(BatchConversation::class)->turn($actor, $target['id'], $data, $ops);
        $message = $view['question']['message'] ?? $view['notice'] ?? 'Review the register and pending proposals.';
        if ($view['cancelled']) $message = 'Register cancelled.';
        if (($data['command'] ?? '') === 'pause') $message = 'Register paused. Say “continue” to resume.';
        if (($view['question']['type'] ?? '') === 'customer_details'
            && ($view['missing_customers'][0]['readiness']['missing_required'] ?? []) === ['phone_number']) {
            $name = $view['missing_customers'][0]['name'];
            $message = match ($plan['language'] ?? 'en') {
                'ta' => $name.' வாடிக்கையாளரின் தொலைபேசி எண் என்ன? பல எண்களையும் வரிசை எண்ணுடன் அனுப்பலாம்.',
                'tanglish' => $name.' phone number enna? Row number-oda pala numbers-um anuppalaam.',
                default => $message,
            };
        }
        if (isset($view['fulfilment']) && (($view['question']['type'] ?? '') === 'fulfilment' || !$view['question'])) {
            return $this->reply($message) + ['action_key' => \App\Ai\Planning\BatchIntake::ORDER,
                'batch_task_id' => $target['id'], 'batch_revision' => $view['revision'],
                'skill' => ['id' => 'requirements-fulfilment', 'version' => 1], 'summary' => $view['summary']];
        }
        if (isset($view['procurement']) && (($view['question']['type'] ?? '') === 'shortage' || !$view['question'])) {
            return $this->reply($message) + ['action_key' => \App\Ai\Planning\ShortageProcurement::ACTION,
                'batch_task_id' => $target['id'], 'batch_revision' => $view['revision'],
                'skill' => ['id' => 'requirements-buying', 'version' => 1], 'summary' => $view['summary']];
        }
        $skill = app(\App\Ai\Skills\RequirementSkills::class)->forAction($view['action_key']);
        return $this->reply($message) + ['action_key' => $view['action_key'], 'batch_task_id' => $target['id'],
            'batch_revision' => $view['revision'], 'stage' => $view['stage'],
            'skill' => ['id' => $skill->id, 'version' => $skill->version], 'summary' => $view['summary']];
    }

    private function reply(string $message): array
    {
        return ['status' => 'needs_input', 'message' => $message];
    }
}
