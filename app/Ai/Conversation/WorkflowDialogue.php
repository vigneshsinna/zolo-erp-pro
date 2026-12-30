<?php

declare(strict_types=1);

namespace App\Ai\Conversation;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Gateway\ApprovedModelGateway;
use App\Ai\Planning\AgentBudget;
use App\Ai\Planning\BatchIntake;
use App\Ai\Services\ActionReadinessService;
use App\Ai\Services\AiFeatureGate;
use App\Ai\Skills\CustomerMasterSkill;
use App\Ai\Skills\RequirementSkills;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Runs outside the transaction. The model receives opaque per-turn aliases, never dispatch IDs. */
final class WorkflowDialogue
{
    public function __construct(private ActiveThreadContextResolver $resolver) {}

    public function interpret(AiPrincipal $actor, string $thread, array $input): ?array
    {
        if (!BatchIntake::enabled($actor->companyId) || !empty($input['choice_set_id']) || !empty($input['customer_photo'])
            || !empty($input['supplier_photo']) || app(AiFeatureGate::class)->isReadOnly($actor->companyId)) return null;
        $message = trim($input['message']);
        $text = mb_strtolower(rtrim($message, '.!'));
        $guide = $this->guide($actor, $thread, $text);
        if ($guide) return ['reply' => $guide];
        $snapshot = $this->resolver->resolve($actor, $thread);
        $targets = [];
        foreach (['tasks','batches','plans'] as $kind) {
            foreach ($snapshot[$kind] as $id => $item) {
                if (!empty($input['active_task_id']) && $input['active_task_id'] !== $id) continue;
                $targets[$kind.(count($targets)+1)] = compact('kind','id') + $item;
            }
        }
        $discover = \App\Ai\Skills\RuntimeSkillSelector::requestsFulfilment($message);
        if ($discover || BatchIntake::requestsShortage($message)) {
            $only = count($targets) === 1 ? reset($targets) : null;
            if (($only['kind'] ?? null) !== 'batches' || ($only['goal'] ?? null) !== 'sales_order'
                || empty($input['client_turn_id'])) {
                return ['reply' => 'Select one active sales order register or attach the customer orders with this instruction.'];
            }
            if ($only['paused']) return ['reply' => 'Resume the register before resolving stock shortages.'];
            return ['target' => $only, 'control' => $discover ? 'resolve_shortage' : 'procure_shortage'];
        }
        $recent = collect($snapshot['receipts'])->firstWhere('type', 'customer');
        if ($recent && preg_match('/\b(?:customer (?:that )?(?:(?:i|we|you) )?just created|just created customer|last customer|the new customer)\b/i', $message)) {
            if (preg_match('/^(?:who|which|what|show|tell me)\b/i', $message)) {
                return ['reply' => 'Customer #'.$recent['id'].' was created in this thread.'];
            }
            if ($this->resolver->allowed($actor, CustomerUpdateConversation::KEY)) {
                $targets = ['recent' => ['kind' => 'recent', 'id' => (int) $recent['id'], 'action' => CustomerUpdateConversation::KEY]];
            } else {
                return ['reply' => 'Customer #'.$recent['id'].' was created. Customer updates require edit access.'];
            }
        }
        // Resolve a precise correction against this thread before spending a provider
        // request. Never auto-select the first substring match for a named rename.
        $intent = app(CustomerMasterSkill::class)->parseCorrectionIntent($message);
        if (($intent['mode'] ?? null) === 'rename' && empty($input['active_task_id'])
            && !empty($input['client_turn_id']) && !isset($targets['recent'])
            && !preg_match('/[,;\r\n]|\b(?:and|then|phone|mobile|email|skip|defer|approve|reject)\b/iu', $intent['changes']['name'])) {
            $exact = $this->namedRename($actor, $snapshot, $intent);
            if ($exact !== null) return $exact;
        }
        $looksLikeCustomerEdit = (bool) preg_match('/\b(?:change|update|correct|rename|edit|set|add|complete|fill|phone|mobile|whatsapp|email|gstin|gst|address|city|state|postal|pin|credit|alias)\b/i', $message)
            && !preg_match('/^(?:who|which|what\s+is|show|list|how\s+much)\b/i', $message);
        if ($looksLikeCustomerEdit && !isset($targets['recent']) && empty($input['active_task_id']) && ($intent['mode'] ?? null) !== 'rename') {
            $matchedCustomer = null;
            foreach ($snapshot['receipts'] as $receipt) {
                $rName = trim((string) ($receipt['name'] ?? ''));
                if (($receipt['type'] ?? '') === 'customer' && $rName !== '' && mb_stripos($message, $rName) !== false) {
                    $matchedCustomer = ['id' => (int) $receipt['id'], 'name' => $rName];
                    break;
                }
            }
            if ($matchedCustomer === null) {
                foreach ($snapshot['batches'] as $batch) {
                    foreach ($batch['rows'] ?? [] as $row) {
                        $rName = trim((string) ($row['name'] ?? ''));
                        if (!empty($row['linked']) && !empty($row['customer_id']) && $rName !== '' && mb_stripos($message, $rName) !== false) {
                            $matchedCustomer = ['id' => (int) $row['customer_id'], 'name' => $rName];
                            break 2;
                        }
                    }
                }
            }
            if ($matchedCustomer !== null) {
                if ($this->resolver->allowed($actor, CustomerUpdateConversation::KEY)) {
                    $targets = ['recent' => ['kind' => 'recent', 'id' => $matchedCustomer['id'], 'name' => $matchedCustomer['name'], 'action' => CustomerUpdateConversation::KEY]];
                } else {
                    return ['reply' => 'Customer #'.$matchedCustomer['id'].' was created. Customer updates require edit access.'];
                }
            }
        }
        if (isset($input['expected_task_revision'], $input['active_task_id'])
            && (int) $input['expected_task_revision'] !== (int) ($snapshot['tasks'][$input['active_task_id']]['revision']
                ?? $snapshot['batches'][$input['active_task_id']]['revision'] ?? -1)) {
            throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException('Draft changed. Reload the current draft.');
        }
        if (!$targets && !$snapshot['proposals']) return null;
        if (preg_match('/^(?:approve|reject|execute|post|submit)\b/i', $text)) {
            return ['reply' => 'Use the approval or rejection controls on the current proposal.'];
        }
        if (in_array($text, ['show pending work','status','what is missing','what is missing?','what next','what next?'], true)) {
            return ['reply' => $this->summary($snapshot)];
        }
        if (!$targets) return null;
        $only = count($targets) === 1 ? reset($targets) : null;
        if (($only['kind'] ?? null) === 'batches' && empty($only['paused']) && empty($input['choice_id'])) {
            $focus = $only['focus'];
            $options = $focus['options'] ?? [];
            if (!empty($focus['sku_entry'])) {
                if (in_array($text, array_map('mb_strtolower', $focus['codes'] ?? []), true)) {
                    return ['target' => $only, 'answer' => 'sku:'.$message];
                }
                if (preg_match('/^(?:use\s+)?sku[:\s]+(.{1,80})$/iuD', $message, $sku)) {
                    return ['target' => $only, 'answer' => 'sku:'.trim($sku[1])];
                }
            }
            // Resolve an explicit ID only against this revision's actual choices, never by row position.
            if (isset($focus['id']) && !array_is_list($options)
                && preg_match('/^(?:(?:use|choose|select|link)\s+)?#?(\d+)$/iD', $text, $id)
                && isset($options[$id[1]])) {
                return ['target' => $only, 'answer' => $id[1]];
            }
        }
        if ((app(ConversationDirectoryIntent::class)->isReadOnlyQuestion($message) && !isset($targets['recent']))
            || app(ConversationChoices::class)->isSelection($message, $input)
            || app(CustomerSetupConversation::class)->start($message) !== null
            || app(SupplierSetupConversation::class)->start($message) !== null) return null;
        if (in_array($text, ['pause','continue','resume','resume deferred','undo','undo last correction','cancel'], true)) {
            return !$only ? ['reply' => 'Which draft or workflow should I use?'] : ['target' => $only, 'control' => $text];
        }
        if ($only && !empty($only['paused'])) return ['reply' => 'This draft is paused. Say “continue” to resume.'];
        if (($only['kind'] ?? null) === 'batches') {
            if (($only['goal'] ?? null) === 'sales_order' && !empty($input['client_turn_id'])
                && preg_match('/^prepare (?:sales order )?row ([1-9]\d{0,2}) for review$/D', $text, $match)) {
                return ['target' => $only, 'prepare_row' => (int) $match[1]];
            }
            $focus = $only['focus'];
            if (!empty($focus['id']) && (in_array($text, ['yes','no','ஆம்','ஆமாம்','aama','aamam','ama','இல்லை','illai','illa','skip','defer','stage minimal drafts now, complete later'], true)
                || (!array_is_list($focus['options']) && array_key_exists($text, $focus['options']))
                || ($focus['type'] === 'shortage' && preg_match('/^[\p{L}\d .&_-]{1,100}$/uD', $text))
                || ($focus['type'] === 'customer_details' && preg_match('/^row\s+\d+\s+phone\b/i', $text))
                || ($focus['type'] === 'shared' && preg_match('/^(?:yes|same customer|ஆம்|aama)(?:, same customer)?[.;]\s*(?:leave|defer|skip) (?:row|order) \d+(?: for later)?\.?$/iuD', $text))
                || ($focus['type'] === 'detail' && preg_match('/^(?:[+-]?\d{1,9}(?:\.\d{1,4})?|\d{4}-\d\d-\d\d)$/D', $text))
                || in_array($text, array_map('mb_strtolower', $focus['options']), true)
                || ($focus['type'] === 'customer_details' && preg_match('/^\+?\d{7,15}$/D', $text)))) {
                return ['target' => $only, 'answer' => $message];
            }
        }
        if (($only['kind'] ?? null) === 'tasks' && preg_match('/^(?:yes|no|preview(?: customer| supplier)?|skip(?: contact| address| credit)?)$/i', $text)) return null;
        if (empty($input['client_turn_id'])) return ['reply' => 'Resend this message from the current chat to keep draft changes safe.'];
        $payload = ['message' => $message, 'targets' => [], 'recent' => $snapshot['receipts'], 'pending' => $snapshot['proposals']];
        // A selected draft limits dispatch while retaining context from the rest of this thread.
        if (!empty($input['active_task_id']) || isset($targets['recent'])) {
            $payload['other_work'] = [
                'tasks' => array_column($snapshot['tasks'], 'action'),
                'registers' => array_column($snapshot['batches'], 'goal'),
                'plans' => array_column($snapshot['plans'], 'name'),
            ];
        }
        foreach ($targets as $alias => $target) {
            $public = array_diff_key($target, array_flip(['id','revision','rows']));
            if ($target['kind'] === 'batches') {
                $public['fields'] = ($target['focus']['action_key'] ?? null) === CustomerSetupConversation::KEY
                    ? app(CustomerMasterSkill::class)->allowedFields() : [];
                $public['row_fields'] = array_values(array_diff(BatchConversation::CORRECTABLE_FIELDS, ['RE.identity','LE.identity','customer_name']));
                $public['count'] = count($target['rows']);
                $public['focus'] = array_diff_key($target['focus'], ['id'=>true]);
                $public['focus']['affected_rows'] = array_slice($target['focus']['affected_rows'] ?? [], 0, 10);
                $public['rows'] = [];
                foreach ($target['rows'] as $n => $row) {
                    if (count($public['rows']) >= 20) break;
                    if (count($target['rows']) > 20 && !in_array($n, $public['focus']['affected_rows'], true)
                        && !preg_match('/(?:row\s*|#)'.$n.'\b/i', $text)
                        && ($row['name'] === '' || mb_stripos($message, $row['name']) === false)) continue;
                    $public['rows'][$n] = array_diff_key($row, ['key' => true, 'customer_id' => true]);
                }
                $targets[$alias]['visible'] = array_keys($public['rows']);
            }
            if (isset($target['action'])) {
                $public += $this->resolver->fields($target['action']);
                unset($public['readiness']['fields']);
            }
            $public['guidance'] = app(RequirementSkills::class)->forAction($target['action']
                ?? $target['focus']['action_key'] ?? ($target['kind'] === 'batches' ? BatchIntake::action($target) : 'workflow'))->instructions;
            $payload['targets'][$alias] = $public;
        }
        return $this->interpretTargets($actor, $thread, $message, $payload, $targets, $snapshot);
    }

