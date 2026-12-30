<?php

declare(strict_types=1);

namespace Tests\Unit\Ai\Multimodal;

use App\Ai\Billing\Services\ModelCostCalculator;
use App\Ai\DTOs\AiPrincipal;
use App\Ai\Gateway\ApprovedModelGateway;
use App\Ai\Multimodal\Clients\GeminiPerceptionClient;
use App\Ai\Multimodal\Clients\NvidiaOmniPerceptionClient;
use App\Ai\Multimodal\Clients\RoutingPerceptionClient;
use App\Ai\Multimodal\Enums\ModelPurpose;
use App\Ai\Multimodal\Exceptions\MultimodalException;
use App\Ai\Services\AiFeatureGate;
use App\Ai\Services\PlatformAiSettingsService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

final class GeminiPerceptionAndRoutingTest extends TestCase
{
    private function principal(): AiPrincipal
    {
        return new AiPrincipal(
            actorId: 10,
            companyId: 1,
            branchId: 1,
            financialYearId: 1,
            permittedToolNames: ['receivables.outstanding.v1'],
            requestId: '11111111-1111-1111-1111-111111111111',
            isActive: true,
        );
    }

    public function test_gemini_payload_excludes_tools_and_sets_interactions_media_blocks(): void
    {
        $client = new GeminiPerceptionClient(
            app(ApprovedModelGateway::class),
            app(AiFeatureGate::class),
        );

        $imagePayload = $client->buildPayload(
            model: 'gemini-4-hydrogen',
            systemPrompt: 'Extract JSON only.',
            input: [
                ['type' => 'text', 'text' => 'Read invoice'],
                ['type' => 'image', 'mime_type' => 'image/png', 'data' => base64_encode('fake-img')],
            ],
            options: ['thinking_level' => ''],
        );

        $this->assertArrayNotHasKey('tools', $imagePayload);
        $this->assertArrayNotHasKey('tool_choice', $imagePayload);
        $this->assertArrayNotHasKey('functions', $imagePayload);
        $this->assertSame('gemini-4-hydrogen', $imagePayload['model']);
        $this->assertSame('low', $imagePayload['generation_config']['thinking_level']);
        $this->assertSame('image', $imagePayload['input'][1]['type']);
        $this->assertSame('image/png', $imagePayload['input'][1]['mime_type']);

        $neonPayload = $client->buildPayload(
            model: 'gemini-4-neon',
            systemPrompt: 'Extract JSON.',
            input: [['type' => 'text', 'text' => 'Read']],
            options: ['thinking_level' => ''],
        );
        $this->assertSame('high', $neonPayload['generation_config']['thinking_level']);

        $schema = ['type' => 'object', 'properties' => ['document_type' => ['type' => 'string']], 'required' => ['document_type']];
        $structuredPayload = $client->buildPayload(
            model: 'gemini-4-hydrogen',
            systemPrompt: 'Extract JSON.',
            input: [['type' => 'text', 'text' => 'Read']],
            options: ['thinking_level' => 'medium', 'response_format' => $schema],
        );
        $this->assertSame('medium', $structuredPayload['generation_config']['thinking_level']);
        $this->assertSame($schema, $structuredPayload['response_format']);
        $this->assertArrayNotHasKey('tools', $structuredPayload);
    }

    public function test_gateway_uses_ai_multimodal_model_and_falls_back_to_gemini_default_when_blank(): void
    {
        $noOverride = $this->createStub(PlatformAiSettingsService::class);
        $noOverride->method('perceptionOverride')->willReturn(null);
        $gateway = new ApprovedModelGateway(app(AiFeatureGate::class), null, $noOverride);

        config()->set('ai_multimodal.provider', 'gemini');
        config()->set('ai_multimodal.model', 'gemini-4-hydrogen');
        config()->set('ai_multimodal.gemini.default_model', 'gemini-3.5-flash-lite');
        $this->assertSame(['provider' => 'gemini', 'model' => 'gemini-4-hydrogen'], $gateway->resolveApprovedPerceptionModel());

        config()->set('ai_multimodal.model', '');
        config()->set('ai_multimodal.gemini.default_model', 'gemini-4-hydrogen');
        $this->assertSame(['provider' => 'gemini', 'model' => 'gemini-4-hydrogen'], $gateway->resolveApprovedPerceptionModel());
    }

