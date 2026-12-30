<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Ai\Orders\OrderChannels;
use App\Models\IndustryOrder;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class IndustryOrderWebhookController
{
    public function verify(Request $request): Response
    {
        $token = (string) config('industry_orders.verify_token');
        abort_unless(config('industry_orders.enabled') && $token !== ''
            && $request->query('hub_mode') === 'subscribe'
            && hash_equals($token, (string) $request->query('hub_verify_token')), 403);

        return response((string) $request->query('hub_challenge'), 200, ['Content-Type' => 'text/plain']);
    }

    public function handle(Request $request, OrderChannels $channels): Response
    {
        $secret = (string) config('industry_orders.app_secret');
        abort_unless(config('industry_orders.enabled') && $secret !== '' && hash_equals(
            'sha256='.hash_hmac('sha256', $request->getContent(), $secret),
            (string) $request->header('X-Hub-Signature-256')
        ), 403);

        $body = $request->json()->all();
        abort_unless(($body['object'] ?? null) === 'whatsapp_business_account', 422);
        foreach (data_get($body, 'entry.*.changes.*', []) as $change) {
            if (($change['field'] ?? null) !== 'messages') continue;
            $value = $change['value'] ?? [];
            $channel = $channels->channel((string) data_get($value, 'metadata.phone_number_id'));
            if (!$channel) continue;

            foreach ($value['messages'] ?? [] as $message) {
                $kind = $message['type'] ?? '';
                $id = $message['id'] ?? '';
                $sender = (string) ($message['from'] ?? '');
                $time = (int) ($message['timestamp'] ?? 0);
                if (!in_array($kind, ['text', 'image', 'audio'], true) || !$id
                    || $time <= time() - 86400 || $time > time() + 60) continue;

                $matches = $channels->customerMatches($channel['company_id'], $sender);
                $customer = $matches->count() === 1 ? $matches->first() : null;
                if (!$customer && !config('industry_orders.allow_unknown_customers')) continue;
                $part = $message[$kind] ?? [];
                $text = trim((string) ($kind === 'text' ? ($part['body'] ?? '') : ($part['caption'] ?? '')));
                $media = (string) ($part['id'] ?? '');
                if (mb_strlen($text) > 4096 || ($kind === 'text' ? $text === '' : !preg_match('/^\d{1,40}$/D', $media))) continue;

                // Persist once. Model calls and financial actions require a staff session.
                $extra = $customer
                    ? ['customer_id' => $customer->id]
                    : [
                        'customer_id' => null,
                        'status' => 'needs_customer',
                        'missing_masters' => [
                            'type' => 'customer',
                            'reason' => $matches->count() > 1 ? 'ambiguous_customer' : 'missing_customer',
                        ],
                    ];
                IndustryOrder::firstOrCreate(['message_key' => hash('sha256', $channel['channel_id'].'/'.$id)], $channel + $extra + [
                    'sender' => $sender, 'received_at' => $time,
                    'kind' => $kind, 'message' => ['text' => $text, 'media' => $media],
                ]);
            }
            foreach ($value['statuses'] ?? [] as $event) {
                $states = [
                    'delivered' => ['accepted', 'sent'],
                    'read' => ['accepted', 'sent', 'delivered'],
                    'sent' => ['accepted'],
                    'failed' => ['accepted', 'sent'],
                ];
                $status = $event['status'] ?? '';
                if (!isset($states[$status]) || empty($event['id'])) continue;
                $order = IndustryOrder::where($channel)->where('reply_key', hash('sha256', $event['id']))->first();
                if ($order && $order->sender === ($event['recipient_id'] ?? '')) {
                    IndustryOrder::whereKey($order->id)->whereIn('status', $states[$status])->update(['status' => $status]);
                }
            }
        }

        return response()->json(['ok' => true]);
    }
}
