<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ai;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Orders\BillReply;
use App\Ai\Orders\OrderChannels;
use App\Ai\Orders\OrderEngine;
use App\Ai\Orders\WhatsApp;
use App\Ai\Orders\WhatsAppReplicaStore;
use App\Ai\Services\AiPrincipalFactory;
use App\Models\Category;
use App\Models\Customer;
use App\Models\IndustryOrder;
use App\Models\Unit;
use App\Services\Commercial\CommercialPermission;
use App\Services\Platform\CompanyContextResolver;
use App\Services\Tax\Gstin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class IndustryOrderController
{
    public function __construct(private OrderEngine $engine, private CompanyContextResolver $resolver) {}

    private function actor(Request $request): AiPrincipal
    {
        $actor = (int) $request->user()->id;
        $context = $this->resolver->forActor(userId: $actor);

        return app(AiPrincipalFactory::class)->createForUser($actor, $context->companyId, $context->branchId, $context->financialYearId);
    }

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);
        $context = $this->resolver->forActor(userId: $actor->actorId);
        $archive = $request->boolean('archive');
        $query = $this->engine->inbox($actor);
        $closed = ['accepted', 'sent', 'delivered', 'read', 'dismissed'];
        $archive ? $query->whereIn('status', $closed) : $query->whereNotIn('status', $closed);
        $orders = $query->latest()->orderBy('id')->simplePaginate(10)->withQueryString();
        $customerIds = $orders->pluck('customer_id')->filter()->values();
        $customers = $customerIds->isNotEmpty()
            ? Customer::forCompany($context)->whereIn('id', $customerIds)->pluck('name', 'id')
            : collect();
        $allowed = app(CommercialPermission::class)->allowed(
            ['ai.action.approve', 'documents-dispatch', 'customers-add', 'products-add'],
            $context,
            $actor->actorId
        );
        $customerGroups = DB::table('customer_groups')
            ->where('company_id', $context->companyId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name']);
        $units = Unit::where('company_id', $context->companyId)
            ->where('is_active', true)
            ->orderBy('unit_code')
            ->get(['id', 'unit_code', 'unit_name']);
        $categories = Category::where('company_id', $context->companyId)
            ->orderBy('name')
            ->get(['id', 'name']);
        $taxCategories = DB::table('tax_categories')
            ->where('company_id', $context->companyId)
            ->orderBy('name')
            ->get(['id', 'name']);
        $states = array_values(array_diff_key(Gstin::$states, ['97' => 1]));
        $companyState = Gstin::$states[(string) \App\Models\Company::whereKey($context->companyId)->value('state_code')] ?? '';
        $replicaEnabled = WhatsAppReplicaStore::enabled();
        $autoSendEnabled = (bool) config('industry_orders.auto_send_on_approve');

        return response()->view('backend.ai.orders', compact(
            'actor', 'archive', 'orders', 'customers', 'allowed',
            'customerGroups', 'units', 'categories', 'taxCategories', 'states', 'companyState',
            'replicaEnabled', 'autoSendEnabled'
        ))->header('Cache-Control', 'no-store, private');
    }

    public function media(Request $request, string $id): Response
    {
        $order = $this->engine->inbox($this->actor($request))->whereIn('kind', ['image', 'audio'])->findOrFail($id);
        if ($order->customer_id) {
            $this->engine->verifyCustomer($order);
        }
        try {
            [$bytes, $mime] = app(WhatsApp::class)->media($order);
        } catch (\Throwable) {
            abort(422, 'The original attachment is unavailable.');
        }

        return response($bytes, 200, ['Content-Type' => $mime, 'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; media-src 'self'"]);
    }

    public function update(Request $request, string $id, string $operation): Response
    {
        $actor = $this->actor($request);
        $notice = match ($operation) {
            'read' => 'Compare the extracted items with the customer’s message.',
            'review' => 'Stock, credit and tax checked. Review the invoice before approval.',
            'edit' => 'Previous review cancelled. Check the updated order before approving.',
            'approve', 'reconcile' => 'Invoice posted. Review the PDF before sending.',
            'send' => 'WhatsApp accepted the PDF. See history for delivery status.',
            'dismiss' => 'Order dismissed without posting.',
            'customer_prepare' => 'New customer proposal staged for approval. Review details below and approve to continue.',
            'customer_approve' => 'Customer created and linked to this order. Click Read order with AI to continue.',
            'product_prepare' => 'New product proposal staged for approval. Review details below and approve to create it.',
            'product_approve' => 'Product created. Add opening stock (Purchase or Adjustment) if zero before checking stock, credit and GST.',
        };

        $noticeType = 'success';
        switch ($operation) {
            case 'read':
                $this->engine->read($actor, $id);
                break;
            case 'review':
                try {
                    $this->engine->review($actor, $id, $request->array('items'));
                } catch (ValidationException $e) {
                    $missing = $this->engine->recordMissingProducts($actor, $id, $request->array('items'));
                    if ($missing) {
                        $names = implode(', ', array_column($missing, 'product'));
                        return redirect()->route('ai.orders.index', ['page' => max(1, $request->integer('page'))])
                            ->with('order_notice', "Missing product(s) found: {$names}. Create each missing product below (approval required) or fix the name, then check stock, credit and GST.")
                            ->with('order_notice_type', 'warning');
                    }
                    throw $e;
                }
                break;
            case 'edit':
                $this->engine->edit($actor, $id, (string) $request->input('review_token'));
                break;
            case 'approve':
                $this->engine->approve($actor, $id, (string) $request->input('review_token'));
                $updated = IndustryOrder::find($id);
                if ($updated && $updated->status === 'accepted') {
                    $notice = 'Invoice posted and sales bill PDF automatically sent to WhatsApp (+'.$updated->sender.').';
                } elseif ($updated && $updated->last_error) {
                    $notice = 'Invoice posted, but automatic WhatsApp send did not complete: '.$updated->last_error;
                    $noticeType = 'warning';
                }
                break;
            case 'reconcile':
                $this->engine->reconcile($actor, $id);
                break;
            case 'send':
                app(BillReply::class)->send($actor, $id);
                break;
            case 'dismiss':
                $this->engine->dismiss($actor, $id);
                break;
            case 'customer_prepare':
                $this->engine->prepareCustomer($actor, $id, $request->all());
                break;
            case 'customer_approve':
                $this->engine->approveCustomer($actor, $id, (string) $request->input('proposal_id'));
                break;
            case 'product_prepare':
                $this->engine->prepareProduct($actor, $id, $request->all());
                break;
            case 'product_approve':
                $created = $this->engine->approveProduct($actor, $id, (string) $request->input('proposal_id'));
                $notice = "Product {$created['name']} ({$created['code']}) created with 0 stock. Receive stock via Purchase or Opening Stock Adjustment, then click Check stock, credit and GST.";
                $noticeType = 'warning';
                break;
        }

        return redirect()->route('ai.orders.index', ['page' => max(1, $request->integer('page'))])
            ->with('order_notice', $notice)
            ->with('order_notice_type', $noticeType);
    }

    public function replica(Request $request): Response
    {
        WhatsAppReplicaStore::assertEnabled();
        $actor = $this->actor($request);
        $this->engine->inbox($actor);
        $context = $this->resolver->forActor(userId: $actor->actorId);
        $channels = app(OrderChannels::class)->available($context);
        abort_unless($channels !== [], 403, 'No WhatsApp order channel mapped to this branch.');
        $channel = $channels[0];
        $threads = app(WhatsAppReplicaStore::class)->listThreads((string) $channel['channel_id']);
        $customers = Customer::forCompany($context)
            ->where('is_active', true)
            ->whereNotNull('wa_number')
            ->where('wa_number', '!=', '')
            ->orderBy('name')
            ->get(['id', 'name', 'wa_number']);

        return response()->view('backend.ai.orders_replica', compact('actor', 'channel', 'threads', 'customers'))
            ->header('Cache-Control', 'no-store, private');
    }

    public function replicaInbound(Request $request): Response
    {
        WhatsAppReplicaStore::assertEnabled();
        $actor = $this->actor($request);
        $this->engine->inbox($actor);
        $context = $this->resolver->forActor(userId: $actor->actorId);
        $channels = app(OrderChannels::class)->available($context);
        abort_unless($channels !== [], 403);
        $channelId = (string) $channels[0]['channel_id'];

        $validated = $request->validate([
            'sender_phone' => 'required|string|max:24',
            'kind' => 'required|in:text,image',
            'text' => 'nullable|string|max:4096',
            'media_file' => 'nullable|file|max:5120|mimes:jpg,jpeg,png',
        ]);

        $bytes = null;
        $mime = null;
        if ($validated['kind'] === 'image') {
            if (!$request->hasFile('media_file')) {
                throw ValidationException::withMessages(['media_file' => 'Attach a JPEG or PNG order image.']);
            }
            $file = $request->file('media_file');
            $bytes = file_get_contents($file->getRealPath()) ?: '';
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '';
            if (!in_array($mime, ['image/jpeg', 'image/png'], true)) {
                throw ValidationException::withMessages(['media_file' => 'Only JPEG or PNG images are supported.']);
            }
        }

        $result = app(WhatsAppReplicaStore::class)->receiveCustomerMessage(
            $channelId,
            $validated['sender_phone'],
            $validated['kind'],
            (string) ($validated['text'] ?? ''),
            $bytes,
            $mime,
        );

        return redirect()->route('ai.orders.replica')
            ->with('replica_notice', "Inbound WhatsApp {$validated['kind']} delivered through signed webhook from +{$result['phone']} (wamid: {$result['wamid']}).");
    }

    public function replicaStatus(Request $request): Response
    {
        WhatsAppReplicaStore::assertEnabled();
        $actor = $this->actor($request);
        $this->engine->inbox($actor);
        $context = $this->resolver->forActor(userId: $actor->actorId);
        $channels = app(OrderChannels::class)->available($context);
        abort_unless($channels !== [], 403);
        $channelId = (string) $channels[0]['channel_id'];

        $validated = $request->validate([
            'wamid' => 'required|string|max:120',
            'status' => 'required|in:sent,delivered,read,failed',
        ]);

        app(WhatsAppReplicaStore::class)->simulateStatus($channelId, $validated['wamid'], $validated['status']);

        return redirect()->route('ai.orders.replica')
            ->with('replica_notice', "Simulated WhatsApp status webhook: {$validated['status']} for {$validated['wamid']}.");
    }

    public function replicaMedia(Request $request, string $mediaId): Response
    {
        WhatsAppReplicaStore::assertEnabled();
        $actor = $this->actor($request);
        $this->engine->inbox($actor);
        $context = $this->resolver->forActor(userId: $actor->actorId);
        $channels = app(OrderChannels::class)->available($context);
        abort_unless($channels !== [], 403);
        $channelId = (string) $channels[0]['channel_id'];

        [$bytes, $mime, $filename] = app(WhatsAppReplicaStore::class)->readAnyMedia($channelId, $mediaId);

        return response($bytes, 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