    public function test_gemini_client_parses_steps_and_meters_thought_tokens_with_output(): void
    {
        config()->set('ai_multimodal.enabled', true);
        config()->set('ai_multimodal.provider', 'gemini');
        config()->set('ai_multimodal.model', 'gemini-4-hydrogen');
        config()->set('ai.providers.gemini.key', 'AIza-test-key');

        Http::fake([
            'generativelanguage.googleapis.com/v1/interactions' => Http::response([
                'id' => 'int_12345',
                'status' => 'completed',
                'steps' => [
                    [
                        'type' => 'model_output',
                        'content' => [
                            ['type' => 'text', 'text' => '{"document_type":"purchase_bill","supplier_name":"ABC"}'],
                        ],
                    ],
                ],
                'usage' => [
                    'total_input_tokens' => 500,
                    'total_output_tokens' => 120,
                    'total_thought_tokens' => 30,
                ],
            ], 200),
        ]);

        $gate = $this->createStub(AiFeatureGate::class);
        $gate->method('isMultimodalEnabledForCompany')->willReturn(true);

        $gateway = $this->createStub(ApprovedModelGateway::class);
        $gateway->method('admitPerceptionDispatch')->willReturnCallback(function ($principal, $date, $purpose, $bytes, $cb) {
            return $cb('gemini', 'gemini-4-hydrogen');
        });

        $client = new GeminiPerceptionClient($gateway, $gate);
        $result = $client->extractStructuredFromImages(
            $this->principal(),
            '22222222-2222-2222-2222-222222222222',
            [['mime' => 'image/png', 'base64' => base64_encode('fake-img')]],
            'Extract JSON',
            'Read bill',
        );

        $this->assertSame('gemini', $result->provider);
        $this->assertSame('gemini-4-hydrogen', $result->model);
        $this->assertSame('purchase_bill', $result->parsedJson['document_type']);
        $this->assertSame(500, $result->inputTokens);
        $this->assertSame(150, $result->outputTokens);
        $this->assertSame('int_12345', $result->providerRequestId);
    }

    public function test_gemini_missing_key_and_ssl_and_timeout_classify_cleanly(): void
    {
        config()->set('ai_multimodal.enabled', true);
        config()->set('ai_multimodal.max_retry_attempts', 0);
        config()->set('ai.providers.gemini.key', '');

        $gate = $this->createStub(AiFeatureGate::class);
        $gate->method('isMultimodalEnabledForCompany')->willReturn(true);

        $gateway = $this->createStub(ApprovedModelGateway::class);
        $gateway->method('admitPerceptionDispatch')->willReturnCallback(function ($principal, $date, $purpose, $bytes, $cb) {
            return $cb('gemini', 'gemini-4-hydrogen');
        });

        $client = new GeminiPerceptionClient($gateway, $gate);

        try {
            $client->extractStructuredFromImages($this->principal(), 'm-1', [['mime' => 'image/png', 'base64' => base64_encode('x')]], 's', 'u');
            $this->fail('Expected missing key exception');
        } catch (MultimodalException $e) {
            $this->assertSame('PERCEPTION_PROVIDER_UNAVAILABLE', $e->errorCode);
            $this->assertFalse($e->details['request_sent'] ?? true);
        }

        config()->set('ai.providers.gemini.key', 'AIza-test-key');
        Http::fake([
            'generativelanguage.googleapis.com/*' => function () {
                throw new ConnectionException('cURL error 60: SSL certificate problem');
            },
        ]);

        try {
            $client->extractStructuredFromImages($this->principal(), 'm-2', [['mime' => 'image/png', 'base64' => base64_encode('x')]], 's', 'u');
            $this->fail('Expected SSL exception');
        } catch (MultimodalException $e) {
            $this->assertSame('PROVIDER_SSL_ERROR', $e->errorCode);
            $this->assertFalse($e->details['request_sent'] ?? true);
        }
    }

