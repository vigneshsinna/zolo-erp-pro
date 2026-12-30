<?php

declare(strict_types=1);

namespace App\Ai\Orders;

use App\Http\Controllers\Api\V1\IndustryOrderWebhookController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Local, non-production WhatsApp Cloud API replica for end-to-end testing without Meta webhooks.
 * Stores inbound/outbound threads and attachments on the private disk and feeds events through
 * the real HMAC-signed IndustryOrderWebhookController.
 */
final class WhatsAppReplicaStore
{
    public static function enabled(): bool
    {
        return config('industry_orders.enabled')
            && config('industry_orders.transport') === 'replica'
            && !app()->environment('production');
    }

    public static function assertEnabled(): void
    {
        abort_unless(self::enabled(), 404, 'WhatsApp replica is only available in non-production environments when AI_ORDER_TRANSPORT=replica.');
    }

    private function disk()
    {
        return Storage::disk((string) config('industry_orders.replica_disk', 'ai_private'));
    }

    private function root(string $channelId): string
    {
        abort_unless(preg_match('/^\d{1,32}$/D', $channelId), 422, 'Invalid channel ID.');

        return 'whatsapp_replica/'.$channelId;
    }

    private function cleanPhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (!preg_match('/^[1-9]\d{7,14}$/D', $digits)) {
            throw ValidationException::withMessages(['phone' => 'Enter a valid WhatsApp number with country code (digits only, e.g. 919876543210).']);
        }

