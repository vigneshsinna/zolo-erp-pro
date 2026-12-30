<?php

declare(strict_types=1);

namespace App\Ai\Orders;

use App\Models\IndustryOrder;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class WhatsApp
{
    private function isReplica(): bool
    {
        return WhatsAppReplicaStore::enabled();
    }

    private function client(): PendingRequest
    {
        $token = config('industry_orders.access_token');
        if (!$token) throw ValidationException::withMessages(['channel' => 'Configure the WhatsApp business token.']);

        return Http::withToken($token)->withoutRedirecting()->connectTimeout(5)->timeout(25);
    }

    private function url(string $path): string
    {
        return 'https://graph.facebook.com/'.config('industry_orders.version').'/'.$path;
    }

    public function media(IndustryOrder $order): array
    {
        if ($this->isReplica()) {
            return app(WhatsAppReplicaStore::class)->readInboundMedia(
                (string) $order->channel_id,
                (string) ($order->message['media'] ?? ''),
                (string) $order->kind,
            );
        }

        $max = 5 * 1024 * 1024;
        $meta = $this->client()->get($this->url($order->message['media']), ['phone_number_id' => $order->channel_id])
            ->throw()->json();
        $url = $meta['url'] ?? '';
        if (!preg_match('~^https://lookaside\.fbsbx\.com/~i', $url)
            || ($meta['file_size'] ?? PHP_INT_MAX) > $max) {
            throw ValidationException::withMessages(['media' => 'Unsupported media URL or file over 5 MB.']);
        }
        $stream = $this->client()->withOptions(['stream' => true])->get($url)->throw()->toPsrResponse()->getBody();
        $bytes = \GuzzleHttp\Psr7\Utils::copyToString($stream, $max + 1);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $allowed = $order->kind === 'image' ? ['image/jpeg', 'image/png'] : ['audio/ogg', 'application/ogg', 'audio/mpeg', 'audio/wav', 'audio/x-wav'];
        if (!$bytes || strlen($bytes) > $max || !in_array($mime, $allowed, true)) {
            throw ValidationException::withMessages(['media' => 'Unsupported WhatsApp media type or size.']);
        }

        return [$bytes, $mime === 'application/ogg' ? 'audio/ogg' : $mime];
    }

    public function upload(IndustryOrder $order, string $pdf): string
    {
        if ($this->isReplica()) {
            return app(WhatsAppReplicaStore::class)->storeOutboundMedia((string) $order->channel_id, $pdf, 'invoice.pdf');
        }

        $response = $this->client()->attach('file', $pdf, 'invoice.pdf', ['Content-Type' => 'application/pdf'])
            ->post($this->url($order->channel_id.'/media'), ['messaging_product' => 'whatsapp', 'type' => 'application/pdf']);
        $id = $response->json('id');
        if (!$response->successful() || !is_string($id) || !$id) throw new \RuntimeException('Upload failed.');

        return $id;
    }

    public function send(IndustryOrder $order, string $attachment, string $number): string
    {
        $filename = 'invoice-'.preg_replace('/[^\w-]/', '-', $number).'.pdf';
        $caption = "Thank you for your order. Your sales invoice {$number} is attached.";
        if ($this->isReplica()) {
            $wamid = 'wamid.reply.'.Str::uuid();
            app(WhatsAppReplicaStore::class)->recordMessage((string) $order->channel_id, (string) $order->sender, [
                'direction' => 'out',
                'wamid' => $wamid,
                'type' => 'document',
                'media_id' => $attachment,
                'filename' => $filename,
                'caption' => $caption,
                'invoice_no' => $number,
                'sale_id' => $order->sale_id,
                'status' => 'accepted',
            ]);

            return hash('sha256', $wamid);
        }

        $response = $this->client()->post($this->url($order->channel_id.'/messages'), [
            'messaging_product' => 'whatsapp', 'to' => $order->sender, 'type' => 'document',
            'document' => ['id' => $attachment, 'filename' => $filename, 'caption' => $caption],
        ]);
        $id = $response->json('messages.0.id');
        if (!$response->successful() || !is_string($id) || !$id) throw new \RuntimeException('Message status unknown.');

        return hash('sha256', $id);
    }
}