    public function test_routing_client_and_gateway_honor_platform_override_and_reject_invalid_model(): void
    {
        $override = $this->createStub(PlatformAiSettingsService::class);
        $override->method('reasoningOverride')->willReturn(['provider' => 'gemini', 'model' => 'gemini-4-hydrogen']);
        $override->method('perceptionOverride')->willReturn(['provider' => 'gemini', 'model' => 'gemini-4-hydrogen']);

        $gate = app(AiFeatureGate::class);
        $gateway = new ApprovedModelGateway($gate, null, $override);

        $this->assertSame(['provider' => 'gemini', 'model' => 'gemini-4-hydrogen'], $gateway->resolveApprovedModel());
        $this->assertSame(['provider' => 'gemini', 'model' => 'gemini-4-hydrogen'], $gateway->resolveApprovedPerceptionModel());
        $gateway->assertPurposeAllowsModel(ModelPurpose::PerceptionVision, 'gemini', 'gemini-4-hydrogen');
        $gateway->assertPurposeAllowsModel(ModelPurpose::PerceptionAudio, 'gemini', 'gemini-3.5-flash-lite');

        $nvidia = new NvidiaOmniPerceptionClient($gateway, $gate);
        $gemini = new GeminiPerceptionClient($gateway, $gate);
        $router = new RoutingPerceptionClient($gateway, $nvidia, $gemini);
        $this->assertInstanceOf(GeminiPerceptionClient::class, $router->activeClient());

        $nvidiaOverride = $this->createStub(PlatformAiSettingsService::class);
        $nvidiaOverride->method('perceptionOverride')->willReturn(['provider' => 'nvidia', 'model' => 'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning']);
        $nvidiaGateway = new ApprovedModelGateway($gate, null, $nvidiaOverride);
        $router2 = new RoutingPerceptionClient($nvidiaGateway, $nvidia, $gemini);
        $this->assertInstanceOf(NvidiaOmniPerceptionClient::class, $router2->activeClient());

        $this->expectException(InvalidArgumentException::class);
        $gateway->assertPurposeAllowsModel(ModelPurpose::PerceptionVision, 'gemini', 'gemini-1.5-flash');
    }

    public function test_gemini_rate_cards_are_configured_for_all_four_models(): void
    {
        $cards = config('ai_credits.default_rate_cards.cost_v1.gemini', []);
        foreach (['gemini-4-hydrogen', 'gemini-3.5-flash-lite', 'gemini-4-neon', 'gemini-4-carbon'] as $model) {
            $card = $cards[$model] ?? null;
            $this->assertIsArray($card, "Missing rate card for {$model}");
            $this->assertArrayHasKey('input_token', $card);
            $this->assertArrayHasKey('output_token', $card);
            $this->assertSame('0.00000000', $card['image']);
            $this->assertSame('0.00000000', $card['audio_second']);
        }
    }

