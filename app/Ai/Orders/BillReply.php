<?php

declare(strict_types=1);

namespace App\Ai\Orders;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Services\ActionSecurity;
use App\Models\IndustryOrder;
use App\Services\Commercial\CommercialPermission;
use App\Services\Documents\DocumentRenderingService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Validation\ValidationException;

final class BillReply
{
    public function __construct(
        private OrderEngine $engine,
        private DocumentRenderingService $documents,
        private WhatsApp $whatsapp,
    ) {}

    public function send(AiPrincipal $actor, string $id): void
    {
        $context = app(ActionSecurity::class)->context($actor);
        $order = $this->engine->inbox($actor)->where('status', 'posted')->findOrFail($id);
        $this->verify($order, $actor);
        $doc = $this->documents->dto('sale', $order->sale_id, $context);
        $profile = $this->documents->profile('sale', $context, null, 'a4');
        $pdf = Pdf::loadHTML($this->documents->html($doc, $profile))->setPaper('a4')->output();
        abort_unless(IndustryOrder::whereKey($id)->where('status', 'posted')
            ->update(['status' => 'uploading', 'sent_by' => $actor->actorId]) === 1, 409);

        try {
            $attachment = $this->whatsapp->upload($order, $pdf);
            $this->verify($this->engine->inbox($actor)->findOrFail($id), $actor);
        } catch (\Throwable) {
            IndustryOrder::whereKey($id)->where('status', 'uploading')->update(['status' => 'posted']);
            throw ValidationException::withMessages(['send' => 'Could not prepare the attachment. No message sent. Verify channel and customer settings.']);
        }

        // Claim before dispatch. A timeout after dispatch is ambiguous and must never cause a second send.
        abort_unless(IndustryOrder::whereKey($id)->where('status', 'uploading')->update(['status' => 'sending']) === 1, 409);
        try {
            $key = $this->whatsapp->send($order, $attachment, $doc['number']);
            $order->update(['reply_key' => $key, 'status' => 'accepted']);
        } catch (\Throwable) {
            IndustryOrder::whereKey($id)->where('status', 'sending')->update(['status' => 'unknown']);
            throw ValidationException::withMessages(['send' => 'Delivery unknown. Verify in WhatsApp before taking further action.']);
        }
    }

    private function verify(IndustryOrder $order, AiPrincipal $actor): void
    {
        abort_unless(config('commercial.enabled') && config('compliance.enabled'), 403);
        $this->engine->verifyCustomer($order);
        $context = app(ActionSecurity::class)->context($actor);
        app(CommercialPermission::class)->assert('documents-dispatch', $context, $actor->actorId);
        $sale = $this->documents->source('sale', $order->sale_id, $context);
        abort_if($sale->reversed_at || (int) $sale->customer_id !== (int) $order->customer_id
            || (int) $sale->financial_year_id !== $context->financialYearId, 403);
        if ($order->received_at <= time() - 86400) {
            throw ValidationException::withMessages(['send' => 'The 24-hour WhatsApp reply window has closed.']);
        }
    }
}
