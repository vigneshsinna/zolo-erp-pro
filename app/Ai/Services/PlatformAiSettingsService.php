<?php

declare(strict_types=1);

namespace App\Ai\Services;

use App\Ai\Gateway\ApprovedModelGateway;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Throwable;

/**
 * Runtime platform-level AI provider/model overrides managed from the Developer Portal.
 * Falls back transparently to .env/config() whenever no override row is set.
 * API keys are NEVER stored in the database.
 */
class PlatformAiSettingsService
{
    public const CACHE_KEY = 'ai:platform_engine_settings:v1';
    public const ROW_ID = 1;

    /** @return array{reasoning_provider: ?string, reasoning_model: ?string, perception_provider: ?string, perception_model: ?string, perception_fallback_enabled: bool, updated_by: ?int, updated_at: ?string}|null */
    public function getOverrides(): ?array
    {
        try {
            if (! function_exists('app') || ! app()->bound('db') || ! Schema::hasTable('platform_ai_settings')) {
                return null;
            }

            $cached = Cache::remember(self::CACHE_KEY, now()->addSeconds(15), function (): array {
                $row = DB::table('platform_ai_settings')->where('id', self::ROW_ID)->first();
                if (! $row) {
                    return ['_empty' => true];
                }

                return [
                    'reasoning_provider' => $row->reasoning_provider ? (string) $row->reasoning_provider : null,
                    'reasoning_model' => $row->reasoning_model ? (string) $row->reasoning_model : null,
                    'perception_provider' => $row->perception_provider ? (string) $row->perception_provider : null,
                    'perception_model' => $row->perception_model ? (string) $row->perception_model : null,
                    'perception_fallback_enabled' => (bool) ($row->perception_fallback_enabled ?? true),
                    'updated_by' => $row->updated_by !== null ? (int) $row->updated_by : null,
                    'updated_at' => $row->updated_at ? (string) $row->updated_at : null,
                ];
            });

            if (! is_array($cached) || ($cached['_empty'] ?? false) === true) {
                return null;
            }

            return $cached;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array{provider: string, model: string}|null */
    public function reasoningOverride(): ?array
    {
        $row = $this->getOverrides();
        if (! $row || empty($row['reasoning_provider']) || empty($row['reasoning_model'])) {
            return null;
        }

        return [
            'provider' => $row['reasoning_provider'],
            'model' => $row['reasoning_model'],
        ];
    }

    /** @return array{provider: string, model: string}|null */
    public function perceptionOverride(): ?array
    {
        $row = $this->getOverrides();
        if (! $row || empty($row['perception_provider']) || empty($row['perception_model'])) {
            return null;
        }

        return [
            'provider' => $row['perception_provider'],
            'model' => $row['perception_model'],
        ];
    }

    /**
     * Save or partially clear platform AI overrides. Blank provider/model clears that override back to .env.
     *
     * @return array<string, mixed>
     */
    public function save(
        ?string $reasoningProvider,
        ?string $reasoningModel,
        ?string $perceptionProvider,
        ?string $perceptionModel,
        ?int $actorId = null,
    ): array {
        $gateway = app(ApprovedModelGateway::class);

        $rProv = $this->clean($reasoningProvider);
        $rMod = $this->clean($reasoningModel);
        if ($rProv !== null || $rMod !== null) {
            if ($rProv === null || $rMod === null || ! $gateway->isApproved($rProv, $rMod)) {
                throw new InvalidArgumentException('Selected reasoning provider/model pair is outside the approved allowlist.');
            }
        }

        $pProv = $this->clean($perceptionProvider);
        $pMod = $this->clean($perceptionModel);
        if ($pProv !== null || $pMod !== null) {
            if ($pProv === null || $pMod === null || ! $gateway->isApprovedPerceptionModel($pProv, $pMod)) {
                throw new InvalidArgumentException('Selected perception provider/model pair is outside the approved allowlist.');
            }
        }

        $now = now('UTC');
        DB::table('platform_ai_settings')->updateOrInsert(
            ['id' => self::ROW_ID],
            [
                'reasoning_provider' => $rProv,
                'reasoning_model' => $rMod,
                'perception_provider' => $pProv,
                'perception_model' => $pMod,
                'updated_by' => $actorId,
                'updated_at' => $now,
                'created_at' => $now,
            ]
        );

        $this->forgetCache();

        return $this->snapshot();
    }

    public function reset(?int $actorId = null): void
    {
        if (Schema::hasTable('platform_ai_settings')) {
            DB::table('platform_ai_settings')->where('id', self::ROW_ID)->delete();
        }
        $this->forgetCache();
    }

    public function forgetCache(): void
    {
        try {
            Cache::forget(self::CACHE_KEY);
        } catch (Throwable) {
            // Best-effort cache invalidation.
        }
    }

    /** @return array<string, mixed> */
    public function snapshot(): array
    {
        $gateway = app(ApprovedModelGateway::class);
        $overrides = $this->getOverrides();

        $envReasoning = [
            'provider' => (string) config('erp_ai.provider', 'openai'),
            'model' => (string) config('erp_ai.model', ''),
        ];
        $envPerception = [
            'provider' => (string) config('ai_multimodal.provider', 'nvidia'),
            'model' => (string) config('ai_multimodal.model', ''),
        ];

        $effectiveReasoning = $gateway->resolveApprovedModel();
        try {
            $effectivePerception = $gateway->resolveApprovedPerceptionModel();
        } catch (Throwable) {
            $effectivePerception = $envPerception;
        }

        return [
            'overrides' => $overrides,
            'env_reasoning' => $envReasoning,
            'env_perception' => $envPerception,
            'effective_reasoning' => $effectiveReasoning,
            'effective_perception' => $effectivePerception,
            'reasoning_source' => $this->reasoningOverride() !== null ? 'portal' : 'env',
            'perception_source' => $this->perceptionOverride() !== null ? 'portal' : 'env',
            'allowed_reasoning' => $gateway->allowedModels(),
            'allowed_perception' => $gateway->allowedPerceptionModels(),
            'keys_configured' => [
                'gemini' => trim((string) config('ai.providers.gemini.key', '')) !== '',
                'nvidia' => trim((string) config('ai.providers.nvidia.key', '')) !== '',
                'openai' => trim((string) config('ai.providers.openai.key', '')) !== '',
                'anthropic' => trim((string) config('ai.providers.anthropic.key', '')) !== '',
            ],
        ];
    }

    private function clean(?string $value): ?string
    {
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
