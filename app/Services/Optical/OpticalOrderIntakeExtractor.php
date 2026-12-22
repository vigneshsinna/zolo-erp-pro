<?php

declare(strict_types=1);

namespace App\Services\Optical;

use App\Ai\Multimodal\Drivers\DefaultAudioTranscoder;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\ProductType;
use App\Services\Platform\CompanyContext;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Pluggable multimodal extractor for Optical RX paper sheets, PDFs, and WhatsApp voice notes.
 * Supports Google Gemini Interactions API (gemini-4-hydrogen / gemini-3.5-flash-lite / gemini-4-neon)
 * and NVIDIA Nemotron Omni. Always returns draft rows for human review — never writes ledger/orders.
 */
final class OpticalOrderIntakeExtractor
{
    private const SYSTEM_PROMPT = <<<'PROMPT'
You are a precision optical RX lab order-sheet extraction engine.
You read handwritten or printed optical order sheets (images/PDFs) and phone/WhatsApp voice notes (Malayalam, Tamil, English, or code-switched).
Extract EVERY individual optical order row accurately and output STRICT JSON matching the schema.

Domain rules (critical):
1. Handwritten minus sign: a horizontal bar written ABOVE a number (e.g. "200" with a bar on top) means NEGATIVE diopter power ("-2.00"). "050" with bar above = "-0.50". Inspect EVERY SPH and CYL cell closely for a faint top bar or minus stroke.
2. Two-digit/three-digit shorthand: "200" = "+2.00" (or "-2.00" if bar/minus present), "075" = "+0.75", "125" = "+1.25", "175" = "+1.75", "pl"/"plano" = "0.00". Diopter powers are almost always multiples of 0.25 (.00, .25, .50, .75) — never silently invent a value if smudged; flag in uncertain_fields.
3. Never guess or fabricate a missing AXIS when CYL is non-zero; leave blank "" and add the field to uncertain_fields.
4. Qty shorthand: "1/2", "1/2L", "1/2R", "single", or only ONE eye having powers => is_pair: false. "1P", "1 pair", "pair", or BOTH eyes having powers => is_pair: true.
5. Separate eyes cleanly into eyes.re (Right Eye / OD / RE) and eyes.le (Left Eye / OS / LE). If only one eye is ordered, leave the other eye's fields as "".
6. Capture brand_text (e.g. GKB, OSD, LT, TC, LBS, CHM), type_text (e.g. KBF, Prog, Progressive, D-Bifocal, UC, PG HMC, Blu-HMC), src_unc (e.g. 65 thin, 65 supra, 68 supra, 70 Nml thick, max thin), dia (number only if explicit, e.g. 65, 68, 70), customer_text (shop name + city), customer_order_no (party ref e.g. 6670, 1978, OB 6055), remark, and rate (margin price if visible, else null).
7. Always report confidence (0.0 to 1.0) per row and overall. Any smudged, crossed-out, or ambiguous value MUST be listed in uncertain_fields.
8. Include transcript with the verbatim heard/read summary for audio notes (empty string for clear sheets if not audio).
PROMPT;

    /** @return array<int, array{key: string, label: string, provider: string, model: string, configured: bool}> */
    public function availableProviders(): array
    {
        $geminiConfigured = !empty(config('optical_intake.gemini.api_key'));
        $nvidiaConfigured = !empty(config('optical_intake.nvidia.api_key'));

        return [
            [
                'key' => 'gemini',
                'label' => 'Gemini Hydrogen (Recommended)',
                'provider' => 'gemini',
                'model' => (string) config('optical_intake.gemini.models.standard', 'gemini-4-hydrogen'),
                'configured' => $geminiConfigured,
            ],
            [
                'key' => 'gemini_lite',
                'label' => 'Gemini Flash-Lite (Economy)',
                'provider' => 'gemini',
                'model' => (string) config('optical_intake.gemini.models.lite', 'gemini-3.5-flash-lite'),
                'configured' => $geminiConfigured,
            ],
            [
                'key' => 'gemini_pro',
                'label' => 'Gemini Neon (High Accuracy)',
                'provider' => 'gemini',
                'model' => (string) config('optical_intake.gemini.models.pro', 'gemini-4-neon'),
                'configured' => $geminiConfigured,
            ],
            [
                'key' => 'nvidia',
                'label' => 'NVIDIA Nemotron Omni (Trial)',
                'provider' => 'nvidia',
                'model' => (string) config('optical_intake.nvidia.model', 'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning'),
                'configured' => $nvidiaConfigured,
            ],
        ];
    }

