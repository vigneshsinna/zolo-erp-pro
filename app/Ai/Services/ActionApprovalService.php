<?php

declare(strict_types=1);

namespace App\Ai\Services;

use App\Ai\DTOs\AiPrincipal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Creates immutable approval audit for an exact proposal VERSION. Approval
 * alone never executes an ERP operation.
 */
final class ActionApprovalService
{
    public function __construct(
        private readonly ActionSecurity $security,
        private readonly ActionApprovalSignature $signatures,
    ) {}

    public function approve(
        AiPrincipal $approver,
        string $proposalId,
        int $expectedVersion,
        bool $verifyFreshSourceState = false,
    ): array {
        $this->security->assertEnabled($approver);
        $this->security->context($approver);
        app(\App\Services\Commercial\CommercialPermission::class)->assert('ai.action.approve', $this->security->context($approver), $approver->actorId);
        return DB::transaction(function () use ($approver, $proposalId, $expectedVersion, $verifyFreshSourceState): array {
            $proposal = DB::table('ai_action_proposals')
                ->where('id', $proposalId)
                ->where('company_id', $approver->companyId)
                ->where('branch_id', $approver->branchId)
                ->where('financial_year_id', $approver->financialYearId)
                ->whereNotNull('payload_hash')
                ->lockForUpdate()->first();

            if (!$proposal) {
                throw new AuthorizationException('Action proposal not accessible.');
            }
            $definition = $this->security->definition($proposal->action_key, $approver);
            $isExpired = !$proposal->expires_at || \Illuminate\Support\Carbon::parse($proposal->expires_at, 'UTC')->isPast();
            if ($proposal->status !== 'pending' || (int) $proposal->version !== $expectedVersion || $isExpired) {
                throw ValidationException::withMessages(['proposal' => 'The proposal is stale or already decided.']);
            }

            if ($proposal->action_key === \App\Ai\Planning\PurchaseBillIntake::ACTION) {
                app(\App\Ai\Planning\PurchaseBillIntake::class)->assertCurrent($approver, $proposal);
                $verifyFreshSourceState = $verifyFreshSourceState
                    || \App\Ai\Planning\PurchaseBillIntake::enabled($approver->companyId, $proposal->action_key);
            }
            if (($proposal->source_channel ?? null) === 'guided') {
                app(\App\Ai\Planning\BatchDependencies::class)->assertCurrent($approver, $proposal);
                $verifyFreshSourceState = true;
            }
            $payload = json_decode($proposal->payload_json, true, flags: JSON_THROW_ON_ERROR);
            if (!hash_equals($proposal->payload_hash, CanonicalActionPayload::hash($payload))) {
                throw ValidationException::withMessages(['proposal' => 'Proposal contents do not match the sealed version.']);
            }

            $opticalInvoice = $proposal->action_key === 'sales_invoice.create.v1'
                && array_filter(array_column($payload['items'] ?? [], 'optical_spec'));
            if ($verifyFreshSourceState || $opticalInvoice || $proposal->action_key === \App\Ai\Adapters\OpticalLabAdapter::KEY || ($proposal->source_channel ?? null) === 'handoff') {
                $freshPreview = app($definition->previewAdapterClass)->preview($definition, $payload, $this->security->context($approver));
                if (!hash_equals((string) $proposal->source_state_hash, $freshPreview->sourceStateHash)) {
                    throw ValidationException::withMessages([
                        'proposal' => 'Source prices or master records changed since preview; regenerate the proposal before approving.',
                    ]);
                }
            }

            $timestamp = now('UTC')->format('Y-m-d H:i:s');
            $envelope = self::envelope($proposal, $approver->actorId, $timestamp);
            $signature = $this->signatures->sign($envelope);
            DB::table('ai_action_approvals')->insert([
                'id' => (string) Str::uuid(),
                'proposal_id' => $proposalId,
                'approver_id' => $approver->actorId,
                'decision' => 'approved',
                'version' => $expectedVersion,
                'approval_signature' => $signature,
                'notes' => null,
                'created_at' => $timestamp,
            ]);

            DB::table('ai_action_proposals')->where('id', $proposalId)->update([
                'status' => 'approved',
                'updated_at' => now(),
            ]);

            if ((int) $proposal->version === 1 && \Illuminate\Support\Facades\Schema::hasTable('optical_register_matches')
                && \Illuminate\Support\Facades\Schema::hasColumn('optical_register_matches', 'approved_by')) {
                DB::table('optical_register_matches')
                    ->where('proposal_id', $proposalId)
                    ->where('company_id', $approver->companyId)->where('branch_id', $approver->branchId)
                    ->whereNull('revoked_at')->whereNull('approved_at')
                    ->update([
                        'approved_by' => $approver->actorId,
                        'approved_at' => $timestamp,
                    ]);
            }

            if (function_exists('app') && app()->bound(\App\Ai\Telemetry\TelemetryDispatcher::class)) {
                app(\App\Ai\Telemetry\TelemetryDispatcher::class)->recordApprovalDecision(
                    (string) $proposal->action_key,
                    $proposalId,
                    'approved',
                    $approver,
                );
            }
            if (function_exists('app') && app()->bound(\App\Ai\Observability\AiTraceRecorder::class)) {
                app(\App\Ai\Observability\AiTraceRecorder::class)->recordSpan(
                    principal: $approver,
                    spanKind: 'approval',
                    name: (string) $proposal->action_key,
                    durationMs: 0,
                    status: 'approved',
                    attributes: [
                        'proposal_id' => $proposalId,
                        'proposal_version' => $expectedVersion,
                        'action_key' => (string) $proposal->action_key,
                    ],
                );
            }

            return ['proposal_id' => $proposalId, 'version' => $expectedVersion, 'status' => 'approved'];
        });
    }

    public function assertApproved(object $proposal): object
    {
        $approval = DB::table('ai_action_approvals')
            ->where('proposal_id', $proposal->id)
            ->where('version', $proposal->version)
            ->where('decision', 'approved')
            ->whereNotNull('approval_signature')
            ->orderByDesc('created_at')
            ->first();
        if (!$approval) {
            throw new AuthorizationException('Valid human approval is required.');
        }

        $timestamp = \Carbon\Carbon::parse($approval->created_at, 'UTC')->format('Y-m-d H:i:s');
        if (!$this->signatures->matches(self::envelope($proposal, (int) $approval->approver_id, $timestamp), $approval->approval_signature)) {
            throw new AuthorizationException('Human approval signature does not match proposal.');
        }

        return $approval;
    }

    public static function envelope(object $proposal, int $approverId, string $timestamp): array
    {
        return [
            'type' => 'zoloerp.action-approval.v1',
            'proposal_id' => (string) $proposal->id,
            'action_key' => (string) $proposal->action_key,
            'version' => (int) $proposal->version,
            'payload_hash' => (string) $proposal->payload_hash,
            'source_state_hash' => (string) $proposal->source_state_hash,
            'approver_id' => $approverId,
            'actor_id' => (int) $proposal->actor_id,
            'company_id' => $proposal->company_id === null ? null : (int) $proposal->company_id,
            'branch_id' => $proposal->branch_id === null ? null : (int) $proposal->branch_id,
            'financial_year_id' => $proposal->financial_year_id === null ? null : (int) $proposal->financial_year_id,
            'created_at_utc' => $timestamp,
        ];
    }
}
