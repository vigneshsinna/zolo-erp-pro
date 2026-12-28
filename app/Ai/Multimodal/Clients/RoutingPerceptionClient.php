<?php

declare(strict_types=1);

namespace App\Ai\Multimodal\Clients;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Gateway\ApprovedModelGateway;
use App\Ai\Multimodal\Contracts\PerceptionClientInterface;
use App\Ai\Multimodal\DTOs\PerceptionResult;

/**
 * Resolves the active perception provider (NVIDIA or Google Gemini) at call time
 * via ApprovedModelGateway (honoring Developer Portal overrides and .env defaults).
 */
final class RoutingPerceptionClient implements PerceptionClientInterface
{
    public function __construct(
        protected ApprovedModelGateway $gateway,
        protected NvidiaOmniPerceptionClient $nvidiaClient,
        protected GeminiPerceptionClient $geminiClient,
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
        return $this->activeClient()->extractStructuredFromImages(
            $principal,
            $mediaId,
            $images,
            $systemPrompt,
            $userPrompt,
            $options,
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
        return $this->activeClient()->transcribeWavAudio(
            $principal,
            $mediaId,
            $wavBinary,
            $systemPrompt,
            $userPrompt,
            $options,
        );
    }

    public function activeClient(): PerceptionClientInterface
    {
        $provider = $this->gateway->resolveApprovedPerceptionModel()['provider'];

        return $provider === 'gemini' ? $this->geminiClient : $this->nvidiaClient;
    }
}
