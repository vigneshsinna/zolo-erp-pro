<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CompanyBranch;
use App\Models\OpticalIntakeItem;
use App\Services\Industry\IndustryProfileService;
use App\Services\Optical\OpticalOrderIntakeExtractor;
use App\Services\Platform\CompanyContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Inbound WhatsApp webhook for automated Optical RX paper/PDF/voice intake.
 * Supports:
 *   1. Official Meta WhatsApp Cloud API (HMAC-SHA256 via X-Hub-Signature-256)
 *   2. n8n / trusted relay forwarding (shared secret via X-Zolo-Webhook-Secret)
 *
 * Strictly optical-vertical isolated and NEVER posts financial/order writes autonomously:
 * every inbound order lands in `optical_intake_items` for 1-click review inside Fast Order Sheet.
 */
final class OpticalWhatsappWebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        $expected = (string) config('optical_intake.whatsapp.verify_token', '');
        $mode = (string) $request->query('hub_mode', $request->query('hub.mode', ''));
        $token = (string) $request->query('hub_verify_token', $request->query('hub.verify_token', ''));
        $challenge = (string) $request->query('hub_challenge', $request->query('hub.challenge', ''));

        if ($expected === '' || $mode !== 'subscribe' || !hash_equals($expected, $token)) {
            return response('Forbidden', 403);
        }

        return response($challenge, 200)->header('Content-Type', 'text/plain');
    }

    public function handle(Request $request): JsonResponse
    {
        if (!Schema::hasTable('optical_intake_items')) {
            return response()->json(['ok' => false, 'error' => 'optical_intake_items table not migrated'], 503);
        }

        $isN8n = $this->verifyN8nSecret($request);
        $isMeta = !$isN8n && $this->verifyMetaSignature($request);

        if (!$isN8n && !$isMeta) {
            return response()->json(['ok' => false, 'error' => 'Invalid webhook signature'], 403);
        }

        if ($isN8n) {
            return $this->handleN8nForward($request);
        }

        return $this->handleMetaPayload($request);
    }

    private function verifyN8nSecret(Request $request): bool
    {
        $secret = (string) config('optical_intake.whatsapp.n8n_secret', '');
        $provided = (string) $request->header('X-Zolo-Webhook-Secret', '');
        return $secret !== '' && $provided !== '' && hash_equals($secret, $provided);
    }

    private function verifyMetaSignature(Request $request): bool
    {
        $appSecret = (string) config('optical_intake.whatsapp.app_secret', '');
        $header = (string) $request->header('X-Hub-Signature-256', '');
        if ($appSecret === '' || !str_starts_with($header, 'sha256=')) {
            return false;
        }
        $expected = 'sha256=' . hash_hmac('sha256', $request->getContent(), $appSecret);
        return hash_equals($expected, $header);
    }

    private function handleN8nForward(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'company_id' => ['nullable', 'integer', 'min:1'],
            'sender_phone' => ['nullable', 'string', 'max:40'],
            'external_message_id' => ['nullable', 'string', 'max:191'],
            'media_mime' => ['required', 'string', 'max:100'],
            'media_base64' => ['required', 'string'],
            'original_filename' => ['nullable', 'string', 'max:191'],
            'provider' => ['nullable', 'in:auto,gemini,gemini_lite,gemini_pro,nvidia'],
        ]);

        $companyId = (int) ($validated['company_id'] ?? config('optical_intake.whatsapp.default_company_id') ?? 0);
        $context = $this->resolveOpticalContext($companyId);
        if (!$context) {
            return response()->json(['ok' => false, 'error' => 'Company is not configured as an Optical profile.'], 403);
        }

        $binary = base64_decode((string) $validated['media_base64'], true);
        if ($binary === false || $binary === '') {
            return response()->json(['ok' => false, 'error' => 'Invalid base64 media payload.'], 422);
        }

        $item = $this->ingestAndExtract(
            context: $context,
            binary: $binary,
            mime: (string) $validated['media_mime'],
            senderPhone: $validated['sender_phone'] ?? null,
            externalMessageId: $validated['external_message_id'] ?? null,
            originalFilename: $validated['original_filename'] ?? null,
            provider: (string) ($validated['provider'] ?? 'auto'),
        );

        return response()->json([
            'ok' => true,
            'intake_id' => $item->id,
            'status' => $item->status,
            'row_count' => is_array($item->extracted_rows_json) ? count($item->extracted_rows_json) : 0,
        ]);
    }

    private function handleMetaPayload(Request $request): JsonResponse
    {
        $entries = (array) $request->input('entry', []);
        $processed = 0;

        foreach ($entries as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = (array) ($change['value'] ?? []);
                $phoneNumberId = (string) ($value['metadata']['phone_number_id'] ?? '');
                $messages = (array) ($value['messages'] ?? []);
                if ($messages === []) {
                    continue;
                }

                $wsRow = Schema::hasTable('whatsapp_settings') && $phoneNumberId !== ''
                    ? DB::table('whatsapp_settings')->where('phone_number_id', $phoneNumberId)->first()
                    : null;

                $companyId = (int) (($wsRow && isset($wsRow->company_id) ? $wsRow->company_id : null)
                    ?? config('optical_intake.whatsapp.default_company_id')
                    ?? 0);

                $context = $this->resolveOpticalContext($companyId);
                if (!$context) {
                    Log::warning('Optical WhatsApp webhook skipped: non-optical or unmapped company.', ['phone_number_id' => $phoneNumberId]);
                    continue;
                }

                $accessToken = (string) ($wsRow->permanent_access_token ?? env('WHATSAPP_ACCESS_TOKEN', ''));
                if ($accessToken === '') {
                    Log::warning('Optical WhatsApp webhook missing access token.', ['company_id' => $companyId]);
                    continue;
                }

                foreach ($messages as $msg) {
                    $msgId = (string) ($msg['id'] ?? '');
                    $type = (string) ($msg['type'] ?? '');
                    $from = (string) ($msg['from'] ?? '');

                    if (!in_array($type, ['image', 'document', 'audio', 'voice'], true)) {
                        continue;
                    }

                    // Idempotency guard for Meta webhook retries
                    if ($msgId !== '' && OpticalIntakeItem::withoutGlobalScopes()
                        ->where('company_id', $context->companyId)
                        ->where('external_message_id', $msgId)
                        ->exists()) {
                        continue;
                    }

                    $mediaObj = (array) ($msg[$type] ?? []);
                    $mediaId = (string) ($mediaObj['id'] ?? '');
                    if ($mediaId === '') {
                        continue;
                    }

                    $downloaded = $this->downloadMetaMedia($mediaId, $accessToken);
                    if (!$downloaded) {
                        continue;
                    }

                    $item = $this->ingestAndExtract(
                        context: $context,
                        binary: $downloaded['binary'],
                        mime: (string) ($mediaObj['mime_type'] ?? $downloaded['mime']),
                        senderPhone: $from,
                        externalMessageId: $msgId !== '' ? $msgId : null,
                        originalFilename: isset($mediaObj['filename']) ? (string) $mediaObj['filename'] : null,
                        provider: 'auto',
                    );

                    $processed++;

                    if (config('optical_intake.whatsapp.auto_ack_reply', true) && $phoneNumberId !== '' && $from !== '') {
                        $rowCount = is_array($item->extracted_rows_json) ? count($item->extracted_rows_json) : 0;
                        $reply = $item->status === 'extracted' && $rowCount > 0
                            ? "Order received! {$rowCount} optical item(s) queued for quick verification. We will share your SO# shortly."
                            : 'Order received! Our team is reviewing your sheet/voice note and will confirm shortly.';
                        $this->sendMetaAck($phoneNumberId, $accessToken, $from, $reply);
                    }
                }
            }
        }

        return response()->json(['ok' => true, 'processed' => $processed]);
    }

    private function resolveOpticalContext(int $companyId): ?CompanyContext
    {
        if ($companyId <= 0) {
            return null;
        }
        $branchId = (int) (CompanyBranch::where('company_id', $companyId)->where('is_active', true)->orderBy('id')->value('id') ?? 0);
        if ($branchId <= 0) {
            return null;
        }
        $fyId = Schema::hasTable('financial_years')
            ? (int) (DB::table('financial_years')->where('company_id', $companyId)->orderByDesc('id')->value('id') ?? 1)
            : 1;

        $ctx = new CompanyContext($companyId, $branchId, max(1, $fyId));
        return IndustryProfileService::isOptical($ctx) ? $ctx : null;
    }

    /** @return array{binary: string, mime: string}|null */
    private function downloadMetaMedia(string $mediaId, string $accessToken): ?array
    {
        $ver = (string) config('optical_intake.whatsapp.graph_version', 'v21.0');
        $meta = Http::timeout(20)->withToken($accessToken)->get("https://graph.facebook.com/{$ver}/{$mediaId}");
        if (!$meta->successful()) {
            Log::warning('Meta media metadata fetch failed.', ['media_id' => $mediaId, 'status' => $meta->status()]);
            return null;
        }
        $url = (string) ($meta->json('url') ?? '');
        $mime = (string) ($meta->json('mime_type') ?? 'application/octet-stream');
        if ($url === '') {
            return null;
        }
        $file = Http::timeout(45)->withToken($accessToken)->get($url);
        if (!$file->successful()) {
            Log::warning('Meta media download failed.', ['media_id' => $mediaId, 'status' => $file->status()]);
            return null;
        }
        return ['binary' => $file->body(), 'mime' => $mime];
    }

    private function sendMetaAck(string $phoneNumberId, string $accessToken, string $to, string $text): void
    {
        $ver = (string) config('optical_intake.whatsapp.graph_version', 'v21.0');
        try {
            Http::timeout(10)->withToken($accessToken)->post("https://graph.facebook.com/{$ver}/{$phoneNumberId}/messages", [
                'messaging_product' => 'whatsapp',
                'to' => $to,
                'type' => 'text',
                'text' => ['body' => $text],
            ]);
        } catch (\Throwable $e) {
            Log::info('WhatsApp ack skipped.', ['error' => $e->getMessage()]);
        }
    }

    private function ingestAndExtract(
        CompanyContext $context,
        string $binary,
        string $mime,
        ?string $senderPhone,
        ?string $externalMessageId,
        ?string $originalFilename,
        string $provider,
    ): OpticalIntakeItem {
        if ($externalMessageId) {
            $existing = OpticalIntakeItem::withoutGlobalScopes()
                ->where('company_id', $context->companyId)
                ->where('external_message_id', $externalMessageId)
                ->first();
            if ($existing) {
                return $existing;
            }
        }

        $cleanMime = strtolower(trim(explode(';', $mime)[0]));
        $mediaKind = str_starts_with($cleanMime, 'audio/')
            ? 'audio'
            : ($cleanMime === 'application/pdf' ? 'pdf' : 'image');

        $ext = match ($cleanMime) {
            'application/pdf' => 'pdf',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'audio/ogg' => 'ogg',
            'audio/mpeg', 'audio/mp3' => 'mp3',
            'audio/wav', 'audio/x-wav' => 'wav',
            'audio/mp4', 'audio/m4a' => 'm4a',
            default => $mediaKind === 'audio' ? 'ogg' : 'jpg',
        };

        $id = (string) Str::uuid();
        $disk = (string) config('optical_intake.disk', 'ai_private');
        $path = "optical_intake/{$context->companyId}/{$id}.{$ext}";
        Storage::disk($disk)->put($path, $binary);

        $item = OpticalIntakeItem::create([
            'id' => $id,
            'company_id' => $context->companyId,
            'branch_id' => $context->branchId,
            'source' => 'whatsapp',
            'external_message_id' => $externalMessageId,
            'sender_phone' => $senderPhone,
            'media_kind' => $mediaKind,
            'media_path' => $path,
            'media_mime' => $cleanMime,
            'original_filename' => $originalFilename,
            'status' => 'queued',
        ]);

        try {
            $result = app(OpticalOrderIntakeExtractor::class)->extractFromBinary(
                context: $context,
                binary: $binary,
                mime: $cleanMime,
                mediaKind: $mediaKind,
                requestedProvider: $provider,
                senderPhone: $senderPhone,
            );
            $item->forceFill([
                'provider' => $result['provider'],
                'model' => $result['model'],
                'status' => 'extracted',
                'confidence' => $result['confidence'],
                'raw_transcript' => $result['transcript'] !== '' ? $result['transcript'] : null,
                'extracted_rows_json' => $result['rows'],
                'matched_customer_id' => $result['matched_customer_id'],
            ])->save();
        } catch (\Throwable $e) {
            $item->forceFill([
                'status' => 'failed',
                'error_message' => mb_substr($e->getMessage(), 0, 500),
            ])->save();
        }

        return $item->fresh();
    }
}
