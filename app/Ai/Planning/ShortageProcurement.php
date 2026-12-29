<?php

declare(strict_types=1);

namespace App\Ai\Planning;

use App\Ai\Adapters\PurchaseOrderPreviewAdapter;
use App\Ai\DTOs\AiPrincipal;
use App\Ai\Knowledge\BusinessWorkflowPlanner;
use App\Ai\Services\ActionProposalService;
use App\Ai\Services\ActionReadinessService;
use App\Ai\Services\ActionSecurity;
use App\Ai\Services\CanonicalActionPayload;
use App\Ai\Skills\RuntimeSkillRegistry;
use App\Ai\Skills\StockShortage;
use App\Models\AiMediaProcessingTask;
use App\Models\Supplier;
use Illuminate\Validation\ValidationException;

/** A conditional purchasing goal. Scheduling and all writes stay on the shared governed path. */
final class ShortageProcurement
{
    public const ACTION = 'purchase_order.create.v1';

    public function __construct(
        private readonly StockShortage $stock,
        private readonly RuntimeSkillRegistry $registry,
        private readonly ProcurementReceipt $receipts,
    ) {}

    /** The existing receipt verifier supports only this pair of governed operations. */
    public static function supports(array $steps): bool
    {
        return array_column($steps, 'action') === [self::ACTION, 'grn.create.v1'];
    }

    public function project(AiPrincipal $actor, array &$definition, array &$state, array &$checks, array $transactions): ?array
    {
        $draft = $state['procurement'] ?? [];
        $definition = $this->registry->bindRecovery($definition, 'verified_stock', self::ACTION, self::supports(...));
        $eligible = ($definition['alternatives']['verified_stock'] ?? null) === self::ACTION;
        if (isset($draft['link'])) {
            if (!$eligible) {
                $message = 'Purchase order access is unavailable. Review the existing request with an authorised user.';
                $this->hold($checks, $draft['snapshot'], $message);
                return ['status' => 'unavailable', 'message' => $message];
            }
            $link = $draft['link'];
            $proposal = app(ActionProposalService::class)->getOwned($actor, $link['id']);
            $status = $proposal['status'];
            if (in_array($status, ['rejected', 'expired', 'cancelled'], true)) {
                unset($state['procurement']);
                return $this->project($actor, $definition, $state, $checks, $transactions);
            }
            if ($status === 'completed') {
                $result = $this->receipts->verify($actor, $draft);
            } elseif (!in_array($status, ['pending', 'approved'], true)) {
                $result = ['status' => 'requires_reconciliation', 'message' => 'Check the existing purchase attempt before continuing.'];
            } elseif (($link['route_revision'] ?? null) !== $definition['route_revision']['verified_stock']
                || $link['hash'] !== $proposal['payload_hash'] || $link['version'] !== (int) $proposal['version']
                || now('UTC')->gte($proposal['expires_at']) || !$this->stock->current($actor, $state, $draft['snapshot'])) {
                $result = ['status' => 'stale', 'message' => 'Purchase review changed or expired. Reject the stale proposal and review demand again.'];
            } else {
                $result = ['status' => $status, 'message' => $status === 'pending'
                    ? 'Purchase order prepared for review. Approval will not receive stock.'
                    : 'Purchase order approved. Waiting for verified ERP execution.'];
            }
            if ($result['status'] !== 'received') {
                $this->hold($checks, $draft['snapshot'], $result['message']);
            } else {
                foreach ($checks as $check) {
                    if (isset($check['stock']) && !isset($check['check'])) {
                        $result['message'] = 'Receipt verified. Stock is still short. Review the remaining demand before another purchase.';
                        break;
                    }
                }
            }
            $state['procurement']['plan']['outcomes']['purchase'] = match ($result['status']) {
                'received', 'awaiting_receipt' => 'persisted', 'pending' => 'prepared', 'approved' => 'approved',
                default => 'requires_reconciliation',
            };
            $state['procurement']['plan']['steps']['purchase:draft']['status'] = $state['procurement']['plan']['outcomes']['purchase'];
            $preview = json_decode($proposal['preview_json'], true, flags: JSON_THROW_ON_ERROR);
            return $result + ['id' => $link['id'], 'version' => $link['version'], 'items' => $draft['snapshot']['lines'],
                'supplier' => $preview['supplier']['name'], 'warehouse' => $preview['warehouse']['name'],
                'date' => $preview['date'], 'total' => $preview['totals']['grand_total'], 'currency' => $preview['currency'],
                'costs' => $draft['costs'], 'terms' => $draft['terms']];
        }

        $snapshot = $this->stock->observe($actor, $state, $checks, $transactions);
        if (!$snapshot) {
            unset($state['procurement']);
            return null;
        }
        $this->hold($checks, $snapshot, 'Stock is short. Review procurement for the uncovered quantity.');
        if (!$eligible) return ['status' => 'unavailable', 'message' => 'Purchase order preparation is unavailable in this scope. Keep the affected sales rows open.'];
        if (($draft['snapshot'] ?? null) != $snapshot) {
            $state['procurement_revision'] = ($state['procurement_revision'] ?? 0) + 1;
            $state['procurement'] = $draft = ['snapshot' => $snapshot, 'revision' => $state['procurement_revision']];
        }
        $field = 'supplier';
        $message = 'Which active supplier should supply the shortage? Enter the exact supplier name or ID.';
        if (isset($draft['supplier_id'])) {
            $field = 'terms';
            $message = 'Which payment terms should I use for the purchase order draft? Enter cash or credit followed by days.';
            foreach ($snapshot['lines'] as $line) {
                if (!isset($draft['costs'][$line['product_id']])) {
                    $field = 'cost.'.$line['product_id'];
                    $message = "Short by {$line['qty']} base units of {$line['name']}. What is the agreed net purchase cost per base unit?";
                    break;
                }
            }
        }
        return ['status' => 'collecting', 'items' => $snapshot['lines'], 'message' => $message, 'field' => $field,
            'fingerprint' => CanonicalActionPayload::hash($draft), 'waiting' => $snapshot['waiting']];
    }