        return $digits;
    }

    public function nextNumericMediaId(): string
    {
        return (string) random_int(1000000000, 9999999999).(string) (int) (microtime(true) * 100 % 10000);
    }

    public function storeInboundMedia(string $channelId, string $mediaId, string $bytes, string $mime): void
    {
        self::assertEnabled();
        abort_unless(preg_match('/^\d{1,40}$/D', $mediaId), 422);
        $base = $this->root($channelId).'/inbound/'.$mediaId;
        $this->disk()->put($base.'.bin', $bytes);
        $this->disk()->put($base.'.json', json_encode([
            'mime' => $mime,
            'size' => strlen($bytes),
            'created_at' => now('UTC')->toIso8601String(),
        ], JSON_THROW_ON_ERROR));
    }

    /** @return array{0: string, 1: string} */
    public function readInboundMedia(string $channelId, string $mediaId, string $kind): array
    {
        self::assertEnabled();
        $max = 5 * 1024 * 1024;
        if (!preg_match('/^\d{1,40}$/D', $mediaId)) {
            throw ValidationException::withMessages(['media' => 'Invalid replica media ID.']);
        }
        $path = $this->root($channelId).'/inbound/'.$mediaId.'.bin';
        if (!$this->disk()->exists($path)) {
            throw ValidationException::withMessages(['media' => 'Replica attachment not found.']);
        }
        $bytes = $this->disk()->get($path);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '';
        $allowed = $kind === 'image'
            ? ['image/jpeg', 'image/png']
            : ['audio/ogg', 'application/ogg', 'audio/mpeg', 'audio/wav', 'audio/x-wav'];
        if (!$bytes || strlen($bytes) > $max || !in_array($mime, $allowed, true)) {
            throw ValidationException::withMessages(['media' => 'Unsupported WhatsApp media type or size.']);
        }

        return [$bytes, $mime === 'application/ogg' ? 'audio/ogg' : $mime];
    }

    public function storeOutboundMedia(string $channelId, string $pdf, string $filename = 'invoice.pdf'): string
    {
        self::assertEnabled();
        $mediaId = 'rep'.Str::random(16);
        $base = $this->root($channelId).'/outbound/'.$mediaId;
        $this->disk()->put($base.'.pdf', $pdf);
        $this->disk()->put($base.'.json', json_encode([
            'mime' => 'application/pdf',
            'filename' => $filename,
            'size' => strlen($pdf),
            'created_at' => now('UTC')->toIso8601String(),
        ], JSON_THROW_ON_ERROR));

        return $mediaId;
    }

    /** @return array{0: string, 1: string, 2: string} */
    public function readAnyMedia(string $channelId, string $mediaId): array
    {
        self::assertEnabled();
        $root = $this->root($channelId);
        if (preg_match('/^rep[A-Za-z0-9]{16}$/D', $mediaId)) {
            $metaPath = $root.'/outbound/'.$mediaId.'.json';
            $binPath = $root.'/outbound/'.$mediaId.'.pdf';
            abort_unless($this->disk()->exists($binPath) && $this->disk()->exists($metaPath), 404);
            $meta = json_decode($this->disk()->get($metaPath), true, flags: JSON_THROW_ON_ERROR);

            return [$this->disk()->get($binPath), 'application/pdf', (string) ($meta['filename'] ?? 'invoice.pdf')];
        }
        if (preg_match('/^\d{1,40}$/D', $mediaId)) {
            $metaPath = $root.'/inbound/'.$mediaId.'.json';
            $binPath = $root.'/inbound/'.$mediaId.'.bin';
            abort_unless($this->disk()->exists($binPath) && $this->disk()->exists($metaPath), 404);
            $meta = json_decode($this->disk()->get($metaPath), true, flags: JSON_THROW_ON_ERROR);
            $mime = (string) ($meta['mime'] ?? 'application/octet-stream');
            $ext = $mime === 'image/png' ? 'png' : ($mime === 'image/jpeg' ? 'jpg' : 'bin');

            return [$this->disk()->get($binPath), $mime, 'inbound-'.$mediaId.'.'.$ext];
        }
        abort(404);
    }

    public function recordMessage(string $channelId, string $phone, array $entry): void
    {
        self::assertEnabled();
        $clean = $this->cleanPhone($phone);
        $path = $this->root($channelId).'/threads/'.$clean.'.json';
        $messages = $this->disk()->exists($path)
            ? (json_decode($this->disk()->get($path), true) ?: [])
            : [];
        $messages[] = $entry + [
            'phone' => $clean,
            'timestamp' => time(),
            'recorded_at' => now('UTC')->toIso8601String(),
        ];
        $this->disk()->put($path, json_encode($messages, JSON_THROW_ON_ERROR));
    }

    public function updateOutboundStatus(string $channelId, string $messageId, string $status): void
    {
        self::assertEnabled();
        $dir = $this->root($channelId).'/threads';
        if (!$this->disk()->exists($dir)) {
            return;
        }
        foreach ($this->disk()->files($dir) as $path) {
            if (!str_ends_with($path, '.json')) {
                continue;
            }
            $messages = json_decode($this->disk()->get($path), true) ?: [];
            $changed = false;
            foreach ($messages as &$m) {
                if (($m['direction'] ?? '') === 'out' && ($m['wamid'] ?? '') === $messageId) {
                    $m['status'] = $status;
                    $changed = true;
                }
            }
            unset($m);
            if ($changed) {
                $this->disk()->put($path, json_encode($messages, JSON_THROW_ON_ERROR));
            }
        }
    }

    /** @return array<string, list<array<string, mixed>>> */
    public function listThreads(string $channelId): array
    {
        self::assertEnabled();
        $dir = $this->root($channelId).'/threads';
        if (!$this->disk()->exists($dir)) {
            return [];
        }
        $threads = [];
        foreach ($this->disk()->files($dir) as $path) {
            if (!str_ends_with($path, '.json')) {
                continue;
            }
            $phone = basename($path, '.json');
            $messages = json_decode($this->disk()->get($path), true) ?: [];
            $threads[$phone] = $messages;
        }
        uasort($threads, fn (array $a, array $b) => (($b[count($b) - 1]['timestamp'] ?? 0) <=> ($a[count($a) - 1]['timestamp'] ?? 0)));

        return $threads;
    }

    public function findOutboundPhone(string $channelId, string $messageId): ?string
    {
        self::assertEnabled();
        foreach ($this->listThreads($channelId) as $phone => $messages) {
            foreach ($messages as $m) {
                if (($m['direction'] ?? '') === 'out' && ($m['wamid'] ?? '') === $messageId) {
                    return (string) $phone;
                }
            }
        }

        return null;
    }

    public function dispatchSignedWebhook(array $events, string $channelId): Response
    {
        self::assertEnabled();
        $secret = (string) config('industry_orders.app_secret');
        if ($secret === '') {
            throw ValidationException::withMessages(['replica' => 'Set AI_ORDER_APP_SECRET to sign replica webhook payloads.']);
        }
        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => ['metadata' => ['phone_number_id' => $channelId]] + $events,
                ]],
            ]],
        ];
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $sig = 'sha256='.hash_hmac('sha256', $body, $secret);
        $subRequest = Request::create(
            '/api/v1/orders/whatsapp/webhook',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $sig],
            $body,
        );

        return app(IndustryOrderWebhookController::class)->handle($subRequest, app(OrderChannels::class));
    }

    public function receiveCustomerMessage(string $channelId, string $rawPhone, string $kind, string $text, ?string $bytes = null, ?string $mime = null): array
    {
        self::assertEnabled();
        $phone = $this->cleanPhone($rawPhone);
        $wamid = 'wamid.replica.'.Str::uuid();
        $message = [
            'type' => $kind,
            'id' => $wamid,
            'timestamp' => time(),
            'from' => $phone,
        ];
        $mediaId = null;
        if ($kind === 'text') {
            $text = trim($text);
            if ($text === '') {
                throw ValidationException::withMessages(['text' => 'Enter the customer order text.']);
            }
            $message['text'] = ['body' => $text];
        } else {
            if ($bytes === null || $bytes === '' || $mime === null) {
                throw ValidationException::withMessages(['media' => 'Attach a JPEG/PNG image or supported audio file.']);
            }
            $mediaId = $this->nextNumericMediaId();
            $this->storeInboundMedia($channelId, $mediaId, $bytes, $mime);
            $message[$kind] = array_filter([
                'id' => $mediaId,
                'caption' => trim($text) !== '' ? trim($text) : null,
                'mime_type' => $mime,
            ]);
        }

        $response = $this->dispatchSignedWebhook(['messages' => [$message]], $channelId);
        abort_unless($response->getStatusCode() === 200, $response->getStatusCode(), 'Webhook rejected replica message.');

        $this->recordMessage($channelId, $phone, [
            'direction' => 'in',
            'wamid' => $wamid,
            'type' => $kind,
            'text' => $text,
            'media_id' => $mediaId,
            'mime' => $mime,
            'status' => 'received',
        ]);

        return ['wamid' => $wamid, 'phone' => $phone, 'media_id' => $mediaId];
    }

    public function simulateStatus(string $channelId, string $wamid, string $status): void
    {
        self::assertEnabled();
        abort_unless(in_array($status, ['sent', 'delivered', 'read', 'failed'], true), 422);
        $phone = $this->findOutboundPhone($channelId, $wamid);
        abort_unless($phone !== null, 404, 'Outbound message not found in replica.');
        $response = $this->dispatchSignedWebhook([
            'statuses' => [['id' => $wamid, 'recipient_id' => $phone, 'status' => $status]],
        ], $channelId);
        abort_unless($response->getStatusCode() === 200, $response->getStatusCode(), 'Webhook rejected status update.');
        $this->updateOutboundStatus($channelId, $wamid, $status);
    }
}