    /** @return array{provider: string, model: string} */
    public function resolveProvider(string $requested = 'auto'): array
    {
        $key = strtolower(trim($requested ?: (string) config('optical_intake.default_provider', 'auto')));
        $list = collect($this->availableProviders())->keyBy('key');

        if ($key !== 'auto' && $list->has($key)) {
            $chosen = $list->get($key);
            if (!$chosen['configured']) {
                $envVar = $chosen['provider'] === 'gemini' ? 'GEMINI_API_KEY' : 'NVIDIA_API_KEY';
                throw ValidationException::withMessages([
                    'provider' => "Selected AI provider ({$chosen['label']}) is not configured. Set {$envVar} in .env.",
                ]);
            }
            return ['provider' => $chosen['provider'], 'model' => $chosen['model']];
        }

        // Auto order: Gemini Hydrogen -> NVIDIA Omni
        foreach (['gemini', 'nvidia'] as $fallbackKey) {
            $candidate = $list->get($fallbackKey);
            if ($candidate && $candidate['configured']) {
                return ['provider' => $candidate['provider'], 'model' => $candidate['model']];
            }
        }

        throw ValidationException::withMessages([
            'provider' => 'No AI API key configured. Add GEMINI_API_KEY or NVIDIA_API_KEY to .env.',
        ]);
    }

