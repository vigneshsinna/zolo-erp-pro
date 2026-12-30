<?php

declare(strict_types=1);

namespace App\Ai\Multimodal\Services;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Planning\BatchIntake;
use App\Ai\Planning\DependencySchedule;
use App\Ai\Skills\RuntimeSkillRegistry;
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
use App\Ai\Skills\OpticalPrescription;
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
use Illuminate\Support\Facades\Schema;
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
        abort_unless(config('ai_business_knowledge.opticals_enabled')
            && !app(AiFeatureGate::class)->isReadOnly($principal->companyId), 403, 'Optical sales preparation is disabled.');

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
            'eyes.*' => 'array:query,product_id,product_type_id,finish,identity,qty,rate,price_source,sph,cyl,axis,addition,dia,base_curve',
            'eyes.*.finish' => 'nullable|string|max:80',
            'eyes.*.price_source' => 'nullable|string|max:40',
            'eyes.*.product_id' => 'sometimes|integer|min:1',
            'eyes.*.product_type_id' => 'nullable|integer|min:1',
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
            $originalCustomer = (string) ($order['customer'] ?? '');
            $ref = $task->result_ref_json;
            $key = 'row-'.$index;
            $guided = isset($ref['intake']);
            $state = $ref['intake'] ?? [];
            $action = BatchIntake::action($state);
            $isOrder = $action === BatchIntake::ORDER;
            abort_if(!$guided && BatchIntake::orderOnly((string) $task->getCompanionText()), 409,
                'Guided sales orders are unavailable. Keep this register for order review.');
            abort_unless($isOrder || config('ai_multimodal.allow_direct_sales_invoice'), 403);
            $principal = app(PrepareOperationGuard::class)->assertAllowed($principal, $action, $principal->turnScope?->channel ?: 'internal');
            if ($isOrder) {
                abort_unless(BatchIntake::enabled($principal->companyId), 403);
                $order['customer'] = $state['rows'][$key]['corrected_name'] ?? $order['customer'] ?? '';
            }
            if ($guided && $input['mode'] === 'prepare') {
                abort_if(!empty($state['cancelled']) || !empty($state['paused']) || !empty($state['rows'][$key]['deferred']), 409, 'This row is on hold.');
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

            $review = $this->inspect($context, $order, $input, $index, $lab, $history, $action);
            $review['routes'] = $canLab ? OpticalRxJobService::ROUTES : [];
            if ($input['mode'] !== 'prepare') {
                unset($review['slots'], $review['source_hash']);
                return $review;
            }
            if ($review['questions']) {
                throw ValidationException::withMessages(['order' => $review['questions']]);
            }
            abort_unless(hash_equals($review['check'], $input['check']), 409, 'Order, price or stock changed. Check this bill again.');
            $stage = fn () => $this->proposals->create($principal, $lab ? OpticalLabAdapter::KEY : $action,
                $review['slots'], $task->thread_id, $guided ? 'guided' : 'internal');
            if ($isOrder && !$lab) {
                $definition = app(RuntimeSkillRegistry::class)->composition($principal, $action);
                // A single, untouched row can first be reviewed directly in the Order Desk.
                if (!isset($state['composition']) && count($state['rows']) === 1
                    && !$state['waiting'] && $state['rows'][$key]['revision'] === 1) {
                    $state['rows'][$key]['customer_id'] = $review['slots']['customer_id'];
                    $checks = [$key => ['input' => $input, 'demand' => $review['required']] + $review];
                    app(\App\Ai\Skills\OpticalOrderIntake::class)->project($definition, $state, $checks, []);
                    $ref['intake'] = $state;
                }
                $plan = $state['composition'] ?? [];
                $row = $state['rows'][$key];
                abort_unless(($plan['definition_hash'] ?? null) === $definition['hash']
                    && ($plan['steps'][$key.':draft']['rows'][$key] ?? null) === $row['revision']
                    && ($plan['steps'][$key.':validated_document']['evidence'] ?? null) === hash('sha256', json_encode($review['check']))
                    && ($row['customer_id'] ?? null) === $review['slots']['customer_id'], 409,
                    'Confirm current customer, lens and combined stock in the register before preparing this order.');
                app(\App\Ai\Planning\ShortageProcurement::class)->assertDelivered($principal, $state, $key);
                $scheduler = app(DependencySchedule::class);
                $scheduler->validate(array_values($plan['steps']), $definition['providers']);
                $proposal = $scheduler->prepare($principal, $taskId, $key, $plan, $review['slots'], $task->thread_id, 'guided');
                $ref['intake']['order_claims'][$key] = [
                    'proposal' => $proposal['id'], 'hash' => $proposal['payload_hash'], 'revision' => $row['revision'] + 1,
                    'check' => $review['check'], 'input' => $input, 'definition_hash' => $definition['hash'],
                    'warehouse' => $review['slots']['warehouse_id'], 'demand' => $review['required'], 'status' => 'pending',
                ];
                $ref['intake']['composition']['outcomes'][$key] = 'prepared';
                $ref['intake']['composition']['steps'][$key.':draft']['status'] = 'prepared';
            } else {
                $proposal = $stage();
            }
            if ($guided) {
                $ref['intake']['transactions'][] = $proposal['id'];
                $ref['intake']['rows'][$key]['customer_id'] = $review['slots']['customer_id'];
                $ref['intake']['rows'][$key]['revision']++;
                $ref['intake']['rows'][$key]['state'] = 'proposal_created';
            }
            abort_unless(hash_equals($review['source_hash'], $proposal['source_state_hash']), 409, 'ERP data changed. Check the bill again.');
            if (!empty($input['remember'])) {
                $products = $lab ? [] : array_unique(array_column($review['slots']['items'], 'product_id'));
                $snapshot = Schema::hasColumn('optical_register_matches', 'product_type_id');
                $typeIds = $lab ? array_unique(array_column($input['eyes'], 'product_type_id')) : [];
                if ($snapshot && $products && Schema::hasColumn('products', 'product_type_id')) {
                    $typeIds = Product::where('company_id', $context->companyId)->where('is_active', true)
                        ->whereIn('id', $products)->pluck('product_type_id', 'id')->all();
                }
                foreach ($lab ? [null] : $products as $productId) {
                    $typeId = $lab ? (count($typeIds) === 1 ? reset($typeIds) : null) : ($typeIds[$productId] ?? null);
                    DB::table('optical_register_matches')->insert([
                        'company_id' => $context->companyId,
                        'branch_id' => $context->branchId,
                        'proposal_id' => $proposal['id'],
                        'source_extraction_id' => $task->extraction_id,
                        'customer_id' => $review['slots']['customer_id'],
                        'product_id' => $productId,
                        ...($snapshot ? ['product_type_id' => $typeId] : []),
                        'customer_key' => $this->rules::aliasKey($originalCustomer),
                        'type_key' => $this->rules::aliasKey($order['type'] ?? ''),
                    ]);
                }
            }
            $ref['optical_proposals'][$key] = $proposal['id'];
            $task->update(['result_ref_json' => $ref, 'state_version' => $task->state_version + 1]);

            return $this->present($proposal);
        });
    }

    /** Re-run identity, pricing, stock and catalogue checks without dispatching another user's work. */
    public function assertOrderCurrent(AiPrincipal $actor, AiMediaProcessingTask $task, object $proposal, array $definition): void
    {
        $ref = $task->result_ref_json;
        $key = array_search($proposal->id, $ref['optical_proposals'] ?? [], true);
        $state = $ref['intake'];
        $claim = $state['order_claims'][$key] ?? null;
        abort_unless($claim && $claim['proposal'] === $proposal->id && (int) $proposal->version === 1
            && $claim['hash'] === $proposal->payload_hash && $claim['definition_hash'] === $definition['hash']
            && empty($state['rows'][$key]['deferred']) && $claim['revision'] === $state['rows'][$key]['revision'], 409);
        $index = (int) substr($key, 4);
        $order = $task->extraction->extracted_json['optical_orders'][$index];
        $context = $this->security->context($actor);
        $history = app(CommercialPermission::class)->allows('sales-index', $context, $actor->actorId);
        $review = $this->inspect($context, $order, $claim['input'], $index, false, $history, BatchIntake::ORDER);
        abort_unless(($review['check'] ?? null) === $claim['check'], 409, 'Order evidence changed. Review this row again.');
    }

    private function present(array $proposal): array
    {
        return ['proposal' => [
            'id' => $proposal['id'], 'status' => $proposal['status'], 'version' => $proposal['version'], 'action' => $proposal['action_key'],
            'expires_at' => $proposal['expires_at'],
            'preview' => json_decode($proposal['preview_json'], true, flags: JSON_THROW_ON_ERROR),
        ]];
    }

    private function inspect(CompanyContext $context, array $order, array $input, int $index, bool $lab, bool $history, string $stockAction): array
    {
        $shortages = $prices = $jobs = $questions = $choices = $items = $required = $available = [];
        $query = trim($input['customer'] ?? $order['customer'] ?? '');
        $customers = $this->rules->customers($context, $query);
        if ($query !== '' && (!$customers->count() || (!empty($input['customer_id']) && !$customers->find($input['customer_id'])))) {
            $pool = $this->rules->customerPool($context);
            $match = $this->rules->resolveCustomer($context, $query, $pool);
            $ids = $match['id'] ? [$match['id']] : array_column(array_slice($match['candidates'], 0, 3), 'id');
            $customers = $customers->merge($pool->whereIn('id', $ids));
        }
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
            $questions[] = 'What is the business date?';
        }
        if (empty($input['eyes'])) {
            $questions[] = 'Select at least one eye and verify its prescription.';
        }

        foreach ($input['eyes'] ?? [] as $eye => $line) {
            foreach (['sph', 'cyl', 'addition'] as $power) {
                if (isset($line[$power])) $line[$power] = OpticalPrescription::reading($line[$power]);
                if ($power !== 'addition' && !OpticalPrescription::signedPower((string) ($line[$power] ?? ''))) {
                    $questions[] = $eye.' · Verify the signed '.strtoupper($power).' against the order.';
                    continue 2;
                }
            }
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
            $typeId = isset($line['product_type_id']) ? (int) $line['product_type_id'] : null;
            if ($typeId !== null) {
                $types ??= $this->rules->typePool($context);
                $type = $types->firstWhere('id', $typeId);
                if (!$type || $type->name !== ($line['query'] ?? null)) {
                    $questions[] = $eye.' · This product type changed. Review the family or SKU again.';
                    continue;
                }
            }
            if ($lab) {
                if (empty($line['query']) || empty($line['finish'])) {
                    $questions[] = $eye.' · Specify the custom lens type and finish.';
                }
                if (empty($line['qty']) || !ctype_digit((string) $line['qty'])) {
                    $questions[] = $eye.' · Enter the number of individual lenses for the lab.';
                }
                $family = $line['query'] ?? '';
                if (isset($line['product_id'])) {
                    $candidates = app(\App\Ai\Skills\OpticalBaseProducts::class)->candidates($context, (int) $customer?->id, $eye, $line);
                    $baseProduct = collect($candidates)->firstWhere('id', (int) $line['product_id']);
                    if (!$baseProduct) {
                        throw ValidationException::withMessages(['product_id' => 'Review the base SKU for this eye again.']);
                    }
                    $family = $baseProduct['product_type'] ?? $family;
                }
                $jobs[$eye] = array_intersect_key($line, array_flip(['product_id', 'sph', 'cyl', 'axis', 'addition', 'dia', 'base_curve', 'qty']))
                    + ['lens_family' => $family, 'coating' => $line['finish'] ?? ''];
                continue;
            }
            if (isset($line['product_id'])) {
                throw ValidationException::withMessages(['product_id' => 'A base product cannot replace a finished stock lens.']);
            }
            $matches = $this->catalog->saleCandidates($context, trim($line['query'] ?? $order['type'] ?? ''), $eye[0], $spec, $customer?->id, $typeId);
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
                    $shortages[] = "{$eye} · Insufficient stock for {$product->name}. Need {$required[$id]} base units, available {$available[$id]}.";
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
        $stock = !$lab && !$questions && $required ? ['warehouse' => (int) $warehouse->id, 'demand' => $required] : null;
        array_push($questions, ...$shortages);
        $result = compact('stock', 'prices', 'customers', 'warehouses', 'choices', 'questions', 'available', 'required');
        $result['hints'] = $this->rules->hints($order);
        $action = $lab ? OpticalLabAdapter::KEY : $stockAction;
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
        $confirmedTypes = array_filter(array_map(static fn ($eye) => isset($eye['product_type_id'])
            ? (int) $eye['product_type_id'] : null, $input['eyes'] ?? []));
        $result['check'] = hash_hmac('sha256', CanonicalActionPayload::json([
            ...($confirmedTypes ? [$confirmedTypes] : []),
            $action, $input['extraction_id'], $index, $slots, $input['remember'] ?? false, $prices, $preview->sourceStateHash, $preview->preview, array_map('strval', $available),
        ]), config('app.key'));

        return $result;
    }
}
