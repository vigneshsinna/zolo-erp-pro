<?php

declare(strict_types=1);

namespace App\Ai\Services;

use App\Ai\Capabilities\CapabilityCatalog;
use App\Ai\Contracts\AiPrincipalAuthorizerInterface;
use App\Ai\DTOs\AiPrincipal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Shared invocation guard for every prepare/import entry point.
 * Enforces server-owned turn operation scope, channel match, live principal
 * refresh, permission revocation checks, and redacted denial audit logging.
 */
final class PrepareOperationGuard
{
    public function __construct(
        private readonly AiPrincipalAuthorizerInterface $authorizer,
        private readonly ActionSecurity $actionSecurity,
        private readonly AiAuditRecorder $auditRecorder,
        private readonly ?CapabilityCatalog $catalog = null,
    ) {}

    public function assertAllowed(
        AiPrincipal $principal,
        string $capabilityKey,
        string $channel = 'sdk',
        ?string $runId = null,
        bool $requireTurnScope = false,
        bool $requireToolAllowlist = true,
    ): AiPrincipal {
        $start = hrtime(true);
        $effectiveRunId = $runId ?: ($principal->requestId !== '' ? $principal->requestId : (string) Str::uuid());

        if ($requireTurnScope && $principal->turnScope === null) {
            $this->recordDenial($effectiveRunId, $principal, $capabilityKey, $channel, 'AI_TURN_SCOPE_REQUIRED', $start);
            throw new AuthorizationException('A trusted turn operation scope is required.');
        }

        if (!$principal->allowsOperation('prepare')) {
            $this->recordDenial($effectiveRunId, $principal, $capabilityKey, $channel, 'AI_READ_ONLY_TURN_FORBIDDEN', $start);
            throw new AuthorizationException('Action preparation is not permitted during a read-only turn.');
        }

        if ($principal->turnScope !== null && $principal->turnScope->channel !== '' && $principal->turnScope->channel !== $channel) {
            $this->recordDenial($effectiveRunId, $principal, $capabilityKey, $channel, 'AI_CHANNEL_SCOPE_MISMATCH', $start);
            throw new AuthorizationException('Turn operation scope does not match the requested channel.');
        }

        $refreshed = $this->authorizer->refresh($principal);
        if (!$refreshed->isActive) {
            $this->recordDenial($effectiveRunId, $refreshed, $capabilityKey, $channel, 'AI_PRINCIPAL_INACTIVE', $start);
            throw new AuthorizationException('Principal is inactive or membership was revoked.');
        }

        if ($requireToolAllowlist && !$refreshed->hasTool($capabilityKey)) {
            $this->recordDenial($effectiveRunId, $refreshed, $capabilityKey, $channel, 'AI_TOOL_FORBIDDEN', $start);
            throw new AuthorizationException('Requested preparation capability is not permitted.');
        }

        try {
            $this->actionSecurity->definition($capabilityKey, $refreshed);
        } catch (AuthorizationException|InvalidArgumentException $error) {
            $this->recordDenial($effectiveRunId, $refreshed, $capabilityKey, $channel, 'AI_CAPABILITY_UNAUTHORIZED', $start);
            throw new AuthorizationException('Requested preparation capability is unavailable or unauthorized.', previous: $error);
        }

        return $refreshed;
    }

    /**
     * Format a safe, non-leaking denial response payload for SDK tools.
     *
     * @return array{status: string, error_code: string, message: string}
     */
    public static function deniedToolResponse(string $errorCode = 'AI_READ_ONLY_TURN_FORBIDDEN'): array
    {
        return [
            'status' => 'denied',
            'error_code' => $errorCode,
            'message' => 'This action is unavailable in the current turn or under your current permissions.',
        ];
    }

    private function recordDenial(
        string $runId,
        AiPrincipal $principal,
        string $capabilityKey,
        string $channel,
        string $reasonCode,
        int|float $start,
    ): void {
        try {
            if (!function_exists('app') || !app()->bound('db') || !Schema::hasTable('ai_tool_invocations')) {
                return;
            }

            $meta = $this->auditRecorder->redact([
                'channel' => $channel,
                'operation' => 'prepare',
                'reason_code' => $reasonCode,
                'task_state' => $principal->turnScope?->taskState,
                'skill_id' => $principal->turnScope?->skillId,
                'catalog_version' => $this->catalog?->versionHash(),
            ]);

            DB::table('ai_tool_invocations')->insert([
                'id' => (string) Str::uuid(),
                'run_id' => $runId,
                'tool_key' => $capabilityKey,
                'schema_version' => 'v1',
                'scope_hash' => hash('sha256', json_encode($meta, JSON_THROW_ON_ERROR)),
                'input_redacted' => json_encode($meta, JSON_THROW_ON_ERROR),
                'output_ref' => null,
                'authorization_decision' => 'denied',
                'status' => 'denied',
                'duration_ms' => max(0, (int) round((hrtime(true) - $start) / 1e6)),
                'error_code' => Str::limit($reasonCode, 80, ''),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (Throwable $e) {
            if (function_exists('app') && app()->bound('log')) {
                Log::warning('Failed to persist redacted prepare denial audit log.', [
                    'run_id' => $runId,
                    'tool_key' => $capabilityKey,
                    'reason_code' => $reasonCode,
                    'exception_type' => $e::class,
                ]);
            }
        }
    }
}