    /**
     * Extract, normalize, and company-match optical order rows from an uploaded/inbound file.
     *
     * @return array{
     *   provider: string,
     *   model: string,
     *   transcript: string,
     *   confidence: float,
     *   rows: array<int, array<string, mixed>>,
     *   matched_customer_id: ?int
     * }
     */
    public function extractFromBinary(
        CompanyContext $context,
        string $binary,
        string $mime,
        string $mediaKind,
        string $requestedProvider = 'auto',
        ?string $senderPhone = null,
    ): array {
        if ($binary === '') {
            throw ValidationException::withMessages(['file' => 'Uploaded media file is empty.']);
        }

        $resolved = $this->resolveProvider($requestedProvider);
        $provider = $resolved['provider'];
        $model = $resolved['model'];

        // Build compact company dictionary hints so the model matches real shop/brand/type names accurately.
        $customers = Customer::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'city', 'phone_number', 'wa_number']);

        $brands = Brand::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->where('is_active', true)
            ->orderBy('title')
            ->get(['id', 'title']);

        $productTypes = Schema::hasTable('product_types')
            ? ProductType::withoutGlobalScopes()
                ->where('company_id', $context->companyId)
                ->orderBy('name')
                ->get(['id', 'name'])
            : collect();

        $phoneMatchedCustomer = $senderPhone ? $this->matchCustomerByPhone($customers, $senderPhone) : null;

        $userPrompt = $this->buildUserPrompt(
            $mediaKind,
            $brands->pluck('title')->take(40)->all(),
            $productTypes->pluck('name')->take(60)->all(),
            $customers->map(fn ($c) => trim($c->name . ($c->city ? ' (' . $c->city . ')' : '')))->take(80)->all(),
            $phoneMatchedCustomer ? $phoneMatchedCustomer->name : null
        );

        $rawText = $provider === 'gemini'
            ? $this->callGemini($model, $binary, $mime, $mediaKind, $userPrompt)
            : $this->callNvidia($model, $binary, $mime, $mediaKind, $userPrompt);

        $parsed = $this->parseModelJson($rawText);
        $rawRows = isset($parsed['orders']) && is_array($parsed['orders']) ? $parsed['orders'] : [];

        $normalizedRows = [];
        $confidenceSum = 0.0;
        $firstMatchedCustomerId = $phoneMatchedCustomer?->id;

        foreach ($rawRows as $idx => $row) {
            if (!is_array($row)) {
                continue;
            }
            $norm = $this->normalizeRow($row, $idx + 1, $customers, $brands, $productTypes, $phoneMatchedCustomer);
            if ($firstMatchedCustomerId === null && !empty($norm['customer_id'])) {
                $firstMatchedCustomerId = (int) $norm['customer_id'];
            }
            $confidenceSum += (float) ($norm['confidence'] ?? 0.5);
            $normalizedRows[] = $norm;
        }

        $overallConfidence = $normalizedRows !== []
            ? round($confidenceSum / count($normalizedRows), 4)
            : (float) ($parsed['overall_confidence'] ?? 0.0);

        return [
            'provider' => $provider,
            'model' => $model,
            'transcript' => trim((string) ($parsed['transcript'] ?? '')),
            'confidence' => max(0.0, min(1.0, $overallConfidence)),
            'rows' => $normalizedRows,
            'matched_customer_id' => $firstMatchedCustomerId,
        ];
    }

    /** @return array<string, mixed> */
    public function buildGeminiPayload(string $model, string $base64Data, string $mime, string $mediaKind, string $userPrompt): array
    {
        $mediaType = match ($mediaKind) {
            'audio' => 'audio',
            'pdf' => 'document',
            default => 'image',
        };

        return [
            'model' => $model,
            'system_instruction' => self::SYSTEM_PROMPT,
            'input' => [
                ['type' => 'text', 'text' => $userPrompt],
                ['type' => $mediaType, 'mime_type' => $mime, 'data' => $base64Data],
            ],
            'response_format' => $this->jsonSchema(),
            'generation_config' => [
                'thinking_level' => str_contains($model, 'neon') ? 'high' : 'low',
                'max_output_tokens' => 8192,
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function buildNvidiaPayload(string $model, string $base64Data, string $mime, string $mediaKind, string $userPrompt): array
    {
        $content = [['type' => 'text', 'text' => $userPrompt]];
        if ($mediaKind === 'audio') {
            $content[] = [
                'type' => 'audio_url',
                'audio_url' => ['url' => 'data:' . $mime . ';base64,' . $base64Data],
            ];
        } else {
            $content[] = [
                'type' => 'image_url',
                'image_url' => ['url' => 'data:' . $mime . ';base64,' . $base64Data],
            ];
        }

        return [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => self::SYSTEM_PROMPT . "\nReturn ONLY valid JSON with keys: transcript, overall_confidence, orders."],
                ['role' => 'user', 'content' => $content],
            ],
            'temperature' => 0.1,
            'max_tokens' => 4096,
        ];
    }

    private function callGemini(string &$model, string $binary, string $mime, string $mediaKind, string $userPrompt): string
    {
        $apiKey = (string) config('optical_intake.gemini.api_key');
        if ($apiKey === '') {
            throw new RuntimeException('GEMINI_API_KEY is not configured.');
        }

        $baseUrl = (string) config('optical_intake.gemini.base_url', 'https://generativelanguage.googleapis.com');
        $revision = (string) config('optical_intake.gemini.api_revision', '2026-05-20');
        $timeout = (int) config('optical_intake.gemini.timeout_seconds', 90);
        $liteModel = (string) config('optical_intake.gemini.models.lite', 'gemini-3.5-flash-lite');

        $candidates = [$model];
        if ($liteModel !== '' && $liteModel !== $model) {
            $candidates[] = $liteModel;
        }

        $response = null;
        $lastStatus = 0;
        $lastBody = '';
        $base64 = base64_encode($binary);

        foreach ($candidates as $idx => $candidateModel) {
            $payload = $this->buildGeminiPayload($candidateModel, $base64, $mime, $mediaKind, $userPrompt);
            $response = Http::timeout($timeout)
                ->withHeaders([
                    'x-goog-api-key' => $apiKey,
                    'Api-Revision' => $revision,
                    'Content-Type' => 'application/json',
                ])
                ->post($baseUrl . '/v1/interactions', $payload);

            if ($response->successful()) {
                $model = $candidateModel;
                break;
            }

            $lastStatus = $response->status();
            $lastBody = mb_substr($response->body(), 0, 300);

            // Fall back to lite model on transient overload (503) or rate-limit (429).
            if (!in_array($lastStatus, [429, 503], true) || $idx === count($candidates) - 1) {
                throw new RuntimeException("Gemini extraction failed (HTTP {$lastStatus}): {$lastBody}");
            }
        }

        if (!$response || !$response->successful()) {
            throw new RuntimeException("Gemini extraction failed (HTTP {$lastStatus}): {$lastBody}");
        }

        $json = $response->json();
        if (is_array($json)) {
            if (!empty($json['output_text']) && is_string($json['output_text'])) {
                return $json['output_text'];
            }
            if (!empty($json['steps']) && is_array($json['steps'])) {
                $parts = [];
                foreach (array_reverse($json['steps']) as $step) {
                    if (($step['type'] ?? '') === 'model_output' && !empty($step['content']) && is_array($step['content'])) {
                        foreach ($step['content'] as $c) {
                            if (($c['type'] ?? '') === 'text' && isset($c['text'])) {
                                $parts[] = (string) $c['text'];
                            }
                        }
                        if ($parts !== []) {
                            return implode('', $parts);
                        }
                    }
                }
            }
        }

        return (string) $response->body();
    }

    private function callNvidia(string $model, string $binary, string $mime, string $mediaKind, string $userPrompt): string
    {
        $apiKey = (string) config('optical_intake.nvidia.api_key');
        if ($apiKey === '') {
            throw new RuntimeException('NVIDIA_API_KEY is not configured.');
        }

        if ($mediaKind === 'pdf') {
            throw ValidationException::withMessages([
                'provider' => 'NVIDIA trial driver supports images & WAV audio. Switch provider to Gemini for PDF sheets.',
            ]);
        }

        $payloadBinary = $binary;
        $payloadMime = $mime;
        if ($mediaKind === 'audio' && $mime !== 'audio/wav' && $mime !== 'audio/x-wav') {
            $tmpIn = tempnam(sys_get_temp_dir(), 'oos_in_');
            $tmpOut = tempnam(sys_get_temp_dir(), 'oos_wav_');
            try {
                if ($tmpIn === false || $tmpOut === false) {
                    throw new RuntimeException('Temp staging unavailable.');
                }
                file_put_contents($tmpIn, $binary);
                app(DefaultAudioTranscoder::class)->transcodeToWav16kMono($tmpIn, $mime, $tmpOut, 300);
                $payloadBinary = (string) file_get_contents($tmpOut);
                $payloadMime = 'audio/wav';
            } catch (\Throwable) {
                throw ValidationException::withMessages([
                    'file' => 'Audio conversion to WAV requires ffmpeg on the server, or switch AI provider to Gemini (supports .ogg/.mp3/.mpeg natively).',
                ]);
            } finally {
                if (is_string($tmpIn) && is_file($tmpIn)) {
                    @unlink($tmpIn);
                }
                if (is_string($tmpOut) && is_file($tmpOut)) {
                    @unlink($tmpOut);
                }
            }
        }

        $baseUrl = (string) config('optical_intake.nvidia.base_url', 'https://integrate.api.nvidia.com/v1');
        $timeout = (int) config('optical_intake.nvidia.timeout_seconds', 90);

        $payload = $this->buildNvidiaPayload($model, base64_encode($payloadBinary), $payloadMime, $mediaKind, $userPrompt);

        $response = Http::timeout($timeout)
            ->withToken($apiKey)
            ->acceptJson()
            ->post($baseUrl . '/chat/completions', $payload);

        if (!$response->successful()) {
            throw new RuntimeException('NVIDIA extraction failed (HTTP ' . $response->status() . '): ' . mb_substr($response->body(), 0, 300));
        }

        return (string) ($response->json('choices.0.message.content') ?? '');
    }

    /** @return array<string, mixed> */
    private function parseModelJson(string $rawText): array
    {
        $cleaned = trim($rawText);
        if (str_starts_with($cleaned, '```')) {
            $cleaned = (string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $cleaned);
        }

        $decoded = json_decode($cleaned, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        // Recover JSON object if wrapped in commentary.
        $start = strpos($cleaned, '{');
        $end = strrpos($cleaned, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $sub = json_decode(substr($cleaned, $start, $end - $start + 1), true);
            if (is_array($sub)) {
                return $sub;
            }
        }

        throw new RuntimeException('AI response was not valid JSON. Try re-uploading a clearer photo or higher-tier model.');
    }

    /**
     * @param array<string, mixed> $row
     * @param \Illuminate\Support\Collection<int, Customer> $customers
     * @param \Illuminate\Support\Collection<int, Brand> $brands
     * @param \Illuminate\Support\Collection<int, ProductType> $productTypes
     * @return array<string, mixed>
     */
    private function normalizeRow(
        array $row,
        int $fallbackOrd,
        $customers,
        $brands,
        $productTypes,
        ?Customer $phoneMatchedCustomer,
    ): array {
        $uncertain = array_values(array_unique(array_filter(array_map('strval', (array) ($row['uncertain_fields'] ?? [])))));

        $customerText = trim((string) ($row['customer_text'] ?? ''));
        $matchedCustomer = $phoneMatchedCustomer ?: $this->matchBestByName($customers, $customerText, fn ($c) => $c->name . ' ' . ($c->city ?? ''));
        if (!$matchedCustomer && $customerText !== '') {
            $uncertain[] = 'customer_id';
        }

        $brandText = trim((string) ($row['brand_text'] ?? ''));
        $matchedBrand = $brandText !== '' ? $this->matchBestByName($brands, $brandText, fn ($b) => $b->title) : null;
        if (!$matchedBrand && $brandText !== '') {
            $uncertain[] = 'brand_id';
        }

        $typeText = trim((string) ($row['type_text'] ?? ''));
        $matchedType = $typeText !== '' ? $this->matchBestByName($productTypes, $typeText, fn ($t) => $t->name) : null;
        if (!$matchedType && $typeText !== '') {
            $uncertain[] = 'product_type_id';
        }

        $eyesOut = ['re' => [], 'le' => []];
        $hasRe = false;
        $hasLe = false;

        foreach (['re', 'le'] as $eye) {
            $eyeRaw = is_array($row['eyes'][$eye] ?? null) ? $row['eyes'][$eye] : [];
            foreach (['sph', 'cyl', 'axis', 'addition'] as $field) {
                $val = trim((string) ($eyeRaw[$field] ?? ''));
                if ($val === '') {
                    $eyesOut[$eye][$field] = '';
                    continue;
                }
                try {
                    $eyesOut[$eye][$field] = $field === 'axis'
                        ? (string) (OpticalSpecNormalizer::normalizeAxis($val, "{$eye}.axis") ?? '')
                        : (string) (OpticalSpecNormalizer::normalizePower($val, "{$eye}.{$field}") ?? '');
                } catch (\Throwable) {
                    $eyesOut[$eye][$field] = $val;
                    $uncertain[] = "{$eye}.{$field}";
                }
                if ($eyesOut[$eye][$field] !== '') {
                    if ($field !== 'axis' && preg_match('/^[+-]?\d+\.(\d{2})$/', $eyesOut[$eye][$field], $pm) && ((int) $pm[1]) % 25 !== 0) {
                        $uncertain[] = "{$eye}.{$field}";
                    }
                    if ($eye === 're') {
                        $hasRe = true;
                    } else {
                        $hasLe = true;
                    }
                }
            }
            if (($eyesOut[$eye]['cyl'] ?? '') !== '' && ($eyesOut[$eye]['cyl'] ?? '') !== '0.00' && ($eyesOut[$eye]['axis'] ?? '') === '') {
                $uncertain[] = "{$eye}.axis";
            }
        }

        $dia = '';
        $diaRaw = trim((string) ($row['dia'] ?? ''));
        if ($diaRaw !== '') {
            try {
                $dia = (string) (OpticalSpecNormalizer::normalizeDia($diaRaw, 'dia') ?? '');
            } catch (\Throwable) {
                $dia = $diaRaw;
                $uncertain[] = 'dia';
            }
        }

        $isPair = array_key_exists('is_pair', $row) && $row['is_pair'] !== null
            ? (bool) $row['is_pair']
            : ($hasRe && $hasLe);

        $rate = isset($row['rate']) && is_numeric($row['rate']) && (float) $row['rate'] >= 0
            ? number_format((float) $row['rate'], 2, '.', '')
            : '';

        $sheetOrdNo = trim((string) ($row['sheet_ord_no'] ?? sprintf('%02d', $fallbackOrd)));
        $remarkParts = array_filter([
            trim((string) ($row['remark'] ?? '')),
            (!$matchedCustomer && $customerText !== '') ? 'Shop: ' . $customerText : '',
            (!$matchedType && $typeText !== '') ? 'Type: ' . $typeText : '',
            (!$matchedBrand && $brandText !== '') ? 'Brand: ' . $brandText : '',
        ]);

        return [
            'sheet_ord_no' => $sheetOrdNo,
            'customer_id' => $matchedCustomer ? (string) $matchedCustomer->id : '',
            'customer_text' => $customerText,
            'brand_id' => $matchedBrand ? (string) $matchedBrand->id : '',
            'brand_text' => $brandText,
            'product_type_id' => $matchedType ? (string) $matchedType->id : '',
            'type_text' => $typeText,
            'product_id' => '',
            'product_text' => '',
            'is_pair' => $isPair,
            'pair_manual' => true,
            'src_unc' => trim((string) ($row['src_unc'] ?? '')),
            'dia' => $dia,
            'unit_rate' => $rate,
            'discount' => '',
            'customer_order_no' => trim((string) ($row['customer_order_no'] ?? '')),
            'remark' => implode(' · ', $remarkParts),
            'eyes' => $eyesOut,
            'confidence' => max(0.0, min(1.0, (float) ($row['confidence'] ?? 0.6))),
            'uncertain_fields' => array_values(array_unique($uncertain)),
        ];
    }

    /**
     * @param \Illuminate\Support\Collection<int, Customer> $customers
     */
    private function matchCustomerByPhone($customers, string $phone): ?Customer
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (strlen($digits) < 7) {
            return null;
        }
        $tail = substr($digits, -10);

        foreach ($customers as $c) {
            foreach ([$c->wa_number ?? '', $c->phone_number ?? ''] as $cand) {
                $candDigits = preg_replace('/\D+/', '', (string) $cand) ?? '';
                if ($candDigits !== '' && str_ends_with($candDigits, $tail)) {
                    return $c;
                }
            }
        }

        return null;
    }

    /**
     * Conservative case-insensitive fuzzy match within the active company's dictionary.
     *
     * @param \Illuminate\Support\Collection<int, mixed> $collection
     */
    private function matchBestByName($collection, string $needle, callable $labelFn): mixed
    {
        $normNeedle = $this->normToken($needle);
        if ($normNeedle === '' || $collection->isEmpty()) {
            return null;
        }

        $best = null;
        $bestScore = 0.0;

        foreach ($collection as $item) {
            $label = $this->normToken((string) $labelFn($item));
            if ($label === '') {
                continue;
            }
            if ($label === $normNeedle) {
                return $item;
            }

            $score = 0.0;
            if (str_contains($label, $normNeedle) || str_contains($normNeedle, $label)) {
                $score = 0.85;
            } else {
                similar_text($normNeedle, $label, $pct);
                $score = $pct / 100.0;
            }

            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $item;
            }
        }

        return $bestScore >= 0.72 ? $best : null;
    }

    private function normToken(string $s): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower($s)));
    }

    /**
     * @param array<int, string> $brands
     * @param array<int, string> $types
     * @param array<int, string> $customers
     */
    private function buildUserPrompt(string $mediaKind, array $brands, array $types, array $customers, ?string $knownCustomer): string
    {
        $kindLabel = match ($mediaKind) {
            'audio' => 'WhatsApp/phone voice note (may be Malayalam, Tamil, English, or mixed)',
            'pdf' => 'PDF optical RX order sheet',
            default => 'photograph/scan of an optical RX order sheet',
        };

        $lines = [
            "Extract all optical order rows from this {$kindLabel}.",
            $knownCustomer ? "Sender phone matched known customer: {$knownCustomer}" : 'Sender customer is unknown unless named in the sheet/audio.',
            'Known brands in this company: ' . ($brands !== [] ? implode(', ', $brands) : 'none listed'),
            'Known lens types in this company: ' . ($types !== [] ? implode(', ', $types) : 'none listed'),
            'Known customers (sample): ' . ($customers !== [] ? implode(', ', $customers) : 'none listed'),
            'Return strict JSON with transcript, overall_confidence, and orders[].',
        ];

        return implode("\n", $lines);
    }

    /** @return array<string, mixed> */
    private function jsonSchema(): array
    {
        $eyeSchema = [
            'type' => 'object',
            'properties' => [
                'sph' => ['type' => 'string'],
                'cyl' => ['type' => 'string'],
                'axis' => ['type' => 'string'],
                'addition' => ['type' => 'string'],
            ],
            'required' => ['sph', 'cyl', 'axis', 'addition'],
        ];

        return [
            'type' => 'object',
            'properties' => [
                'transcript' => ['type' => 'string'],
                'overall_confidence' => ['type' => 'number'],
                'orders' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'sheet_ord_no' => ['type' => 'string'],
                            'customer_text' => ['type' => 'string'],
                            'brand_text' => ['type' => 'string'],
                            'type_text' => ['type' => 'string'],
                            'src_unc' => ['type' => 'string'],
                            'dia' => ['type' => 'string'],
                            'is_pair' => ['type' => 'boolean'],
                            'rate' => ['type' => ['number', 'null']],
                            'customer_order_no' => ['type' => 'string'],
                            'remark' => ['type' => 'string'],
                            'confidence' => ['type' => 'number'],
                            'uncertain_fields' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'eyes' => [
                                'type' => 'object',
                                'properties' => [
                                    're' => $eyeSchema,
                                    'le' => $eyeSchema,
                                ],
                                'required' => ['re', 'le'],
                            ],
                        ],
                        'required' => ['sheet_ord_no', 'customer_text', 'is_pair', 'eyes', 'confidence'],
                    ],
                ],
            ],
            'required' => ['transcript', 'overall_confidence', 'orders'],
        ];
    }
}