    private function hold(array &$checks, array $snapshot, string $message): void
    {
        foreach ($snapshot['waiting'] as $key) {
            if (!isset($checks[$key])) continue;
            unset($checks[$key]['check'], $checks[$key]['exception']);
            $checks[$key]['awaiting_receipt'] = true;
            $checks[$key]['issue'] = $message;
        }
    }

    public function answer(AiPrincipal $actor, AiMediaProcessingTask $task, array &$state, string $field, string $answer): void
    {
        $draft = &$state['procurement'];
        $answer = trim($answer);
        abort_unless($draft && !isset($draft['link']) && !empty($state['procure_shortage']), 409);
        if ($field === 'supplier') {
            $suppliers = Supplier::where('company_id', $actor->companyId)->where('is_active', true)
                ->where(ctype_digit($answer) ? 'id' : 'name', $answer)->limit(2)->pluck('id');
            if ($suppliers->count() !== 1) {
                throw ValidationException::withMessages(['supplier' => 'No unique active supplier matched. Supply an existing supplier ID.']);
            }
            $draft['supplier_id'] = (int) $suppliers->first();
            return;
        }
        if (str_starts_with($field, 'cost.')) {
            if (!preg_match('/^\d{1,9}(?:\.\d{1,4})?$/D', $answer)) {
                throw ValidationException::withMessages(['cost' => 'Enter the agreed net cost per base unit.']);
            }
            $draft['costs'][substr($field, 5)] = $answer;
            return;
        }
        if ($field !== 'terms' || !preg_match('/^(?:cash|credit (\d{1,4}))$/iD', $answer, $matches)) {
            throw ValidationException::withMessages(['terms' => 'Enter cash or credit followed by the number of days.']);
        }

        $parent = $this->registry->bindRecovery($this->registry->composition($actor, BatchIntake::ORDER), 'verified_stock', self::ACTION, self::supports(...));
        $snapshot = $draft['snapshot'];
        abort_unless(($parent['alternatives']['verified_stock'] ?? null) === self::ACTION
            && $this->stock->current($actor, $state, $snapshot), 409);
        $definition = $this->registry->composition($actor, self::ACTION);
        $draft['terms'] = strtolower($answer);
        $slots = ['supplier_id' => $draft['supplier_id'], 'warehouse_id' => $snapshot['warehouse'],
            'date' => $state['date'], 'payment_terms_type' => isset($matches[1]) ? 'credit' : 'cash'];
        if (isset($matches[1])) $slots['credit_days'] = (int) $matches[1];
        foreach ($snapshot['lines'] as $line) {
            unset($line['name']);
            $slots['items'][] = $line + ['net_unit_cost' => $draft['costs'][$line['product_id']]];
        }
        app(ActionReadinessService::class)->enforce($actor, self::ACTION, $slots, $task->thread_id);
        $security = app(ActionSecurity::class);
        $action = $security->definition(self::ACTION, $actor);
        $preview = app(PurchaseOrderPreviewAdapter::class)->preview($action,
            $security->validate($action, $slots), $security->context($actor));
        $facts = ['supplier_id' => $slots['supplier_id'], 'warehouse_id' => $slots['warehouse_id'], 'lines' => $slots['items'],
            'shortage' => $snapshot, 'validated_document' => $preview->sourceStateHash];
        $plan = app(BusinessWorkflowPlanner::class)->composeFallback($parent, $state['composition'], 'verified_stock',
            $snapshot['waiting'], $definition, 'purchase', ['revision' => $draft['revision'], 'facts' => $facts]);
        $proposal = app(DependencySchedule::class)->prepare($actor, $task->id, 'purchase', $plan, $slots, $task->thread_id, 'guided');
        abort_unless($proposal['source_state_hash'] === $preview->sourceStateHash, 409);
        $draft['link'] = ['id' => $proposal['id'], 'version' => (int) $proposal['version'],
            'hash' => $proposal['payload_hash'], 'parent' => $parent['hash'], 'route_revision' => $parent['route_revision']['verified_stock']];
        $plan['steps']['purchase:draft']['proposal'] = $proposal['id'];
        $plan['steps']['purchase:draft']['status'] = 'prepared';
        $draft['plan'] = $plan;
        $state['transactions'][] = $proposal['id'];
    }

