<?php

declare(strict_types=1);

namespace App\Ai\Multimodal\Services;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Knowledge\BusinessKnowledgeRegistry;
use App\Ai\Knowledge\IndustryContextResolver;
use App\Ai\Services\ActionProposalService;
use App\Ai\Services\ActionSecurity;
use App\Ai\Services\AiFeatureGate;
use App\Ai\Services\CanonicalActionPayload;
use App\Ai\Services\PrepareOperationGuard;
use App\Models\AiMediaExtraction;
use App\Models\AiMediaProcessingTask;
use App\Ai\Adapters\OpticalLabAdapter;
use App\Services\Commercial\CommercialPermission;
use App\Services\Optical\OpticalRegisterRules;
use App\Services\Optical\OpticalRxJobService;
use App\Models\Product;
use App\Models\Warehouse;
use App\Policies\AiMediaAssetPolicy;
use App\Services\Inventory\InventoryAvailabilityService;
use App\Services\Inventory\UomConversionService;
use App\Services\Optical\OpticalCatalogService;
use App\Services\Optical\OpticalSpecNormalizer;
use App\Services\Platform\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** One independent, explicitly confirmed proposal per physical register block. */
final class OpticalRegisterSales
{
    public const ACTION = 'sales_invoice.create.v1';

    public function __construct(
        private ActionSecurity $security,
        private ActionProposalService $proposals,
        private IndustryContextResolver $industry,
        private OpticalCatalogService $catalog,
        private OpticalRegisterRules $rules,
    ) {}

