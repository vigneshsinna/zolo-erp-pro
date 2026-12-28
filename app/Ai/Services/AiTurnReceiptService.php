<?php

declare(strict_types=1);

namespace App\Ai\Services;

use App\Ai\DTOs\AiPrincipal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Atomic, tenant-scoped turn admission and replay receipts keyed by
 * (actor, company, branch, financial_year, thread_namespace, client_turn_id).
 * Always commits before any external provider call.
 */
final class AiTurnReceiptService
{
    public const INITIAL_NAMESPACE = '__initial__';
    private const STALE_CLAIM_MINUTES = 5;

    /**
     * Build a stable SHA-256 digest of canonical client turn fields.
     *
     * @param array<string, mixed> $validated
     */
    public function canonicalHash(array $validated): string
    {
        $mediaIds = array_values(array_unique(array_map('strval', (array) ($validated['media_ids'] ?? []))));
        sort($mediaIds);

        $canonical = [
            'message' => (string) ($validated['message'] ?? ''),
            'thread_id' => isset($validated['thread_id']) ? (string) $validated['thread_id'] : null,
            'media_ids' => $mediaIds,
            'image' => isset($validated['image']) ? (string) $validated['image'] : null,
            'active_task_id' => isset($validated['active_task_id']) ? (string) $validated['active_task_id'] : null,
            'expected_task_revision' => isset($validated['expected_task_revision']) ? (int) $validated['expected_task_revision'] : null,
            'choice_set_id' => isset($validated['choice_set_id']) ? (string) $validated['choice_set_id'] : null,
            'choice_id' => isset($validated['choice_id']) ? (string) $validated['choice_id'] : null,
            'voice_extraction_revision' => isset($validated['voice_extraction_revision']) ? (int) $validated['voice_extraction_revision'] : null,
            'supplier_photo_revision' => isset($validated['supplier_photo_revision']) ? (int) $validated['supplier_photo_revision'] : null,
        ];

        return hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Atomically claim or resolve an existing turn receipt inside a short transaction.
     *
     * @return array{
     *   outcome: 'claimed'|'replay'|'in_progress'|'payload_mismatch'|'reconciliation_required',
     *   receipt_id?: string,
     *   thread_id?: string,
     *   http_status?: int,
     *   response?: array<string, mixed>
     * }
     */
    public function claim(
        AiPrincipal $principal,
        ?string $existingThreadId,
        string $clientTurnId,
        string $payloadHash,
        string $proposedThreadId,
    ): array {
        $namespace = $existingThreadId !== null && $existingThreadId !== ''
            ? $existingThreadId
            : self::INITIAL_NAMESPACE;
        $scope = [
            'actor_id' => $principal->actorId,
            'company_id' => $principal->companyId,
            'branch_id' => $principal->branchId,
            'financial_year_id' => $principal->financialYearId,
            'thread_namespace' => $namespace,
            'client_turn_id' => $clientTurnId,
        ];
        $newId = (string) Str::uuid();
        $now = now('UTC');

        try {
            DB::transaction(function () use ($scope, $newId, $payloadHash, $proposedThreadId, $principal, $now): void {
                DB::table('ai_turn_receipts')->insert([
                    'id' => $newId,
                    ...$scope,
                    'payload_hash' => $payloadHash,
                    'resolved_thread_id' => $proposedThreadId,
                    'run_id' => $principal->requestId !== '' ? $principal->requestId : null,
                    'status' => 'claimed',
                    'claimed_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            });

            return [
                'outcome' => 'claimed',
                'receipt_id' => $newId,
                'thread_id' => $proposedThreadId,
            ];
        } catch (QueryException $e) {
            if (!$this->isDuplicateKey($e)) {
                throw $e;
            }
        }

        return DB::transaction(function () use ($scope, $payloadHash, $principal, $now): array {
            $row = DB::table('ai_turn_receipts')
                ->where($scope)
                ->lockForUpdate()
                ->first();

            if (!$row) {
                return ['outcome' => 'in_progress'];
            }

            if (!hash_equals((string) $row->payload_hash, $payloadHash)) {
                return ['outcome' => 'payload_mismatch'];
            }

            if ($row->status === 'completed' && $row->response_json !== null) {
                $decoded = json_decode((string) $row->response_json, true);
                if (is_array($decoded)) {
                    return [
                        'outcome' => 'replay',
                        'receipt_id' => (string) $row->id,
                        'thread_id' => (string) $row->resolved_thread_id,
                        'http_status' => (int) ($row->http_status ?: 200),
                        'response' => $decoded,
                    ];
                }
            }

            $staleBefore = $now->copy()->subMinutes(self::STALE_CLAIM_MINUTES)->toDateTimeString();
            if ($row->status === 'claimed' && (string) $row->claimed_at > $staleBefore) {
                return [
                    'outcome' => 'in_progress',
                    'receipt_id' => (string) $row->id,
                    'thread_id' => (string) $row->resolved_thread_id,
                ];
            }

            // A crash can leave a durable run or a billable parser invocation without
            // a completed receipt. Never dispatch it again on a client reconnect.
            if ($row->run_id !== null && (
                DB::table('ai_runs')->where('company_id', $principal->companyId)->where('id', $row->run_id)->exists()
                || DB::table('ai_model_invocations')->where('company_id', $principal->companyId)->where('run_id', $row->run_id)->exists()
            )) {
                return ['outcome' => 'reconciliation_required'];
            }

            // Only reclaim claims with no recorded execution.
            DB::table('ai_turn_receipts')
                ->where('id', $row->id)
                ->update([
                    'run_id' => $principal->requestId !== '' ? $principal->requestId : null,
                    'status' => 'claimed',
                    'claimed_at' => $now,
                    'completed_at' => null,
                    'updated_at' => $now,
                ]);

            return [
                'outcome' => 'claimed',
                'receipt_id' => (string) $row->id,
                'thread_id' => (string) $row->resolved_thread_id,
            ];
        }, 3);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function complete(
        AiPrincipal $principal,
        string $receiptId,
        int $httpStatus,
        array $payload,
        ?string $runId = null,
    ): void {
        DB::table('ai_turn_receipts')
            ->where('id', $receiptId)
            ->where('status', 'claimed')
            ->where('run_id', $principal->requestId !== '' ? $principal->requestId : null)
            ->where('actor_id', $principal->actorId)
            ->where('company_id', $principal->companyId)
            ->where('branch_id', $principal->branchId)
            ->where('financial_year_id', $principal->financialYearId)
            ->update([
                'status' => 'completed',
                'http_status' => $httpStatus,
                'run_id' => $runId ?: ($principal->requestId !== '' ? $principal->requestId : null),
                'response_json' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'completed_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
    }

    public function fail(
        AiPrincipal $principal,
        string $receiptId,
        int $httpStatus,
        ?string $runId = null,
    ): void {
        DB::table('ai_turn_receipts')
            ->where('id', $receiptId)
            ->where('status', 'claimed')
            ->where('run_id', $principal->requestId !== '' ? $principal->requestId : null)
            ->where('actor_id', $principal->actorId)
            ->where('company_id', $principal->companyId)
            ->where('branch_id', $principal->branchId)
            ->where('financial_year_id', $principal->financialYearId)
            ->update([
                'status' => 'failed',
                'http_status' => $httpStatus,
                'run_id' => $runId ?: ($principal->requestId !== '' ? $principal->requestId : null),
                'completed_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
    }

    private function isDuplicateKey(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        return $sqlState === '23000' || $driverCode === 1062 || $driverCode === 19;
    }
}
