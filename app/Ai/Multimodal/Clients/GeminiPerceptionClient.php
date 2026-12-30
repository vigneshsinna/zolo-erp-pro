<?php

declare(strict_types=1);

namespace App\Ai\Multimodal\Clients;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Gateway\ApprovedModelGateway;
use App\Ai\Multimodal\Contracts\PerceptionClientInterface;
use App\Ai\Multimodal\DTOs\PerceptionResult;
use App\Ai\Multimodal\Enums\ModelPurpose;
use App\Ai\Multimodal\Exceptions\MultimodalException;
use App\Ai\Services\AiFeatureGate;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Purpose-scoped client for Google AI Studio Gemini Interactions API (v1/interactions).
 * Strictly tool-free, Gateway-budgeted, and meters thought tokens with output tokens.
 */
final class GeminiPerceptionClient implements PerceptionClientInterface
{
    use ExtractsOrderText;

    public function __construct(
        protected ApprovedModelGateway $gateway,
        protected AiFeatureGate $featureGate,
    ) {
    }

    public function extractStructuredFromImages(
        AiPrincipal $principal,
        string $mediaId,
        array $images,
        string $systemPrompt,
        string $userPrompt,
        array $options = [],
    ): PerceptionResult {
        if ($images === []) {
            throw MultimodalException::corruptedMedia('No rendered pages or image frames were supplied for extraction.');
        }

        $input = [['type' => 'text', 'text' => $userPrompt]];
        $estimatedBytes = strlen($systemPrompt) + strlen($userPrompt);
        $validFrames = 0;

        foreach ($images as $image) {
            $mime = (string) ($image['mime'] ?? 'image/jpeg');
            $base64 = (string) ($image['base64'] ?? '');
            if ($base64 === '') {
                continue;
            }
            $validFrames++;
            $input[] = [
                'type' => 'image',
                'mime_type' => $mime,
                'data' => $base64,
            ];
        }
        $estimatedBytes += ($validFrames * 8192);

        return $this->dispatchPerception(
            principal: $principal,
            mediaId: $mediaId,
            purpose: ModelPurpose::PerceptionVision,
            systemPrompt: $systemPrompt,
            input: $input,
            estimatedInputBytes: $estimatedBytes,
            options: $options,
        );
    }

    public function transcribeWavAudio(
        AiPrincipal $principal,
        string $mediaId,
        string $wavBinary,
        string $systemPrompt,
        string $userPrompt,
        array $options = [],
    ): PerceptionResult {
        if ($wavBinary === '') {
            throw MultimodalException::silentAudio();
        }

        $input = [
            ['type' => 'text', 'text' => $userPrompt],
            [
                'type' => 'audio',
                'mime_type' => 'audio/wav',
                'data' => base64_encode($wavBinary),
            ],
        ];

        $estimatedAudioBytes = min(32768, max(2048, (int) ceil(strlen($wavBinary) / 32)));

        return $this->dispatchPerception(
            principal: $principal,
            mediaId: $mediaId,
            purpose: ModelPurpose::PerceptionAudio,
            systemPrompt: $systemPrompt,
            input: $input,
            estimatedInputBytes: strlen($systemPrompt) + strlen($userPrompt) + $estimatedAudioBytes,
            options: $options,
        );
    }