    public function review(AiPrincipal $principal, string $taskId, int $index, array $data): array
    {
        abort_unless(config('ai_business_knowledge.opticals_enabled') && config('ai_multimodal.allow_direct_sales_invoice')
            && !app(AiFeatureGate::class)->isReadOnly($principal->companyId), 403, 'Optical sales preparation is disabled.');
        $principal = app(PrepareOperationGuard::class)->assertAllowed($principal, self::ACTION, 'internal');
        $context = $this->security->context($principal);
        abort_unless($this->industry->isOptical($context), 403);
        $input = Validator::make($data, [
            'mode' => 'required|in:search,check,prepare',
            'extraction_id' => 'required|uuid',
            'route' => 'nullable|in:stock,'.implode(',', OpticalRxJobService::ROUTES),
            'reference' => 'nullable|string|max:60',
            'remember' => 'sometimes|boolean',
            'customer' => 'nullable|string|max:120',
            'customer_id' => 'nullable|integer|min:1',
            'warehouse_id' => 'nullable|integer|min:1',
            'date' => 'nullable|date_format:Y-m-d',
            'eyes' => 'nullable|array:RE,LE',
            'eyes.*' => 'array:query,finish,identity,qty,rate,price_source,sph,cyl,axis,addition,dia,base_curve',
            'eyes.*.finish' => 'nullable|string|max:80',
            'eyes.*.price_source' => 'nullable|string|max:40',
            'eyes.*.query' => 'nullable|string|max:120',
            'eyes.*.identity' => 'nullable|integer|min:1',
            'eyes.*.qty' => 'nullable|numeric|gt:0|max:99999|decimal:0,4',
            'eyes.*.rate' => 'nullable|numeric|gt:0|max:99999999|decimal:0,4',
            'eyes.*.sph' => 'nullable|string|max:16',
            'eyes.*.cyl' => 'nullable|string|max:16',
            'eyes.*.axis' => 'nullable|integer|min:0|max:180',
            'eyes.*.addition' => 'nullable|string|max:16',
            'eyes.*.dia' => 'nullable|string|max:16',
            'eyes.*.base_curve' => 'nullable|string|max:16',
            'confirmed' => 'required_if:mode,prepare|accepted_if:mode,prepare',
            'check' => 'required_if:mode,prepare|nullable|string|max:64',
        ])->validate();

        $lab = ($input['route'] ?? 'stock') !== 'stock';
        $canLab = $this->industry->hasLabCapability($context) && $principal->hasTool(OpticalLabAdapter::KEY);
        if ($lab) {
            abort_unless($canLab, 403);
            app(PrepareOperationGuard::class)->assertAllowed($principal, OpticalLabAdapter::KEY, 'internal');
        }
        $history = app(CommercialPermission::class)->allows('sales-index', $context, $principal->actorId);

        return DB::transaction(function () use ($principal, $context, $taskId, $index, $input, $lab, $canLab, $history) {
            $task = AiMediaProcessingTask::where('company_id', $context->companyId)
                ->where('branch_id', $context->branchId)->where('financial_year_id', $context->financialYearId)
                ->where('actor_id', $principal->actorId)->lockForUpdate()->findOrFail($taskId);
            $asset = $task->mediaAsset;
            abort_unless($asset && app(AiMediaAssetPolicy::class)->canStageWriteAction($principal, $asset), 403);
            abort_if($asset->isExpired() || $asset->isPurged(), 410, 'The source has expired.');
            abort_unless($task->state === 'review_ready' && $task->extraction_id === $input['extraction_id'], 409, 'Reload the latest extraction.');
            $extraction = AiMediaExtraction::where('company_id', $context->companyId)
                ->where('media_id', $asset->id)->latest('revision')->firstOrFail();
            abort_unless($extraction->id === $task->extraction_id, 409, 'The extraction changed.');
            $order = $extraction->extracted_json['optical_orders'][$index] ?? null;
            abort_unless(is_array($order), 404);
            $ref = $task->result_ref_json;
            $key = 'row-'.$index;
            $guided = isset($ref['intake']);
            if ($guided && $input['mode'] === 'prepare') {
                abort_if(!empty($ref['intake']['cancelled']), 409, 'This batch was cancelled.');
                abort_unless(\App\Ai\Planning\BatchIntake::enabled($principal->companyId), 403);
            }
            $id = $ref['optical_proposals'][$key] ?? null;
            if ($id) {
                $existing = $this->proposals->getOwned($principal, $id);
                $expired = $existing['status'] === 'pending' && now('UTC')->gte($existing['expires_at']);
                if (!$expired && !in_array($existing['status'], ['cancelled', 'rejected', 'expired'], true)) {
                    return $this->present($existing);
                }
            }

            $review = $this->inspect($context, $order, $input, $index, $lab, $history);
            $review['routes'] = $canLab ? OpticalRxJobService::ROUTES : [];
            if ($input['mode'] !== 'prepare') {
                unset($review['slots'], $review['source_hash']);
                return $review;
            }
            if ($review['questions']) {
                throw ValidationException::withMessages(['order' => $review['questions']]);
            }
            abort_unless(hash_equals($review['check'], $input['check']), 409, 'Order, price or stock changed. Check this bill again.');
            $proposal = $this->proposals->create($principal, $lab ? OpticalLabAdapter::KEY : self::ACTION,
                $review['slots'], $task->thread_id, $guided ? 'guided' : 'internal');
            if ($guided) {
                $ref['intake']['transactions'][] = $proposal['id'];
                $ref['intake']['rows'][$key]['customer_id'] = $review['slots']['customer_id'];
                $ref['intake']['rows'][$key]['revision']++;
                $ref['intake']['rows'][$key]['state'] = 'proposal_created';
            }
            abort_unless(hash_equals($review['source_hash'], $proposal['source_state_hash']), 409, 'ERP data changed. Check the bill again.');
            if (!empty($input['remember'])) {
                foreach ($lab ? [null] : array_unique(array_column($review['slots']['items'], 'product_id')) as $productId) {
                    DB::table('optical_register_matches')->insert([
                        'company_id' => $context->companyId,
                        'branch_id' => $context->branchId,
                        'proposal_id' => $proposal['id'],
                        'source_extraction_id' => $task->extraction_id,
                        'customer_id' => $review['slots']['customer_id'],
                        'product_id' => $productId,
                        'customer_key' => mb_substr($this->rules::key($order['customer'] ?? ''), 0, 120),
                        'type_key' => mb_substr($this->rules::key($order['type'] ?? ''), 0, 120),
                    ]);
                }
            }
            $ref['optical_proposals'][$key] = $proposal['id'];
            $task->update(['result_ref_json' => $ref, 'state_version' => $task->state_version + 1]);

            return $this->present($proposal);
        });
    }

    private function present(array $proposal): array
    {
        return ['proposal' => [
            'id' => $proposal['id'], 'status' => $proposal['status'], 'version' => $proposal['version'],
            'expires_at' => $proposal['expires_at'],
            'preview' => json_decode($proposal['preview_json'], true, flags: JSON_THROW_ON_ERROR),
        ]];
    }