    public function assertCurrent(AiPrincipal $actor, array $state, object $proposal, array $parent): void
    {
        $parent = $this->registry->bindRecovery($parent, 'verified_stock', self::ACTION, self::supports(...));
        $draft = $state['procurement'] ?? [];
        $link = $draft['link'] ?? [];
        $definition = $this->registry->composition($actor, self::ACTION);
        abort_unless(!empty($state['procure_shortage']) && ($parent['alternatives']['verified_stock'] ?? null) === self::ACTION
            && ($link['id'] ?? null) === $proposal->id && $link['version'] === (int) $proposal->version
            && ($link['route_revision'] ?? null) === $parent['route_revision']['verified_stock']
            && $link['hash'] === $proposal->payload_hash && $link['parent'] === $parent['hash']
            && $draft['plan']['definition_hash'] === $definition['hash']
            && $this->stock->current($actor, $state, $draft['snapshot']), 409, 'Review the current shortage before ordering.');
        foreach ($draft['snapshot']['waiting'] as $row) {
            abort_unless(($draft['plan']['resume_after_receipt'][$row.':verified_stock'] ?? null) === $state['rows'][$row]['revision'], 409);
        }
        app(DependencySchedule::class)->validate(array_values($draft['plan']['steps']), $definition['providers']);
    }

    public function assertDelivered(AiPrincipal $actor, array $state, string $key): void
    {
        $draft = $state['procurement'] ?? [];
        if (isset($draft['link']) && in_array($key, $draft['snapshot']['waiting'], true)) {
            abort_unless($this->receipts->verify($actor, $draft)['status'] === 'received', 409, 'Verify the linked receipt first.');
        }
    }
}