    /** Scope Other to one authenticated register question, including a reopened answer. */
    public function questionPlan(AiPrincipal $actor, string $thread, string $message, array $question): array
    {
        abort_unless(BatchIntake::enabled($actor->companyId) && !app(AiFeatureGate::class)->isReadOnly($actor->companyId), 403);
        $focus = array_intersect_key($question, array_flip(['type', 'field', 'message', 'options', 'affected_rows']));
        $fields = match ($question['type']) {
            'customer_details' => app(CustomerMasterSkill::class)->allowedFields(),
            'shared', 'name', 'match' => ['name'],
            default => [],
        };
        $target = ['kind' => 'batches', 'focus' => $focus, 'fields' => $fields];
        $targets = ['batches1' => $target];
        $payload = compact('message', 'targets') + ['question_only' => true];
        $snapshot = ['tasks' => [], 'batches' => [$target], 'plans' => [], 'proposals' => []];
        return $this->interpretTargets($actor, $thread, $message, $payload, $targets, $snapshot);
    }

    private function interpretTargets(AiPrincipal $actor, string $thread, string $message, array $payload, array $targets, array $snapshot): array
    {
        $timeoutSeconds = max(10, (int) config('erp_ai.dialogue_timeout_seconds', 45));
        $budget = new AgentBudget(maxToolCalls: 32, maxProviderAttempts: 1, maxTokens: 8000, maxWallSeconds: $timeoutSeconds + 5);
        $prompt = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (strlen($prompt) > 22000) return ['reply' => 'Select one draft or specify the register rows to work on.'];
        try {
            $gateway = app(ApprovedModelGateway::class);
            $model = $gateway->resolveApprovedModel();
            $gateway->admitRequest($actor, now('UTC')->toDateString(), $thread);
            $result = (new WorkflowDialogueAgent($actor, $budget))->prompt($prompt,
                provider: $model['provider'], model: $model['model'], timeout: $timeoutSeconds)->toArray();
        } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
            throw $e;
        } catch (\Throwable $error) {
            logger()->warning('Guided dialogue unavailable', [
                'error_type' => $error::class,
                'cause' => $error->getPrevious() ? $error->getPrevious()::class : null,
                'http_status' => $error instanceof \Illuminate\Http\Client\RequestException ? $error->response->status() : null,
                'run' => $actor->requestId,
            ]);
            return ['reply' => 'The dialogue service is unavailable. Your draft is unchanged. '
                .'Try “rename customer Old Name to New Name” or answer the current question. '.$this->summary($snapshot)];
        }
        try {
            Validator::make($result, [
                'intent' => 'required|in:draft,read,clarify,status', 'target' => 'present|string',
                'language' => 'required|in:en,ta,tanglish', 'question' => 'present|string|max:320',
                'operations' => 'present|array|max:32', 'operations.*' => 'array:type,row,field,value',
                'operations.*.type' => 'required|in:'.implode(',', WorkflowDialogueAgent::TYPES),
                'operations.*.row' => 'required|integer|min:0', 'operations.*.field' => 'present|string|max:120',
                'operations.*.value' => 'present|string|max:500',
            ])->validate();
            if ($result['intent'] === 'read') return ['read' => true];
            if ($result['intent'] === 'status') return ['reply' => $this->summary($snapshot)];
            if ($result['intent'] === 'clarify' || !$result['operations']) {
                $question = trim($result['question']);
                return ['reply' => preg_match('/^[\pL\pM\s,\'’\-]+\?$/uD', $question) ? $question : $this->summary($snapshot)];
            }
            $target = $targets[$result['target']] ?? null;
            if (!$target || !empty($target['paused']) || $target['kind'] === 'plans') return ['reply' => $this->summary($snapshot)];
            foreach ($result['operations'] as $op) {
                if ($op['type'] === 'answer_question' && str_contains(mb_strtolower($op['value']), 'stage minimal drafts')) {
                    throw ValidationException::withMessages(['draft' => 'Minimal drafts require an explicit reply.']);
                }
                if ($op['type'] === 'stage_proposal' && !preg_match('/\b(?:prepare|preview|review|stage|proposal|draft)\b|தயார்|வரைவு/iu', $message)) {
                    throw ValidationException::withMessages(['draft' => 'Request review explicitly.']);
                }
                if (!$budget->canRunTool() || ($op['value'] !== '' && mb_stripos($message, $op['value']) === false)) {
                    throw ValidationException::withMessages(['draft' => 'Unverified value.']);
                }
                $budget->consumeTool();
            }
            return ['target' => $target, 'ops' => $result['operations'], 'language' => $result['language']];
        } catch (ValidationException) {
            return ['reply' => 'I could not verify those changes. No draft changed. '.$this->summary($snapshot)];
        }
    }

    private function namedRename(AiPrincipal $actor, array $snapshot, array $intent): ?array
    {
        $needle = mb_strtolower(trim($intent['target_name']));
        $matches = [];
        foreach ($snapshot['receipts'] as $receipt) {
            if ($receipt['type'] === 'customer' && mb_strtolower(trim($receipt['name'] ?? '')) === $needle) {
                $matches['customer:'.$receipt['id']] = ['customer_id' => (int) $receipt['id']];
            }
        }
        foreach ($snapshot['batches'] as $id => $batch) {
            foreach ($batch['rows'] as $number => $row) {
                if (mb_strtolower(trim($row['name'])) !== $needle) continue;
                if ($row['linked'] && $row['customer_id']) {
                    $matches['customer:'.$row['customer_id']] = ['customer_id' => (int) $row['customer_id']];
                } elseif (!$row['deferred']) {
                    $matches[$id.':'.$row['key']] = compact('number', 'id', 'row');
                }
            }
        }
        if (!$matches) return null;
        if (count($matches) !== 1) return ['reply' => 'Several customers match that name. Which register row do you mean?'];
        $match = reset($matches);
        $op = ['type' => 'update_draft_fields', 'row' => $match['number'] ?? 0,
            'field' => 'name', 'value' => $intent['changes']['name']];
        if (isset($match['customer_id'])) {
            if (!$this->resolver->allowed($actor, CustomerUpdateConversation::KEY)) {
                return ['reply' => 'Customer updates require edit access.'];
            }
            $target = ['kind' => 'recent', 'id' => $match['customer_id'], 'name' => $intent['target_name'],
                'action' => CustomerUpdateConversation::KEY];
            return ['target' => $target, 'ops' => [$op, ['type' => 'stage_proposal']]];
        }
        $batch = $snapshot['batches'][$match['id']];
        if ($batch['paused']) return ['reply' => 'This register is paused. Say “continue” to resume.'];
        if ($match['row']['shared'] && !$match['row']['confirmed']) return ['reply' => $this->summary($snapshot)];
        return ['target' => $batch + ['kind' => 'batches', 'id' => $match['id'], 'visible' => [$match['number']]],
            'ops' => [$op]];
    }

    private function summary(array $snapshot): string
    {
        $lines = [];
        foreach ($snapshot['tasks'] as $task) $lines[] = ($task['name'] ?: $task['action']).' — '.$task['readiness']['next_action'];
        foreach ($snapshot['batches'] as $batch) $lines[] = $batch['focus']['message'] ?? 'Review the register and its pending proposals.';
        foreach ($snapshot['plans'] as $plan) $lines[] = $plan['name'].' — '.implode(' ', $plan['steps']);
        if ($snapshot['proposals']) $lines[] = count($snapshot['proposals']).' proposals awaiting review or execution.';
        return implode("\n", $lines) ?: 'Which task should I check?';
    }

    private function guide(AiPrincipal $actor, string $thread, string $text): ?string
    {
        if (!preg_match('/^(?:requirements for|what (?:do i need|is required) (?:for|to)) (.+?)\??$/u', $text, $m)) return null;
        $report = match (trim($m[1])) {
            'receivables','receivables report' => 'receivables.outstanding.v1',
            'payables','payables report' => 'payables.summary.v1',
            'stock report' => 'inventory.stock_summary.v1',
            'sales report' => 'sales.summary.v1',
            'gst report' => 'tax.gst_summary.v1',
            default => null,
        };
        if ($report) {
            $descriptor = app(\App\Ai\Capabilities\CapabilityCatalog::class)->find($report, 'read');
            if (!$descriptor || !app(\App\Ai\Capabilities\CapabilityExposurePolicy::class)
                ->authorize($actor, $actor->turnScope?->channel ?: 'sdk', $descriptor)) {
                return 'This report is unavailable with your current access.';
            }
            $fields = $descriptor->draftInputSchema['required'] ?? [];
            return $fields ? 'Provide '.str_replace('_', ' ', implode(', ', $fields)).' for this report.'
                : 'No mandatory filters. Specify a period or party to narrow the report.';
        }
        $key = match (trim($m[1])) {
            'customers','customer','create a customer' => CustomerSetupConversation::KEY,
            'suppliers','supplier','create a supplier' => SupplierSetupConversation::KEY,
            'purchase order','buying' => 'purchase_order.create.v1',
            'sales order','selling' => 'sales_order.create.v1',
            'stock transfer' => 'stock_transfer.create.v1',
            'stock adjustment' => 'stock_adjustment.create.v1',
            'sales invoice','invoice' => 'sales_invoice.create.v1',
            'purchase bill' => 'purchase_bill.create.v1',
            'production order','manufacturing' => 'production_order.create.v1',
            'goods receipt','grn' => 'grn.create.v1',
            'product','inventory' => 'setup.product.create.v1',
            'warehouse' => 'setup.warehouse.create.v1',
            'job work','job work outward' => 'job_work.outward.v1',
            'job work inward' => 'job_work.inward.v1',
            'accounting','journal entry' => 'journal_entry.create.v1',
            'people','employee','add an employee' => 'people',
            'reports','report' => 'reports',
            default => null,
        };
        if (!$key) {
            // New providers inherit requirement queries without adding entity parsers.
            $subject = trim($m[1]);
            foreach (app(\App\Ai\Registries\ActionRequirementsRegistry::class)->all() as $candidate => $_) {
                $stem = preg_replace('/\.v\d+$/', '', $candidate);
                $label = str_replace(['.', '_'], ' ', preg_replace('/^setup\./', '', $stem));
                $noun = preg_replace('/ create$/', '', $label);
                if (in_array($subject, [$candidate, $label, $noun, 'create a '.$noun, 'create an '.$noun], true)) {
                    $key = $candidate;
                    break;
                }
            }
        }
        if (!$key) return null;
        $skill = app(RequirementSkills::class)->forAction($key);
        if (in_array($key, ['people','reports'], true)) return $skill->instructions;
        if (!$this->resolver->allowed($actor, $key)) return 'This action is unavailable with your current access. '.$skill->instructions;
        return app(ActionReadinessService::class)->inspect($actor, $key, [], $thread)['next_action'].' '.$skill->instructions;
    }
}