    private function inspect(CompanyContext $context, array $order, array $input, int $index, bool $lab, bool $history): array
    {
        $prices = $jobs = $questions = $choices = $items = $required = $available = [];
        $query = trim($input['customer'] ?? $order['customer'] ?? '');
        $customers = $this->rules->customers($context, $query);
        $customer = $customers->find($input['customer_id'] ?? null);
        if (!$customer) {
            $questions[] = $customers->isEmpty() ? 'No active customer matches. Correct the name or add the customer in Parties.' : 'Which customer should be billed?';
        }
        $warehouses = Warehouse::where('company_id', $context->companyId)->where('branch_id', $context->branchId)
            ->where('is_active', true)->where('is_quarantine', false)->whereNull('external_job_order_id')->get(['id', 'name']);
        $warehouse = $warehouses->find($input['warehouse_id'] ?? null);
        if (!$warehouse && !isset($input['warehouse_id']) && $warehouses->count() === 1) {
            $warehouse = $warehouses->first();
        }
        if (!$warehouse) {
            $questions[] = $warehouses->isEmpty() ? 'Add an active sales warehouse for this branch.' : 'Choose the warehouse for stock checks.';
        }
        if (empty($input['date'])) {
            $questions[] = 'What is the invoice date?';
        }
        if (empty($input['eyes'])) {
            $questions[] = 'Select at least one eye and verify its prescription.';
        }

        foreach ($input['eyes'] ?? [] as $eye => $line) {
            try {
                $spec = OpticalSpecNormalizer::normalizeSpec(array_intersect_key($line, array_flip([
                    'sph', 'cyl', 'axis', 'addition', 'dia', 'base_curve',
                ])), true)['canonical'];
            } catch (ValidationException $error) {
                $questions[] = $eye.' · '.$error->getMessage();
                continue;
            }
            if ($spec['sph'] === null || $spec['cyl'] === null) {
                $questions[] = $eye.' · Confirm SPH and CYL. Enter 0 only for a verified zero power.';
            }
            if ($spec['axis'] !== null && $spec['cyl'] === '0.00') {
                $questions[] = $eye.' · Check the axis against the zero cylinder before continuing.';
            }
            if ($lab) {
                if (empty($line['query']) || empty($line['finish'])) {
                    $questions[] = $eye.' · Specify the custom lens type and finish.';
                }
                if (empty($line['qty']) || !ctype_digit((string) $line['qty'])) {
                    $questions[] = $eye.' · Enter the number of individual lenses for the lab.';
                }
                $jobs[$eye] = array_intersect_key($line, array_flip(['sph', 'cyl', 'axis', 'addition', 'dia', 'base_curve', 'qty']))
                    + ['lens_family' => $line['query'] ?? '', 'coating' => $line['finish'] ?? ''];
                continue;
            }
            $matches = $this->catalog->saleCandidates($context, trim($line['query'] ?? $order['type'] ?? ''), $eye[0], $spec, $customer?->id);
            foreach ($matches as &$choice) {
                $choice['source'] = 'Product selling price';
                if ($choice['warehouse_pricing']) {
                    $choice['price'] = $warehouse ? DB::table('product_warehouse')->where('company_id', $context->companyId)
                        ->where('warehouse_id', $warehouse->id)->where('product_id', $choice['product_id'])
                        ->whereNull('variant_id')->value('price') : null;
                    $choice['source'] = 'Warehouse selling price';
                }
            }
            unset($choice);
            $choices[$eye] = $matches;
            $match = collect($matches)->firstWhere('id', $line['identity'] ?? null);
            if (!$match) {
                $questions[] = $eye.($matches ? ' · Select the exact lens and finish.' : ' · No matching stock lens. Check type and powers, register the lens, or use the lab workflow for custom Rx.');
                continue;
            }
            if (empty($line['qty'])) {
                $questions[] = $eye.' · How many '.$match['unit'].' should be billed for this eye?';
                continue;
            }
            $product = Product::where('company_id', $context->companyId)->where('is_active', true)->findOrFail($match['product_id']);
            if (!$customer || empty($input['date'])) continue;
            $prices[$eye] = $this->rules->prices($context, $customer->id, $match, $input['date'], (float) $line['qty'], $history);
            $source = $line['price_source'] ?? null;
            if (!$source && count($prices[$eye]) > 1) {
                $questions[] = $eye.' · Choose a selling rate. Discounts are not combined.';
            }
            $source ??= isset($prices[$eye]['list']) ? 'list' : 'agreed';
            $rate = $source === 'agreed' ? ($line['rate'] ?? null) : ($prices[$eye][$source]['amount'] ?? null);
            if (!$rate) {
                $questions[] = $eye.' · No selling price. Enter the agreed rate per '.$match['unit'].'.';
                continue;
            }
            $id = $product->id;
            $unit = $product->sale_unit_id ?: $product->unit_id;
            $qty = app(UomConversionService::class)->toBase($product, (float) $line['qty'], $unit);
            $required[$id] = ($required[$id] ?? 0) + $qty;
            if ($warehouse) {
                $balance = app(InventoryAvailabilityService::class)->forProduct($id, $warehouse->id);
                $available[$id] = $balance['available'];
                if (abs($balance['on_hand'] - $balance['ledger_on_hand']) > 0.00005) {
                    $questions[] = $eye.' · Reconcile warehouse and ledger stock before preparing this bill.';
                }
                if ($required[$id] > $available[$id] + 0.00005) {
                    $questions[] = "{$eye} · Insufficient stock for {$product->name}. Need {$required[$id]} base units, available {$available[$id]}.";
                }
            }
            $items[] = [
                'product_id' => $id, 'qty' => (string) $line['qty'], 'sale_unit_id' => $unit, 'net_unit_price' => (string) $rate,
                'lr' => $eye[0], 'sph' => $spec['sph'], 'cyl' => $spec['cyl'], 'axis' => $spec['axis'],
                'addition' => $spec['addition'], 'dia' => $spec['dia'], 'base' => $spec['base_curve'],
                'optical_spec' => $match['spec'],
                'note' => 'Rate · '.($source === 'agreed' ? 'Agreed with customer' : $prices[$eye][$source]['label']),
            ];
        }

        $customers = $customers->map->only(['id', 'name', 'company_name', 'city', 'prior_match']);
        $warehouses = $warehouses->map->only(['id', 'name']);
        $result = compact('prices', 'customers', 'warehouses', 'choices', 'questions', 'available', 'required');
        $result['hints'] = $this->rules->hints($order);
        $action = $lab ? OpticalLabAdapter::KEY : self::ACTION;
        $profile = $this->industry->resolve($context);
        $result['guidance'] = config('ai_business_knowledge.enabled') ? array_map(
            static fn ($rule) => $rule->summary,
            app(BusinessKnowledgeRegistry::class)->forAction($action, true, $profile['profile'], $profile['subtype'], $input['date'] ?? null)
        ) : [];
        if (config('ai_business_knowledge.enabled')) {
            $policy = app(BusinessKnowledgeRegistry::class)->find('policy.opticals.register_review.v1', true);
            if ($policy && $policy->isEffectiveOn($input['date'] ?? null) && $policy->appliesToProfile($profile['profile'], $profile['subtype'])) {
                $result['guidance'][] = $policy->summary;
            }
        }
        if ($questions || $input['mode'] === 'search') {
            return $result;
        }
        $slots = $lab ? [
            'customer_id' => $customer->id, 'warehouse_id' => $warehouse->id, 'date' => $input['date'],
            'eyes' => $jobs, 'route' => $input['route'], 'reference' => $input['reference'] ?? null,
        ] : [
            'customer_id' => $customer->id, 'warehouse_id' => $warehouse->id,
            'date' => $input['date'], 'items' => $items,
            'note' => 'Optical register row '.($index + 1),
        ];
        $definition = app(\App\Ai\Registries\ActionCapabilityRegistry::class)->get($action);
        $preview = app($definition->previewAdapterClass)->preview($definition, $this->security->validate($definition, $slots), $context);
        $result['preview'] = $preview->preview;
        $result['source_hash'] = $preview->sourceStateHash;
        $result['slots'] = $slots;
        $result['check'] = hash_hmac('sha256', CanonicalActionPayload::json([
            $input['extraction_id'], $index, $slots, $input['remember'] ?? false, $prices, $preview->sourceStateHash, $preview->preview, array_map('strval', $available),
        ]), config('app.key'));

        return $result;
    }
}
