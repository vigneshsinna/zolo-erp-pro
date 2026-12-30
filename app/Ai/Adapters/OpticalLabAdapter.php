<?php

declare(strict_types=1);

namespace App\Ai\Adapters;

use App\Ai\Contracts\ActionCommandAdapterInterface;
use App\Ai\Contracts\ActionInputSchemaInterface;
use App\Ai\Contracts\ActionPreviewAdapterInterface;
use App\Ai\DTOs\ActionDefinition;
use App\Ai\DTOs\ActionExecutionReceipt;
use App\Ai\DTOs\ActionPreviewResult;
use App\Ai\Knowledge\IndustryContextResolver;
use App\Ai\Security\BootstrapSetupPrincipal;
use App\Ai\Services\CanonicalActionPayload;
use App\Models\Customer;
use App\Models\Warehouse;
use App\Services\ERP\CompanyWriteGuard;
use App\Services\Optical\OpticalRxJobService;
use App\Services\Optical\OpticalSpecNormalizer;
use App\Services\Platform\CompanyContext;
use App\Services\Platform\CompanyContextResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** One approved order creates a recoverable batch of independent, verified Rx jobs. */
final class OpticalLabAdapter implements ActionInputSchemaInterface, ActionPreviewAdapterInterface, ActionCommandAdapterInterface
{
    public const KEY = 'optical.rx_batch.create.v1';

    public function rules(): array
    {
        return [
            'customer_id' => ['required', 'integer', 'min:1'],
            'warehouse_id' => ['required', 'integer', 'min:1'],
            'date' => ['required', 'date_format:Y-m-d'],
            'route' => ['required', 'in:'.implode(',', OpticalRxJobService::ROUTES)],
            'reference' => ['nullable', 'string', 'max:60'],
            'eyes' => ['required', 'array:RE,LE', 'min:1'],
            'eyes.*' => ['required', 'array:product_id,lens_family,coating,sph,cyl,axis,addition,dia,base_curve,qty'],
            'eyes.*.product_id' => ['sometimes', 'integer', 'min:1'],
            'eyes.*.lens_family' => ['required', 'string', 'max:100'],
            'eyes.*.coating' => ['required', 'string', 'max:80'],
            'eyes.*.qty' => ['required', 'integer', 'min:1', 'max:9999'],
            'eyes.*.sph' => ['required', 'numeric'],
            'eyes.*.cyl' => ['required', 'numeric'],
            'eyes.*.axis' => ['nullable', 'integer', 'between:0,180'],
            'eyes.*.addition' => ['nullable', 'numeric'],
            'eyes.*.dia' => ['nullable', 'numeric'],
            'eyes.*.base_curve' => ['nullable', 'numeric'],
        ];
    }

    public function preview(ActionDefinition $definition, array $slots, CompanyContext|BootstrapSetupPrincipal $context): ActionPreviewResult
    {
        abort_unless($context instanceof CompanyContext && config('ai_business_knowledge.opticals_enabled')
            && app(IndustryContextResolver::class)->hasLabCapability($context), 403);
        app(CompanyContextResolver::class)->assertPostingDate($context, $slots['date']);
        $customer = Customer::where('company_id', $context->companyId)->where('is_active', true)->findOrFail($slots['customer_id']);
        $warehouse = Warehouse::where('company_id', $context->companyId)->where('branch_id', $context->branchId)
            ->where('is_active', true)->where('is_quarantine', false)->whereNull('external_job_order_id')->findOrFail($slots['warehouse_id']);
        $items = [];
        foreach (['RE', 'LE'] as $eye) {
            if (!isset($slots['eyes'][$eye])) continue;
            $line = $slots['eyes'][$eye];
            $spec = OpticalSpecNormalizer::normalizeSpec(['lr' => $eye[0], 'lens_form' => 'custom_rx'] + $line, true)['canonical'];
            if (!$spec['lens_family'] || !$spec['coating'] || ($spec['axis'] !== null && $spec['cyl'] === '0.00')) {
                throw ValidationException::withMessages(['eyes' => 'Check lens family, finish and axis.']);
            }
            $item = ['eye' => $eye, 'qty' => $line['qty'], 'spec' => $spec];
            if (isset($line['product_id'])) {
                $item['product'] = app(\App\Ai\Skills\OpticalBaseProducts::class)->verified($context, $eye, $line);
            }
            $items[] = $item;
        }
        $preview = [
            'route' => $slots['route'], 'reference' => $slots['reference'] ?? null, 'date' => $slots['date'],
            'customer_name' => $customer->name, 'warehouse' => ['name' => $warehouse->name], 'items' => $items,
        ];
        return new ActionPreviewResult($slots, $preview, CanonicalActionPayload::hash([$slots, $preview]));
    }

    public function execute(ActionDefinition $definition, array $payload, CompanyContext|BootstrapSetupPrincipal $context,
        int $actorId, string $idempotencyKey, string $expectedSourceStateHash): ActionExecutionReceipt
    {
        abort_unless($context instanceof CompanyContext, 403);
        $context = app(CompanyContextResolver::class)->forActor($context, $actorId);
        return DB::transaction(function () use ($definition, $context, $actorId, $payload, $expectedSourceStateHash, $idempotencyKey) {
            app(CompanyWriteGuard::class)->begin($context, $payload['date']);
            if ($receipt = $this->recover($idempotencyKey, $context)) return $receipt;
            $fresh = $this->preview($definition, $payload, $context);
            if (!hash_equals($expectedSourceStateHash, $fresh->sourceStateHash)) {
                throw ValidationException::withMessages(['source' => 'The lab order changed. Review it again.']);
            }
            $jobs = [];
            foreach ($fresh->preview['items'] as $item) {
                $job = app(OpticalRxJobService::class)->createJob($context, $actorId, [
                    'customer_id' => $payload['customer_id'], 'source_warehouse_id' => $payload['warehouse_id'],
                    'customer_order_no' => $payload['reference'] ?? null, 'fulfillment_route' => $payload['route'],
                    'product_id' => $item['product']['id'] ?? null,
                    'qty_requested' => $item['qty'], 'optical_spec' => $item['spec'],
                ], hash('sha256', 'rx-batch:'.$idempotencyKey.':'.$item['eye']));
                $jobs[$item['eye']] = $job->job_no;
            }
            $id = DB::table('optical_rx_batches')->insertGetId([
                'company_id' => $context->companyId, 'branch_id' => $context->branchId,
                'financial_year_id' => $context->financialYearId, 'execution_key' => $idempotencyKey,
                'jobs' => json_encode($jobs, JSON_THROW_ON_ERROR), 'created_at' => now('UTC'),
            ]);
            return new ActionExecutionReceipt('optical_rx_batch', $id, 'completed', ['jobs' => $jobs]);
        });
    }

    public function recover(string $idempotencyKey, CompanyContext|BootstrapSetupPrincipal $context): ?ActionExecutionReceipt
    {
        abort_unless($context instanceof CompanyContext, 403);
        $batch = DB::table('optical_rx_batches')->where('company_id', $context->companyId)
            ->where('branch_id', $context->branchId)->where('financial_year_id', $context->financialYearId)
            ->where('execution_key', $idempotencyKey)->first();
        return $batch ? new ActionExecutionReceipt('optical_rx_batch', $batch->id, 'completed',
            ['jobs' => json_decode($batch->jobs, true, flags: JSON_THROW_ON_ERROR)]) : null;
    }
}