    public function test_gemini_truncated_response_preserves_usage_and_finish_reason_even_when_text_is_empty(): void
    {
        config()->set('ai_multimodal.enabled', true);
        config()->set('ai_multimodal.provider', 'gemini');
        config()->set('ai_multimodal.model', 'gemini-4-hydrogen');
        config()->set('ai_multimodal.max_extraction_tokens', 16384);
        config()->set('ai.providers.gemini.key', 'AIza-test-key');

        $gate = $this->createStub(AiFeatureGate::class);
        $gate->method('isMultimodalEnabledForCompany')->willReturn(true);

        $gateway = $this->createStub(ApprovedModelGateway::class);
        $gateway->method('admitPerceptionDispatch')->willReturnCallback(function ($principal, $date, $purpose, $bytes, $cb) {
            return $cb('gemini', 'gemini-4-hydrogen');
        });

        $client = new GeminiPerceptionClient($gateway, $gate);

        // Case 1: partial output hit max_tokens with thought tokens counted in usage
        Http::fake([
            'generativelanguage.googleapis.com/v1/interactions' => Http::response([
                'id' => 'int_trunc_1',
                'status' => 'incomplete',
                'stop_reason' => 'max_tokens',
                'steps' => [
                    [
                        'type' => 'model_output',
                        'content' => [['type' => 'text', 'text' => '{"document_type":"lab_slip","orders":[{']],
                    ],
                ],
                'usage' => [
                    'total_input_tokens' => 2463,
                    'total_output_tokens' => 512,
                    'total_thought_tokens' => 3584,
                ],
            ], 200),
        ]);

        try {
            $client->extractStructuredFromImages(
                $this->principal(),
                '33333333-3333-3333-3333-333333333333',
                [['mime' => 'image/jpeg', 'base64' => base64_encode('fake-img')]],
                'Extract JSON',
                'Read register',
            );
            $this->fail('Expected TRUNCATED_PERCEPTION_RESPONSE for incomplete interaction.');
        } catch (MultimodalException $e) {
            $this->assertSame('TRUNCATED_PERCEPTION_RESPONSE', $e->errorCode);
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame('incomplete', $e->details['finish_reason']);
            $this->assertSame('max_tokens', $e->details['stop_reason']);
            $this->assertSame(2463, $e->details['input_tokens']);
            $this->assertSame(4096, $e->details['output_tokens']);
            $this->assertSame(3584, $e->details['thought_tokens']);
            $this->assertSame(16384, $e->details['max_output_tokens']);
            $this->assertSame('int_trunc_1', $e->details['provider_request_id']);
            $this->assertTrue($e->details['request_sent']);
        }

        // Case 2: thinking tokens exhausted entire budget with no visible text emitted
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([
            'generativelanguage.googleapis.com/v1/interactions' => Http::response([
                'id' => 'int_trunc_empty',
                'status' => 'incomplete',
                'steps' => [],
                'usage' => [
                    'total_input_tokens' => 2463,
                    'total_output_tokens' => 0,
                    'total_thought_tokens' => 4096,
                ],
            ], 200),
        ]);

        try {
            $client->extractStructuredFromImages(
                $this->principal(),
                '44444444-4444-4444-4444-444444444444',
                [['mime' => 'image/jpeg', 'base64' => base64_encode('fake-img')]],
                'Extract JSON',
                'Read register',
            );
            $this->fail('Expected TRUNCATED_PERCEPTION_RESPONSE when thoughts exhaust output budget.');
        } catch (MultimodalException $e) {
            $this->assertSame('TRUNCATED_PERCEPTION_RESPONSE', $e->errorCode);
            $this->assertSame('incomplete', $e->details['finish_reason']);
            $this->assertSame(2463, $e->details['input_tokens']);
            $this->assertSame(4096, $e->details['output_tokens']);
            $this->assertSame(4096, $e->details['thought_tokens']);
            $this->assertSame('int_trunc_empty', $e->details['provider_request_id']);
        }
    }

    public function test_gemini_empty_non_truncated_response_stays_empty_error_with_finish_reason(): void
    {
        config()->set('ai_multimodal.enabled', true);
        config()->set('ai_multimodal.provider', 'gemini');
        config()->set('ai_multimodal.model', 'gemini-4-hydrogen');
        config()->set('ai.providers.gemini.key', 'AIza-test-key');

        $gate = $this->createStub(AiFeatureGate::class);
        $gate->method('isMultimodalEnabledForCompany')->willReturn(true);

        $gateway = $this->createStub(ApprovedModelGateway::class);
        $gateway->method('admitPerceptionDispatch')->willReturnCallback(function ($principal, $date, $purpose, $bytes, $cb) {
            return $cb('gemini', 'gemini-4-hydrogen');
        });

        Http::fake([
            'generativelanguage.googleapis.com/v1/interactions' => Http::response([
                'id' => 'int_empty_1',
                'status' => 'completed',
                'steps' => [],
                'usage' => [
                    'total_input_tokens' => 1000,
                    'total_output_tokens' => 0,
                    'total_thought_tokens' => 12,
                ],
            ], 200),
        ]);

        $client = new GeminiPerceptionClient($gateway, $gate);

        try {
            $client->extractStructuredFromImages(
                $this->principal(),
                '55555555-5555-5555-5555-555555555555',
                [['mime' => 'image/jpeg', 'base64' => base64_encode('fake-img')]],
                'Extract JSON',
                'Read register',
            );
            $this->fail('Expected EMPTY_PERCEPTION_RESPONSE.');
        } catch (MultimodalException $e) {
            $this->assertSame('EMPTY_PERCEPTION_RESPONSE', $e->errorCode);
            $this->assertSame('completed', $e->details['finish_reason']);
            $this->assertSame(1000, $e->details['input_tokens']);
            $this->assertSame(12, $e->details['output_tokens']);
            $this->assertSame(12, $e->details['thought_tokens']);
            $this->assertSame('int_empty_1', $e->details['provider_request_id']);
        }
    }
}