    /**
     * Build a strictly tool-free Google AI Studio Interactions API payload.
     *
     * @param array<int, array<string, mixed>> $input
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function buildPayload(
        string $model,
        string $systemPrompt,
        array $input,
        array $options = [],
    ): array {
        $thinkingLevel = (string) ($options['thinking_level'] ?? config('ai_multimodal.gemini.thinking_level', ''));
        if ($thinkingLevel === '') {
            $thinkingLevel = (str_contains($model, 'neon') || str_contains($model, 'carbon')) ? 'high' : 'low';
        }

        $payload = [
            'model' => $model,
            'system_instruction' => $systemPrompt,
            'input' => $input,
            'generation_config' => [
                'thinking_level' => $thinkingLevel,
                'max_output_tokens' => max(256, (int) ($options['max_tokens'] ?? config('ai_multimodal.max_extraction_tokens', 4096))),
                'temperature' => (float) ($options['temperature'] ?? 0.0),
            ],
        ];

        if (isset($options['response_format']) && is_array($options['response_format']) && $options['response_format'] !== []) {
            $payload['response_format'] = $options['response_format'];
        }

        // Non-negotiable invariant: perception calls never declare ERP write tools.
        unset($payload['tools'], $payload['tool_choice'], $payload['functions']);

        return $payload;
    }

    /**
     * @param array<int, array<string, mixed>> $input
     * @param array<string, mixed> $options
     */
    protected function dispatchPerception(
        AiPrincipal $principal,
        string $mediaId,
        ModelPurpose $purpose,
        string $systemPrompt,
        array $input,
        int $estimatedInputBytes,
        array $options,
    ): PerceptionResult {
        if (! $this->featureGate->isMultimodalEnabledForCompany($principal->companyId)) {
            throw MultimodalException::featureDisabled();
        }

        $date = now('UTC')->toDateString();

        return $this->gateway->admitPerceptionDispatch(
            principal: $principal,
            date: $date,
            purpose: $purpose,
            estimatedInputBytes: $estimatedInputBytes,
            callback: function (string $provider, string $model, ?string $attemptId = null) use ($systemPrompt, $input, $options, $purpose): PerceptionResult {
                $apiKey = trim((string) config('ai.providers.gemini.key', ''));
                if ($apiKey === '') {
                    throw MultimodalException::providerUnavailable(
                        'Gemini perception credentials are not configured. Set GEMINI_API_KEY in .env.',
                        ['request_sent' => false],
                    );
                }

                $baseUrl = rtrim((string) config('ai_multimodal.gemini.base_url', 'https://generativelanguage.googleapis.com'), '/');
                $revision = (string) config('ai_multimodal.gemini.api_revision', '2026-05-20');
                $endpoint = $baseUrl . '/v1/interactions';

                $payload = $this->buildPayload($model, $systemPrompt, $input, $options);
                $configuredTimeout = max(5, (int) ($options['timeout'] ?? config('ai_multimodal.timeout_seconds', 75)));
                $connectTimeout = max(3, (int) ($options['connect_timeout'] ?? config('ai_multimodal.connect_timeout_seconds', 10)));
                $maxRetries = array_key_exists('max_retries', $options)
                    ? max(0, (int) $options['max_retries'])
                    : max(0, (int) config('ai_multimodal.max_retry_attempts', 2));

                $deadline = null;
                if (! empty($options['deadline_utc'])) {
                    try {
                        $deadline = CarbonImmutable::parse((string) $options['deadline_utc'], 'UTC');
                    } catch (Throwable) {
                        $deadline = null;
                    }
                }

                $start = microtime(true);
                $attempts = 0;
                $response = null;

                while (true) {
                    $timeout = $configuredTimeout;
                    if ($deadline !== null) {
                        $remaining = (int) floor(now('UTC')->diffInSeconds($deadline, false));
                        if ($remaining <= 2) {
                            throw MultimodalException::extractionFailed(
                                'PROVIDER_TIMEOUT',
                                'Task deadline exceeded before dispatching perception request.',
                                504,
                                ['http_attempts' => $attempts, 'request_sent' => false, 'deadline_exceeded' => true],
                            );
                        }
                        $timeout = max(3, min($configuredTimeout, $remaining));
                    }

                    if ($attempts > 0) {
                        $this->gateway->enforceProviderRateLimit($provider);
                    }
                    $attempts++;

                    if ($attemptId !== null) {
                        try {
                            DB::table('ai_media_provider_attempts')
                                ->where('provider_attempt_id', $attemptId)
                                ->update(['status' => 'sent', 'sent_at' => now('UTC'), 'updated_at' => now('UTC')]);
                        } catch (Throwable) {
                            // Ignore in isolated unit tests without DB.
                        }
                    }

                    try {
                        $response = Http::connectTimeout(min($connectTimeout, $timeout))
                            ->timeout($timeout)
                            ->withOptions(PerceptionUpload::transportOptions())
                            ->withHeaders([
                                'x-goog-api-key' => $apiKey,
                                'Api-Revision' => $revision,
                                'Expect' => '',
                            ])
                            ->acceptJson()
                            ->post($endpoint, $payload);

                        if ($response->successful()) {
                            break;
                        }

                        $status = $response->status();
                        if ($status === 429) {
                            $retryAfter = $this->parseRetryAfterSeconds($response->header('Retry-After'));
                            throw MultimodalException::extractionFailed(
                                'RATE_LIMITED',
                                'AI provider rate limit reached. Please retry shortly.',
                                429,
                                ['retry_after' => $retryAfter, 'http_attempts' => $attempts, 'request_sent' => false],
                            );
                        }

                        if ($status === 400 || $status === 422) {
                            throw MultimodalException::extractionFailed(
                                'PROVIDER_HTTP_400',
                                "Perception provider rejected request (HTTP {$status}).",
                                422,
                                ['http_attempts' => $attempts, 'request_sent' => false],
                            );
                        }

                        if ($status === 401 || $status === 403) {
                            throw MultimodalException::extractionFailed(
                                'PROVIDER_AUTH_FAILED',
                                'Perception provider authentication or permission failed.',
                                503,
                                ['http_attempts' => $attempts, 'request_sent' => false],
                            );
                        }

                        if ($status === 408 || $status === 504) {
                            if ($attempts > $maxRetries) {
                                throw MultimodalException::extractionFailed(
                                    'PROVIDER_TIMEOUT',
                                    'Perception provider timed out.',
                                    504,
                                    ['http_attempts' => $attempts, 'request_sent' => true],
                                );
                            }
                        } elseif (! in_array($status, [500, 502, 503], true) || $attempts > $maxRetries) {
                            throw MultimodalException::providerUnavailable(
                                "Perception provider returned HTTP {$status}.",
                                ['http_attempts' => $attempts, 'request_sent' => in_array($status, [500, 502, 503], true)],
                            );
                        }
                    } catch (ConnectionException $e) {
                        PerceptionUpload::checkIncomplete($e, $attempts);
                        $classified = $this->classifyConnectionException($e);
                        if (! $classified['retryable'] || $attempts > $maxRetries) {
                            throw MultimodalException::extractionFailed(
                                $classified['code'],
                                $classified['message'],
                                $classified['status'],
                                ['http_attempts' => $attempts, 'request_sent' => $classified['request_sent']],
                            );
                        }
                    }
                }

                /** @var Response $response */
                $durationMs = (int) round((microtime(true) - $start) * 1000);
                $providerRequestId = $response->header('x-request-id') ?: ($response->json('id') ?: null);
                $body = $response->json();
                if (! is_array($body)) {
                    throw MultimodalException::extractionFailed('INVALID_PERCEPTION_RESPONSE', 'Perception provider returned a non-JSON payload.');
                }

                $finishReason = isset($body['status']) ? (string) $body['status'] : null;
                $stopReason = isset($body['stop_reason']) && is_string($body['stop_reason']) ? $body['stop_reason'] : null;
                $usage = is_array($body['usage'] ?? null) ? $body['usage'] : [];
                $inputTokens = (int) ($usage['total_input_tokens'] ?? $usage['input_tokens'] ?? 0);
                $rawOutputTokens = (int) ($usage['total_output_tokens'] ?? $usage['output_tokens'] ?? 0);
                $thoughtTokens = (int) ($usage['total_thought_tokens'] ?? 0);
                $outputTokens = $rawOutputTokens + $thoughtTokens;
                $safeProviderRequestId = is_string($providerRequestId) && $providerRequestId !== '' ? substr($providerRequestId, 0, 120) : null;
                $maxOutputTokens = (int) ($payload['generation_config']['max_output_tokens'] ?? 0);
                $rawText = $this->extractInteractionText($body);

                $isTruncated = $finishReason === 'incomplete'
                    || $finishReason === 'max_tokens'
                    || $stopReason === 'max_tokens';

                if ($isTruncated) {
                    $diag = [
                        'finish_reason' => $finishReason,
                        'stop_reason' => $stopReason,
                        'input_tokens' => $inputTokens,
                        'output_tokens' => $outputTokens,
                        'thought_tokens' => $thoughtTokens,
                        'max_output_tokens' => $maxOutputTokens,
                        'provider_request_id' => $safeProviderRequestId,
                        'http_attempts' => $attempts,
                        'request_sent' => true,
                    ];

                    Log::warning('ai.perception.truncated', array_merge($diag, [
                        'provider' => $provider,
                        'model' => $model,
                        'raw_output_tokens' => $rawOutputTokens,
                        'duration_ms' => $durationMs,
                        'has_text' => $rawText !== '',
                    ]));

                    throw MultimodalException::extractionFailed(
                        'TRUNCATED_PERCEPTION_RESPONSE',
                        'Perception model response exceeded maximum token limit and was truncated.',
                        422,
                        $diag,
                    );
                }

                if ($rawText === '') {
                    throw MultimodalException::extractionFailed(
                        'EMPTY_PERCEPTION_RESPONSE',
                        'Perception provider returned an empty response.',
                        422,
                        [
                            'finish_reason' => $finishReason,
                            'stop_reason' => $stopReason,
                            'input_tokens' => $inputTokens,
                            'output_tokens' => $outputTokens,
                            'thought_tokens' => $thoughtTokens,
                            'max_output_tokens' => $maxOutputTokens,
                            'provider_request_id' => $safeProviderRequestId,
                            'http_attempts' => $attempts,
                            'request_sent' => true,
                        ],
                    );
                }

                $parsed = $this->parseStrictJson($rawText);

                return new PerceptionResult(
                    rawText: $rawText,
                    parsedJson: $parsed,
                    provider: $provider,
                    model: $model,
                    purpose: $purpose,
                    inputTokens: $inputTokens,
                    outputTokens: $outputTokens,
                    durationMs: $durationMs,
                    finishReason: $finishReason,
                    warnings: [],
                    httpAttempts: $attempts,
                    providerRequestId: $safeProviderRequestId,
                );
            },
            mediaId: $mediaId,
            options: $options,
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    private function extractInteractionText(array $body): string
    {
        if (! empty($body['output_text']) && is_string($body['output_text'])) {
            return trim($body['output_text']);
        }

        if (! empty($body['steps']) && is_array($body['steps'])) {
            foreach (array_reverse($body['steps']) as $step) {
                if (($step['type'] ?? '') === 'model_output' && ! empty($step['content']) && is_array($step['content'])) {
                    $parts = [];
                    foreach ($step['content'] as $block) {
                        if (is_array($block) && ($block['type'] ?? '') === 'text' && isset($block['text']) && is_string($block['text'])) {
                            $parts[] = $block['text'];
                        }
                    }
                    if ($parts !== []) {
                        return trim(implode('', $parts));
                    }
                }
            }
        }

        return '';
    }

    /**
     * @return array<string, mixed>
     */
    private function parseStrictJson(string $rawText): array
    {
        $cleaned = preg_replace('/<think>.*?<\/think>/is', '', $rawText) ?? $rawText;
        $cleaned = trim($cleaned);

        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/is', $cleaned, $matches)) {
            $cleaned = trim($matches[1]);
        }

        $decoded = json_decode($cleaned, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        $firstBrace = strpos($cleaned, '{');
        $lastBrace = strrpos($cleaned, '}');
        if ($firstBrace !== false && $lastBrace !== false && $lastBrace > $firstBrace) {
            $slice = substr($cleaned, $firstBrace, $lastBrace - $firstBrace + 1);
            $decodedSlice = json_decode($slice, true);
            if (is_array($decodedSlice)) {
                return $decodedSlice;
            }
        }

        throw MultimodalException::extractionFailed('INVALID_PERCEPTION_JSON', 'Perception model output did not contain valid JSON.');
    }

    /**
     * @return array{code: string, message: string, status: int, retryable: bool, request_sent: bool}
     */
    private function classifyConnectionException(ConnectionException $e): array
    {
        $raw = $e->getMessage();
        $curlCode = preg_match('/\bcURL error (\d+)\b/i', $raw, $m) === 1 ? (int) $m[1] : null;
        $suffix = $curlCode !== null ? " (cURL {$curlCode})" : '';

        $sslCurlCodes = [35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91, 98];
        if (
            ($curlCode !== null && in_array($curlCode, $sslCurlCodes, true))
            || preg_match('/\bSSL\b|certificate|cainfo/i', $raw) === 1
        ) {
            return [
                'code' => 'PROVIDER_SSL_ERROR',
                'message' => 'Perception provider TLS/SSL certificate verification failed.' . $suffix,
                'status' => 502,
                'retryable' => false,
                'request_sent' => false,
            ];
        }

        if ($curlCode === 28 || preg_match('/timed?\s*out/i', $raw) === 1) {
            $connectTimeoutHit = preg_match('/connect(?:ion)?\s*timed?\s*out/i', $raw) === 1;

            return [
                'code' => 'PROVIDER_TIMEOUT',
                'message' => 'Perception provider connection timed out.' . $suffix,
                'status' => 504,
                'retryable' => true,
                'request_sent' => ! $connectTimeoutHit,
            ];
        }

        return [
            'code' => 'PROVIDER_CONNECTION_FAILED',
            'message' => 'Unable to reach perception provider.' . $suffix,
            'status' => 503,
            'retryable' => true,
            'request_sent' => false,
        ];
    }

    private function parseRetryAfterSeconds(?string $header): int
    {
        if ($header === null || trim($header) === '') {
            return 30;
        }

        $trimmed = trim($header);
        if (ctype_digit($trimmed)) {
            return max(1, min(300, (int) $trimmed));
        }

        try {
            $target = CarbonImmutable::parse($trimmed, 'UTC');
            $seconds = (int) ceil(now('UTC')->diffInSeconds($target, false));

            return max(1, min(300, $seconds));
        } catch (Throwable) {
            return 30;
        }
    }
}
