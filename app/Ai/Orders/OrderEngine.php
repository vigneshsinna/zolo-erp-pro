<?php

declare(strict_types=1);

namespace App\Ai\Orders;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Services\ActionApprovalService;
use App\Ai\Services\ActionProposalService;
use App\Ai\Services\ActionSecurity;
use App\Ai\Services\AiFeatureGate;
use App\Ai\Services\ApprovedActionExecutor;
use App\Ai\Services\CanonicalActionPayload;
use App\Ai\Services\PrepareOperationGuard;
use App\Models\Company;
use App\Models\Customer;
use App\Models\IndustryOrder;
use App\Services\Commercial\CommercialPermission;
use App\Services\Commercial\CreditControlService;
use App\Services\ERP\CompanyWriteGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class OrderEngine
{
    public const ACTION = 'sales_invoice.create.v1';

    public function __construct(
        private OrderChannels $channels,
        private ActionSecurity $security,
        private AiFeatureGate $gate,
    ) {}

    public function inbox(AiPrincipal $actor): Builder
    {
        $context = $this->security->context($actor);
        $channels = $this->channels->available($context);
        abort_unless($channels && !$this->gate->isReadOnly($context->companyId), 403);
        $this->security->definition(self::ACTION, $actor);
        abort_unless($actor->hasTool('inventory.stock_summary.v1') && $actor->hasTool('receivables.outstanding.v1')
            && $actor->hasTool(self::ACTION), 403);
        $required = ['sales-index', 'sales-add', 'ai.use'];
        abort_if(array_diff($required, app(CommercialPermission::class)->allowed($required, $context, $actor->actorId)), 403);
        foreach ($channels as $channel) {
            app(CompanyWriteGuard::class)->warehouse($channel['warehouse_id'], $context, $actor->actorId);
        }

        return IndustryOrder::where(function ($q) use ($channels) {
            foreach ($channels as $channel) $q->orWhere($channel);
        })->where(fn ($q) => $q->whereNull('sale_id')->orWhere('financial_year_id', $actor->financialYearId));
    }

    public function verifyCustomer(IndustryOrder $order): Customer
    {
        if (!$order->customer_id) {
            abort(403, 'Create or link the customer before reading, billing, or dispatching this order.');
        }
        $customer = $this->channels->customer($order->company_id, $order->sender);
        abort_unless($customer && (int) $customer->id === (int) $order->customer_id, 403, 'WhatsApp customer mapping changed.');

        return $customer;
    }

    public function prepareCustomer(AiPrincipal $actor, string $id, array $input): array
    {
        $context = $this->security->context($actor);
        $this->security->definition('setup.customer.create.v1', $actor);
        abort_unless($actor->hasTool('setup.customer.create.v1'), 403);

        return DB::transaction(function () use ($actor, $context, $id, $input) {
            $order = $this->inbox($actor)->lockForUpdate()->findOrFail($id);
            abort_unless($order->status === 'needs_customer' && $order->customer_id === null, 409);

            $raw = [
                'name' => trim((string) ($input['name'] ?? '')),
                'phone_number' => trim((string) ($input['phone_number'] ?? '+'.$order->sender)),
                'wa_number' => '+'.$order->sender,
                'email' => trim((string) ($input['email'] ?? '')),
                'customer_group_id' => !empty($input['customer_group_id']) ? (int) $input['customer_group_id'] : null,
                'address' => trim((string) ($input['address'] ?? '')),
                'city' => trim((string) ($input['city'] ?? '')),
                'state' => trim((string) ($input['state'] ?? '')),
                'postal_code' => trim((string) ($input['postal_code'] ?? '')),
                'country' => trim((string) ($input['country'] ?? 'India')) ?: 'India',
                'gst_registration_type' => ($input['gst_registration_type'] ?? 'unregistered') === 'registered' ? 'registered' : 'unregistered',
                'tax_no' => strtoupper(trim((string) ($input['tax_no'] ?? ''))),
                'credit_limit' => isset($input['credit_limit']) && $input['credit_limit'] !== '' ? (string) $input['credit_limit'] : '0',
                'credit_days' => isset($input['credit_days']) && $input['credit_days'] !== '' ? (int) $input['credit_days'] : 0,
            ];
            if ($raw['gst_registration_type'] === 'unregistered') {
                $raw['tax_no'] = '';
            }
            $rules = [
                'name' => 'required|string|max:255',
                'customer_group_id' => 'required|integer|min:1',
                'phone_number' => ['required', 'string', 'regex:'.\App\Support\CustomerProfileValidator::PHONE_REGEX],
                'wa_number' => ['required', 'string', 'regex:'.\App\Support\CustomerProfileValidator::PHONE_REGEX],
                'email' => 'required|email|max:100',
                'address' => 'required|string|max:255',
                'city' => 'required|string|max:100',
                'state' => 'required|string|max:100',
                'postal_code' => 'required|string|max:30',
                'country' => 'required|string|max:100',
                'gst_registration_type' => 'required|in:registered,unregistered',
                'tax_no' => $raw['gst_registration_type'] === 'registered' ? 'required|string|size:15' : 'nullable|string',
                'credit_limit' => 'required|numeric|min:0',
                'credit_days' => 'required|integer|min:0|max:3650',
            ];
            $slots = validator($raw, $rules, \App\Support\CustomerProfileValidator::messages())->validate();
            if ($slots['gst_registration_type'] === 'unregistered') {
                unset($slots['tax_no']);
            }
            if (!DB::table('customer_groups')->where('company_id', $context->companyId)->where('id', $slots['customer_group_id'])->exists()) {
                throw ValidationException::withMessages(['customer_group_id' => 'Select a valid customer group for this company.']);
            }

            $proposal = app(ActionProposalService::class)->create($actor, 'setup.customer.create.v1', $slots, sourceChannel: 'industry_order');
            $previewPayload = json_decode((string) ($proposal['preview_json'] ?? '{}'), true) ?: $slots;
            $meta = (array) ($order->missing_masters ?? []);
            $meta['type'] = 'customer';
            $meta['proposal'] = [
                'id' => $proposal['id'],
                'action_key' => 'setup.customer.create.v1',
                'preview' => $previewPayload,
            ];
            $order->update(['master_proposal_id' => $proposal['id'], 'missing_masters' => $meta]);

            return $proposal;
        });
    }

    public function approveCustomer(AiPrincipal $actor, string $id, string $proposalId): void
    {
        abort_unless(config('ai_actions.execution_enabled'), 403);
        $order = $this->inbox($actor)->findOrFail($id);
        abort_unless($order->status === 'needs_customer' && $order->master_proposal_id === $proposalId, 409);

        app(ActionApprovalService::class)->approve($actor, $proposalId, 1, true);
        app(ApprovedActionExecutor::class)->execute($actor, $proposalId, 1);

        $execution = DB::table('ai_action_executions')
            ->where('company_id', $actor->companyId)
            ->where('proposal_id', $proposalId)
            ->where('status', 'completed')
            ->where('erp_resource_type', 'customer')
            ->first();
        if (!$execution) {
            throw ValidationException::withMessages(['order' => 'Customer creation could not be confirmed. Check Action Review Center.']);
        }
        $customerId = (int) $execution->erp_resource_id;
        $verified = $this->channels->customer($actor->companyId, $order->sender);
        if (!$verified || (int) $verified->id !== $customerId) {
            throw ValidationException::withMessages(['order' => 'Created customer WhatsApp number did not match this sender.']);
        }

        IndustryOrder::whereKey($id)->where('status', 'needs_customer')->update([
            'customer_id' => $customerId,
            'status' => 'new',
            'master_proposal_id' => null,
            'missing_masters' => null,
            'last_error' => null,
        ]);
    }

    public function prepareProduct(AiPrincipal $actor, string $id, array $input): array
    {
        $context = $this->security->context($actor);
        $this->security->definition('setup.product.create.v1', $actor);
        abort_unless($actor->hasTool('setup.product.create.v1'), 403);

        return DB::transaction(function () use ($actor, $context, $id, $input) {
            $order = $this->inbox($actor)->lockForUpdate()->findOrFail($id);
            $this->verifyCustomer($order);
            abort_unless($order->status === 'extracted', 409);

            $raw = [
                'name' => trim((string) ($input['name'] ?? '')),
                'code' => strtoupper(trim((string) ($input['code'] ?? ''))),
                'type' => 'standard',
                'unit_id' => !empty($input['unit_id']) ? (int) $input['unit_id'] : null,
                'category_id' => !empty($input['category_id']) ? (int) $input['category_id'] : null,
                'cost' => isset($input['cost']) && $input['cost'] !== '' ? (string) $input['cost'] : '0',
                'price' => isset($input['price']) && $input['price'] !== '' ? (string) $input['price'] : '',
                'tax_category_id' => !empty($input['tax_category_id']) ? (int) $input['tax_category_id'] : null,
                'hsn_code' => trim((string) ($input['hsn_code'] ?? '')),
            ];
            $slots = validator($raw, [
                'name' => 'required|string|max:255',
                'code' => 'nullable|string|max:100',
                'type' => 'required|in:standard',
                'unit_id' => 'required|integer|min:1',
                'category_id' => 'required|integer|min:1',
                'cost' => 'required|numeric|min:0',
                'price' => 'required|numeric|gt:0',
                'tax_category_id' => 'required|integer|min:1',
                'hsn_code' => ['required', 'regex:/^[0-9]{4}(?:[0-9]{2})?(?:[0-9]{2})?$/'],
            ], [
                'price.gt' => 'Enter a selling price greater than zero.',
                'hsn_code.regex' => 'Enter a 4, 6, or 8 digit HSN code.',
            ])->validate();
            if ($slots['code'] === '') {
                unset($slots['code']);
            }
            $slots['purchase_unit_id'] = $slots['unit_id'];

            $proposal = app(ActionProposalService::class)->create($actor, 'setup.product.create.v1', $slots, sourceChannel: 'industry_order');
            $previewPayload = json_decode((string) ($proposal['preview_json'] ?? '{}'), true) ?: $slots;
            $meta = (array) ($order->missing_masters ?? []);
            $meta['type'] = 'product';
            $meta['proposal'] = [
                'id' => $proposal['id'],
                'action_key' => 'setup.product.create.v1',
                'line_index' => isset($input['line_index']) ? (int) $input['line_index'] : null,
                'preview' => $previewPayload,
            ];
            $order->update(['master_proposal_id' => $proposal['id'], 'missing_masters' => $meta]);

            return $proposal;
        });
    }

    public function approveProduct(AiPrincipal $actor, string $id, string $proposalId): array
    {
        abort_unless(config('ai_actions.execution_enabled'), 403);
        $order = $this->inbox($actor)->findOrFail($id);
        $this->verifyCustomer($order);
        abort_unless($order->status === 'extracted' && $order->master_proposal_id === $proposalId, 409);

        app(ActionApprovalService::class)->approve($actor, $proposalId, 1, true);
        app(ApprovedActionExecutor::class)->execute($actor, $proposalId, 1);

        $execution = DB::table('ai_action_executions')
            ->where('company_id', $actor->companyId)
            ->where('proposal_id', $proposalId)
            ->where('status', 'completed')
            ->where('erp_resource_type', 'product')
            ->first();
        if (!$execution) {
            throw ValidationException::withMessages(['order' => 'Product creation could not be confirmed. Check Action Review Center.']);
        }
        $details = json_decode((string) $execution->result_json, true)['details'] ?? [];
        $createdName = (string) ($details['name'] ?? '');
        $createdCode = (string) ($details['code'] ?? '');

        $meta = (array) ($order->missing_masters ?? []);
        $targetLineIndex = $meta['proposal']['line_index'] ?? null;
        $remaining = array_values(array_filter(
            (array) ($meta['missing'] ?? []),
            fn (array $m) => !(($targetLineIndex !== null && (int) ($m['line_index'] ?? -1) === (int) $targetLineIndex)
                || mb_strtolower(trim((string) ($m['product'] ?? ''))) === mb_strtolower(trim($createdName)))
        ));
        $meta['missing'] = $remaining;
        unset($meta['proposal']);
        $meta['created_products'][] = [
            'id' => (int) $execution->erp_resource_id,
            'name' => $createdName,
            'code' => $createdCode,
        ];
        if (!$remaining) {
            $meta['type'] = 'product_resolved';
        }
        $order->update(['master_proposal_id' => null, 'missing_masters' => $meta]);

        return ['id' => (int) $execution->erp_resource_id, 'name' => $createdName, 'code' => $createdCode];
    }

    public function recordMissingProducts(AiPrincipal $actor, string $id, array $input): ?array
    {
        $order = $this->inbox($actor)->findOrFail($id);
        if ($order->status !== 'extracted' || !$order->customer_id) {
            return null;
        }
        $lines = OrderReader::lines($input);
        $skill = $this->skill($order);
        if (!method_exists($skill, 'findMissingProducts')) {
            return null;
        }
        $context = $this->security->context($actor);
        $missing = $skill->findMissingProducts($lines, $context, (int) $order->customer_id);
        if (!$missing) {
            return null;
        }
        $meta = (array) ($order->missing_masters ?? []);
        $order->update([
            'master_proposal_id' => null,
            'missing_masters' => [
                'type' => 'product',
                'lines' => $lines,
                'missing' => $missing,
                'created_products' => $meta['created_products'] ?? [],
            ],
        ]);

        return $missing;
    }

    private function skill(IndustryOrder $order): IndustryOrderSkill
    {
        return app(config('industry_orders.skills.'.$order->skill));
    }

    public function read(AiPrincipal $actor, string $id): void
    {
        $order = $this->inbox($actor)->findOrFail($id);
        $this->verifyCustomer($order);
        abort_unless($this->gate->isMultimodalEnabledForCompany($actor->companyId), 403);
        $claim = IndustryOrder::whereKey($id)->where(function ($q) {
            $q->where('status', 'new')->orWhere(fn ($q) => $q->where('status', 'reading')->where('updated_at', '<', now()->subMinutes(10)));
        });
        $token = (string) Str::uuid();
        abort_unless($claim->update(['status' => 'reading', 'review_token' => $token]) === 1, 409);
        try {
            $data = app(OrderReader::class)->extract($order, $actor, $this->skill($order));
            $order->extraction = $data;
        } catch (\Throwable $e) {
            IndustryOrder::whereKey($id)->where('review_token', $token)->update(['status' => 'new', 'review_token' => null]);
            if ($e instanceof ValidationException) throw $e;
            throw ValidationException::withMessages(['order' => 'Unable to read this order. Check media, AI limits and provider settings before trying again.']);
        }
        abort_unless(IndustryOrder::whereKey($id)->where('review_token', $token)->update([
            'extraction' => $order->getAttributes()['extraction'], 'status' => 'extracted', 'review_token' => null,
        ]) === 1, 409);
    }

    public function review(AiPrincipal $actor, string $id, array $input): void
    {
        DB::transaction(function () use ($actor, $id, $input) {
            $order = $this->inbox($actor)->lockForUpdate()->findOrFail($id);
            abort_unless($order->status === 'extracted', 409);
            $lines = OrderReader::lines($input);
            abort_unless(count($lines) === count($order->extraction['items']), 422);
            $review = $this->calculate($actor, $order, $lines);
            $order->update([
                'review' => $review, 'status' => 'reviewed', 'review_token' => (string) Str::uuid(),
                'reviewer_id' => $actor->actorId, 'financial_year_id' => $actor->financialYearId,
                'missing_masters' => null, 'master_proposal_id' => null, 'last_error' => null,
            ]);
        });
    }

    public function edit(AiPrincipal $actor, string $id, string $token): void
    {
        abort_unless($this->inbox($actor)->whereKey($id)->where('status', 'reviewed')
            ->where('review_token', $token)->update(['status' => 'extracted', 'review_token' => null]) === 1, 409);
    }

    private function calculate(AiPrincipal $actor, IndustryOrder $order, array $lines): array
    {
        if (!config('commercial.enabled') || !config('compliance.enabled')) {
            throw ValidationException::withMessages(['gst' => 'Enable commercial posting and GST before preparing a sales invoice.']);
        }
        $actor = app(PrepareOperationGuard::class)->assertAllowed($actor, self::ACTION, 'internal');
        $context = $this->security->context($actor);
        $customer = $this->verifyCustomer($order);
        $company = Company::findOrFail($context->companyId);
        $date = now($company->timezone)->toDateString();
        [$items, $stock] = $this->skill($order)->resolve($lines, $context, $actor, $customer->id, $order->warehouse_id, $date);
        $slots = ['customer_id' => $customer->id, 'warehouse_id' => $order->warehouse_id, 'date' => $date, 'items' => $items];
        if ($customer->credit_days > 0) $slots['due_date'] = now($company->timezone)->addDays((int) $customer->credit_days)->toDateString();

        $definition = $this->security->definition(self::ACTION, $actor);
        $result = app($definition->previewAdapterClass)->preview($definition, $this->security->validate($definition, $slots), $context);
        $credit = app(CreditControlService::class);
        $summary = $credit->summary($customer, $context, $date);
        $total = $result->payload['expected_totals']['grand_total'];
        $credit->validate($customer, ['grand_total' => $total, 'paid_amount' => 0, 'sale_status' => 1], $context, $actor->actorId, $date);

        return [
            'lines' => $lines, 'slots' => $slots, 'stock' => $stock, 'credit' => $summary,
            'preview' => $result->preview, 'source' => $result->sourceStateHash,
            'payload' => CanonicalActionPayload::hash($result->payload),
        ];
    }

    public function approve(AiPrincipal $actor, string $id, string $token): void
    {
        abort_unless(config('ai_actions.execution_enabled'), 403);
        // Claim the order and seal this exact review. The ERP owns its posting transaction.
        $proposalId = DB::transaction(function () use ($actor, $id, $token) {
            $order = $this->inbox($actor)->lockForUpdate()->findOrFail($id);
            abort_unless($order->status === 'reviewed' && $order->review_token === $token
                && (int) $order->reviewer_id === $actor->actorId && (int) $order->financial_year_id === $actor->financialYearId, 409);
            $stale = fn () => throw ValidationException::withMessages(['order' => 'The review expired or ERP data changed. Check the order again.']);
            if ($order->updated_at->copy()->addMinutes((int) config('ai_actions.proposal_ttl_minutes', 30))->isPast()) $stale();
            $prior = $order->review;
            $fresh = $this->calculate($actor, $order, $prior['lines']);
            if (json_encode($prior, JSON_THROW_ON_ERROR) !== json_encode($fresh, JSON_THROW_ON_ERROR)) $stale();

            $proposal = app(ActionProposalService::class)->create($actor, self::ACTION, $fresh['slots'], sourceChannel: 'industry_order');
            if ($proposal['payload_hash'] !== $prior['payload'] || $proposal['source_state_hash'] !== $prior['source']) $stale();
            app(ActionApprovalService::class)->approve($actor, $proposal['id'], 1, true);
            $order->update(['status' => 'posting', 'proposal_id' => $proposal['id'], 'review_token' => null]);

            return $proposal['id'];
        });
        try {
            app(ApprovedActionExecutor::class)->execute($actor, $proposalId, 1);
        } catch (\Throwable $error) {
            report($error);
            throw ValidationException::withMessages(['order' => 'Posting could not be confirmed. Check the receipt before taking further action.']);
        }
        $this->reconcile($actor, $id);
        if (config('industry_orders.auto_send_on_approve')) {
            try {
                app(BillReply::class)->send($actor, $id);
                IndustryOrder::whereKey($id)->update(['last_error' => null]);
            } catch (\Throwable $sendError) {
                $message = $sendError instanceof ValidationException
                    ? collect($sendError->errors())->flatten()->first()
                    : 'WhatsApp dispatch could not be completed automatically. Use Send PDF after verifying.';
                IndustryOrder::whereKey($id)->update(['last_error' => (string) $message]);
            }
        }
    }

    /** Recover only a completed receipt. Never rerun a financial command after an unknown result. */
    public function reconcile(AiPrincipal $actor, string $id): void
    {
        $order = $this->inbox($actor)->where('status', 'posting')->where('financial_year_id', $actor->financialYearId)->findOrFail($id);
        $execution = DB::table('ai_action_executions')->where('company_id', $actor->companyId)
            ->where('proposal_id', $order->proposal_id)->where('status', 'completed')->where('erp_resource_type', 'sale')->first();
        if (!$execution) {
            throw ValidationException::withMessages(['order' => 'No completed sale receipt. Check the action review center. Do not bill again.']);
        }
        $context = $this->security->context($actor);
        $sale = \App\Models\Sale::visibleIn($context)->where('customer_id', $order->customer_id)
            ->where('branch_id', $actor->branchId)->where('financial_year_id', $actor->financialYearId)
            ->where('warehouse_id', $order->warehouse_id)->whereNotNull('posted_at')->whereNull('reversed_at')
            ->findOrFail($execution->erp_resource_id);
        IndustryOrder::whereKey($id)->where('status', 'posting')->update(['status' => 'posted', 'sale_id' => $sale->id]);
    }

    public function dismiss(AiPrincipal $actor, string $id): void
    {
        abort_unless($this->inbox($actor)->whereKey($id)->whereIn('status', ['needs_customer', 'new', 'extracted', 'reviewed'])
            ->update(['status' => 'dismissed', 'review_token' => null, 'master_proposal_id' => null, 'reviewer_id' => $actor->actorId]) === 1, 409);
    }
}
