<?php

declare(strict_types=1);

namespace App\Ai\Skills;

use App\Ai\Adapters\OpticalLabAdapter;
use App\Ai\Contracts\BatchIndustrySkillInterface;
use App\Ai\DTOs\AiPrincipal;
use App\Ai\Knowledge\IndustryContextResolver;
use App\Ai\Multimodal\Services\OpticalRegisterSales;
use App\Ai\Planning\BatchDependencies;
use App\Ai\Services\ActionSecurity;
use App\Models\AiMediaProcessingTask;
use App\Models\Product;
use App\Services\Commercial\CommercialPermission;
use App\Services\Inventory\InventoryAvailabilityService;
use App\Services\Optical\OpticalRxJobService;
use App\Services\Optical\OpticalRegisterRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Collect one decision at a time. The existing register service owns all checks and preview hashes. */
final class OpticalIntakeSkill implements BatchIndustrySkillInterface
{
    public function __construct(private readonly OpticalRegisterSales $register) {}

    public function supportedActions(): array
    {
        return [\App\Ai\Planning\BatchIntake::ORDER, OpticalRegisterSales::ACTION, OpticalLabAdapter::KEY];
    }

    public function inspect(AiPrincipal $actor, AiMediaProcessingTask $task, array &$state, array $orders, array $links, ?array $eligibleMasters = null): array
    {
        $context = app(ActionSecurity::class)->context($actor);
        $routes = ['stock' => 'Stock sale'];
        if ($actor->hasTool(OpticalLabAdapter::KEY) && app(IndustryContextResolver::class)->hasLabCapability($context)) {
            foreach (OpticalRxJobService::ROUTES as $route) {
                $routes[$route] = ucfirst(str_replace('_', ' ', $route));
            }
        }
        $canCreateFamily = ($eligibleMasters === null || isset($eligibleMasters['lines']))
            && app(CommercialPermission::class)->allows('products-add', $context, $actor->actorId)
            && DB::table('units')->where('company_id', $actor->companyId)->where('is_active', true)->exists()
            && DB::table('tax_categories')->where('company_id', $actor->companyId)->exists();
        $question = null;
        $checks = $demand = [];
        foreach ($state['order_claims'] ?? [] as $key => $claim) {
            if (!isset($links[$key]) || (empty($state['procure_shortage']) && empty($state['resolve_shortage']) && ($claim['status'] ?? '') === 'completed')) continue;
            foreach ($claim['demand'] as $product => $quantity) {
                $stockKey = $claim['warehouse'].'-'.$product;
                $demand[$stockKey] = ($demand[$stockKey] ?? 0) + $quantity;
            }
        }
        $rules = app(OpticalRegisterRules::class);
        $typePool = $rules->typePool($context);
        $typeMatches = [];
        $allOrderNums = range(1, count($orders));
        foreach ($orders as $index => $order) {
            $key = 'row-'.$index;
            $orderNum = $index + 1;
            $row = $state['rows'][$key];
            if (isset($links[$key]) || !isset($row['customer_id']) || !empty($row['deferred'])) {
                continue;
            }
            $route = $row['route'] ?? $state['route'] ?? null;
            if ($route && !isset($routes[$route])) {
                $checks[$key] = ['exception' => 'This fulfilment route is no longer available.'];
                continue;
            }
            if (!$route) {
                $question ??= $this->ask('route', '', 'How should I fulfil these orders?', $routes, [
                    'affected_rows' => $allOrderNums,
                    'entity' => 'route',
                    'reason' => 'Stock sales and custom Rx lab jobs require different checks and approvals.',
                    'source_ref' => ['extraction_id' => $task->extraction_id, 'rows' => $allOrderNums],
                ]);
                continue;
            }
            if (empty($state['date'])) {
                $question ??= $this->ask('date', '', 'Which business date should I use? Enter YYYY-MM-DD.', [], [
                    'affected_rows' => $allOrderNums,
                    'entity' => 'date',
                    'reason' => 'Pricing plans, tax rules, and financial year checks depend on the transaction date.',
                    'source_ref' => ['extraction_id' => $task->extraction_id, 'rows' => $allOrderNums],
                ]);
                continue;
            }
            $text = trim((string) ($order['type'] ?? ''));
            if ($text !== '' && !isset($row['type_choice']) && !array_column($row['eyes'] ?? [], 'query')
                && !array_column($row['eyes'] ?? [], 'identity')) {
                $match = $typeMatches[$text] ??= $rules->resolveType($context, $text, $typePool);
                if ($match['candidates']) {
                    $options = $types = [];
                    foreach (array_slice($match['candidates'], 0, 3) as $candidate) {
                        $id = $candidate['id'];
                        $types[$id] = $candidate['name'];
                        $options[$id] = $candidate['name'].' #'.$id.' · '.$candidate['reason'];
                    }
                    $options['original'] = 'Keep original text';
                    $question ??= $this->ask('product_type', $key, "Order {$orderNum} · Which product type matches “{$text}”?", $options, [
                        'affected_rows' => [$orderNum], 'entity' => 'product_type', 'types' => $types,
                        'reason' => 'Confirm the type before searching lenses. The exact lens still needs selection.',
                        'source_ref' => ['extraction_id' => $task->extraction_id, 'rows' => [$orderNum]],
                    ]);
                    $checks[$key] = ['issue' => 'Confirm the product type.'];
                    continue;
                }
            }
            $input = $this->input($task, $state, $index, $order);
            foreach ($input['eyes'] as $eye => $line) {
                foreach (['sph', 'cyl'] as $power) {
                    if (!OpticalPrescription::signedPower((string) $line[$power])) {
                        $message = 'Order '.$orderNum.' · '.$eye.' · What is the verified '.strtoupper($power).' including its sign?';
                        $question ??= $this->ask($eye.'.'.$power, $key, $message, [], [
                            'affected_rows' => [$orderNum],
                            'entity' => 'prescription',
                            'reason' => 'Power signs and blank readings cannot be inferred safely from handwriting.',
                            'source_ref' => ['extraction_id' => $task->extraction_id, 'rows' => [$orderNum]],
                        ]);
                        $checks[$key] = ['issue' => 'Confirm the prescription against the original.'];
                        continue 3;
                    }
                }
            }

            // Governed missing lens family master flow (never creates a SKU per prescription).
            if (!empty($row['family_draft']) && empty($row['family_proposal_id'])) {
                $draft = $row['family_draft'];
                $prefix = 'Order '.$orderNum.' · '.$order['customer'];
                $units = DB::table('units')->where('company_id', $actor->companyId)->where('is_active', true)->pluck('unit_name', 'id')->all();
                $taxes = DB::table('tax_categories')->where('company_id', $actor->companyId)->pluck('name', 'id')->all();
                if (empty($draft['name'])) {
                    $question ??= $this->ask('family.name', $key, $prefix.' · What lens family name should be created (not a per-Rx SKU)?', [], [
                        'affected_rows' => [$orderNum], 'entity' => 'lens',
                        'reason' => 'Product family masters are reusable across prescriptions.',
                        'source_ref' => ['extraction_id' => $task->extraction_id, 'rows' => [$orderNum]],
                    ]);
                } elseif (empty($draft['code'])) {
                    $question ??= $this->ask('family.code', $key, $prefix.' · What unique product code should be assigned to “'.$draft['name'].'”?', [], [
                        'affected_rows' => [$orderNum], 'entity' => 'lens',
                        'reason' => 'A unique product code prevents duplicate masters.',
                        'source_ref' => ['extraction_id' => $task->extraction_id, 'rows' => [$orderNum]],
                    ]);
                } elseif (empty($draft['unit_id'])) {
                    $question ??= $this->ask('family.unit_id', $key, $prefix.' · Which unit applies to “'.$draft['name'].'”?', $units, [
                        'affected_rows' => [$orderNum], 'entity' => 'lens',
                        'reason' => 'Pair/piece conversion depends on the product base unit.',
                        'source_ref' => ['extraction_id' => $task->extraction_id, 'rows' => [$orderNum]],
                    ]);
                } elseif (empty($draft['tax_category_id'])) {
                    $question ??= $this->ask('family.tax_category_id', $key, $prefix.' · Which GST tax category applies to “'.$draft['name'].'”?', $taxes, [
                        'affected_rows' => [$orderNum], 'entity' => 'lens',
                        'reason' => 'Tax rates cannot be assumed on a new product master.',
                        'source_ref' => ['extraction_id' => $task->extraction_id, 'rows' => [$orderNum]],
                    ]);
                } elseif (empty($draft['hsn_code'])) {
                    $question ??= $this->ask('family.hsn_code', $key, $prefix.' · What HSN code applies to “'.$draft['name'].'”?', [], [
                        'affected_rows' => [$orderNum], 'entity' => 'lens',
                        'reason' => 'GST compliance requires an explicit HSN code.',
                        'source_ref' => ['extraction_id' => $task->extraction_id, 'rows' => [$orderNum]],
                    ]);
                } else {
                    $question ??= $this->ask('family.confirm', $key, $prefix.' · Prepare governed product family proposal “'.$draft['name'].'” ('.$draft['code'].') for approval?', [
                        'yes' => 'Prepare product family proposal',
                        'cancel' => 'Cancel product family setup',
                    ], [
                        'affected_rows' => [$orderNum], 'entity' => 'lens',
                        'reason' => 'Creating a product master requires explicit review and separate approval.',
                        'source_ref' => ['extraction_id' => $task->extraction_id, 'rows' => [$orderNum]],
                    ]);
                }
                $checks[$key] = ['issue' => 'Collecting missing lens family master attributes.'];
                continue;
            }

            $label = 'Order '.$orderNum.' · '.$order['customer'];
            try {
                $review = $this->register->review($actor, $task->id, $index, $input);
            } catch (ValidationException $e) {
                $checks[$key] = ['exception' => collect($e->errors())->flatten()->first()];
                continue;
            }
            $checks[$key] = ['issue' => $review['questions'][0] ?? null, 'preview' => $review['preview'] ?? null];
            if ((!empty($state['procure_shortage']) || !empty($state['resolve_shortage'])) && isset($review['stock'])) {
                $checks[$key]['stock'] = $review['stock'];
            }
            if ($route === 'internal_lab') {
                $checks[$key]['material_status'] = $this->labMaterialStatus($actor, $state['warehouse_id'] ?? null, $input['eyes']);
            }
            if (isset($review['proposal'])) {
                $checks[$key] = ['proposal' => $review['proposal']];
                continue;
            }
            if (isset($review['preview'])) {
                $candidateDemand = $demand;
                foreach ($review['required'] as $product => $quantity) {
                    $stockKey = ($review['preview']['warehouse']['id'] ?? $input['warehouse_id'] ?? 'single').'-'.$product;
                    $candidateDemand[$stockKey] = ($candidateDemand[$stockKey] ?? 0) + $quantity;
                    if ($candidateDemand[$stockKey] > ($review['available'][$product] ?? 0) + 0.00005) {
                        $checks[$key]['exception'] = 'Insufficient stock for combined demand.';
                        continue 2;
                    }
                }
                $demand = $candidateDemand;
                $checks[$key]['check'] = $review['check'];
                $checks[$key]['input'] = $input;
                $checks[$key]['demand'] = $review['required'];
                continue;
            }
            $warehouses = collect($review['warehouses'])->pluck('name', 'id')->all();
            if (count($warehouses) > 1 && empty($state['warehouse_id'])) {
                $question ??= $this->ask('warehouse_id', '', 'Which warehouse should I use?', $warehouses, [
                    'affected_rows' => $allOrderNums, 'entity' => 'warehouse',
                    'reason' => 'Stock availability and dispatch routing depend on the active warehouse.',
                    'source_ref' => ['extraction_id' => $task->extraction_id, 'rows' => $allOrderNums],
                ]);
                continue;
            }
            foreach ($input['eyes'] as $eye => $line) {
                $prefix = $label.' · '.$eye;
                $meta = [
                    'affected_rows' => [$orderNum],
                    'source_ref' => ['extraction_id' => $task->extraction_id, 'rows' => [$orderNum]],
                ];
                // Preserve explicit lens selection even when one stock candidate exists.
                if ($route === 'stock' && isset($review['choices'][$eye])
                    && !collect($review['choices'][$eye])->firstWhere('id', $line['identity'] ?? null)) {
                    $choices = [];
                    foreach ($review['choices'][$eye] ?? [] as $lens) {
                        $choices[$lens['id']] = $lens['name'].' · '.$lens['code'].' · '.$lens['unit'];
                    }
                    if ($choices) {
                        $question ??= $this->ask($eye.'.identity', $key, $prefix.' · Which exact lens should I use?', $choices, $meta + [
                            'entity' => 'lens',
                            'reason' => 'Multiple or exact candidate lenses require explicit selection.',
                        ]);
                    } elseif ((count($routes) > 1 || $canCreateFamily) && empty($row['retry_stock'][$eye])) {
                        $alternatives = ['stock' => 'Correct the stock search'] + $routes;
                        if ($canCreateFamily) {
                            $alternatives['create_family'] = 'Prepare missing lens family master';
                        }
                        $question ??= $this->ask($eye.'.route', $key, $prefix.' · No matching stock lens. How should I handle this order?', $alternatives, $meta + [
                            'entity' => 'lens',
                            'reason' => 'Choose custom Rx lab fulfilment, retry stock search, or prepare a new product family master.',
                        ]);
                    } else {
                        $question ??= $this->ask($eye.'.query', $key, $prefix.' · No matching stock lens. Which family or SKU should I look up?', [], $meta + [
                            'entity' => 'lens',
                            'reason' => 'Provide a family name or SKU to search existing company stock.',
                        ]);
                    }
                    continue;
                }
                if ($route !== 'stock') {
                    foreach (['query' => 'lens family', 'finish' => 'finish'] as $field => $name) {
                        if (empty($line[$field])) {
                            $question ??= $this->ask($eye.'.'.$field, $key, $prefix." · Which {$name} should I use?", [], $meta + [
                                'entity' => 'lens',
                                'reason' => 'Custom lab jobs require verified lens family and coating/finish.',
                            ]);
                            continue 2;
                        }
                    }
                }
                if (empty($line['qty'])) {
                    $unit = $route === 'stock' ? 'sale units' : 'individual lenses';
                    $question ??= $this->ask($eye.'.qty', $key, $prefix." · How many {$unit} are needed?", [], $meta + [
                        'entity' => 'quantity',
                        'reason' => 'Quantity cannot be assumed across pair and piece units.',
                    ]);
                } elseif (!empty($review['prices'][$eye]) && empty($line['price_source'])
                    && (count($review['prices'][$eye]) > 1 || !isset($review['prices'][$eye]['list']))) {
                    $prices = collect($review['prices'][$eye])->map(fn ($item) => $item['label'].' · '.$item['amount'])->all();
                    $question ??= $this->ask($eye.'.price_source', $key, $prefix.' · Which selling rate applies?', $prices, $meta + [
                        'entity' => 'pricing',
                        'reason' => 'Multiple eligible rates exist; discounts are never combined silently.',
                    ]);
                } elseif ($route === 'stock' && isset($review['prices'][$eye]) && empty($line['rate'])
                    && empty($line['price_source']) && !isset($review['prices'][$eye]['list'])) {
                    $question ??= $this->ask($eye.'.rate', $key, $prefix.' · What selling price per sale unit was agreed?', [], $meta + [
                        'entity' => 'pricing',
                        'reason' => 'No master selling price is configured; prices are never fabricated.',
                    ]);
                }
            }
        }
        return compact('checks', 'question');
    }

    /**
     * Non-blocking blank material availability advisory for internal lab jobs.
     *
     * @param array<string, array<string, mixed>> $eyes
     * @return array<string, mixed>
     */
    private function labMaterialStatus(AiPrincipal $actor, ?int $warehouseId, array $eyes): array
    {
        if (!$warehouseId) {
            return ['status' => 'unmapped_blank', 'detail' => 'Select a warehouse to check semi-finished blank availability.'];
        }
        $availability = [];
        $hasShortage = false;
        $hasMapped = false;
        foreach ($eyes as $eye => $line) {
            $family = trim((string) ($line['query'] ?? ''));
            if ($family === '') {
                continue;
            }
            $blank = Product::where('company_id', $actor->companyId)
                ->where('is_active', true)
                ->where(fn ($q) => $q->where('name', $family)->orWhere('code', $family))
                ->first(['id', 'name', 'code']);
            if (!$blank) {
                $availability[$eye] = ['status' => 'unmapped_blank', 'family' => $family];
                continue;
            }
            $hasMapped = true;
            $bal = app(InventoryAvailabilityService::class)->forProduct($blank->id, $warehouseId);
            $needed = (float) ($line['qty'] ?? 0);
            $ok = ($bal['available'] ?? 0) + 0.00005 >= max(0.0, $needed);
            if (!$ok) {
                $hasShortage = true;
            }
            $availability[$eye] = [
                'status' => $ok ? 'available' : 'shortage',
                'product_id' => $blank->id,
                'product_code' => $blank->code,
                'available' => $bal['available'] ?? 0,
                'needed' => $needed,
            ];
        }
        return [
            'status' => !$hasMapped ? 'unmapped_blank' : ($hasShortage ? 'shortage' : 'available'),
            'eyes' => $availability,
        ];
    }

    private function input(AiMediaProcessingTask $task, array $state, int $index, array $order): array
    {
        $row = $state['rows']['row-'.$index];
        $eyes = [];
        foreach (['RE', 'LE'] as $eye) {
            if (!array_filter($order[$eye] ?? [], static fn ($v) => $v !== null && $v !== '')) {
                continue;
            }
            $line = ['query' => $row['type_choice']['name'] ?? $order['type'] ?? null, 'finish' => $order['finish'] ?? null];
            foreach (['sph', 'cyl', 'axis', 'addition', 'dia', 'base_curve'] as $i => $key) {
                $line[$key] = $order[$eye][$i] ?? null;
            }
            if (isset($row['type_choice']['id']) && !isset($row['eyes'][$eye]['query'])) {
                $line['product_type_id'] = $row['type_choice']['id'];
            }
            $eyes[$eye] = ($row['eyes'][$eye] ?? []) + $line;
        }
        return [
            'mode' => 'check', 'extraction_id' => $task->extraction_id, 'route' => $row['route'] ?? $state['route'],
            'customer' => $order['customer'], 'customer_id' => $row['customer_id'],
            'remember' => !empty($row['remember']),
            'warehouse_id' => $state['warehouse_id'] ?? null, 'date' => $state['date'], 'eyes' => $eyes,
        ];
    }

    private function ask(string $field, string $key, string $message, array $options = [], array $meta = []): array
    {
        $id = hash('sha256', json_encode([$field, $key, $message, $options], JSON_THROW_ON_ERROR));
        return ['type' => 'detail'] + compact('id', 'field', 'key', 'message', 'options') + $meta;
    }

    public function answer(array &$state, array $question, string $answer): void
    {
        $this->answerWithActor($state, $question, $answer, null, null);
    }

    public function answerWithActor(array &$state, array $question, string $answer, ?AiPrincipal $actor, ?AiMediaProcessingTask $task): void
    {
        $key = $question['key'];
        $field = $question['field'];
        $value = trim($answer);
        if ($question['options']) {
            $selected = null;
            foreach ($question['options'] as $id => $text) {
                if (strcasecmp($value, (string) $id) === 0 || strcasecmp($value, $text) === 0) {
                    $selected = $id;
                    break;
                }
            }
            if ($selected === null) {
                throw ValidationException::withMessages(['answer' => 'Choose a displayed option.']);
            }
            $value = $selected;
        }
        if ($key === '') {
            if ($field === 'date') {
                validator(['date' => $value], ['date' => 'required|date_format:Y-m-d'])->validate();
            }
            $state[$field] = $value;
            return;
        }
        $row = &$state['rows'][$key];
        unset($row['remember']);
        if ($field === 'product_type') {
            $row['type_choice'] = $value === 'original' ? ['original' => true]
                : ['id' => (int) $value, 'name' => $question['types'][$value]];
            $row['revision']++;
            return;
        }
        if (str_starts_with($field, 'family.')) {
            $slot = substr($field, 7);
            if ($slot === 'confirm') {
                if ($value === 'cancel') {
                    unset($row['family_draft']);
                    $row['revision']++;
                    return;
                }
                if (!$actor || !$task) {
                    throw ValidationException::withMessages(['answer' => 'Product family proposal requires an authenticated task context.']);
                }
                $draft = $row['family_draft'];
                $depKey = 'product-family-'.$key;
                $state['dependencies'][$depKey] = [
                    'entity' => 'product',
                    'members' => [$key => (int) $row['revision']],
                    'confirmed' => true,
                ];
                app(BatchDependencies::class)->propose($actor, $task, $state, $depKey, [
                    'name' => $draft['name'],
                    'code' => strtoupper($draft['code']),
                    'unit_id' => (int) $draft['unit_id'],
                    'tax_category_id' => (int) $draft['tax_category_id'],
                    'hsn_code' => (string) $draft['hsn_code'],
                    'type' => 'standard',
                    'cost' => 0,
                    'price' => 0,
                ]);
                $row['family_proposal_id'] = $state['dependencies'][$depKey]['proposal']['id'];
                $state['dependencies'][$depKey]['members'][$key] = $row['revision'] + 1;
                unset($row['family_draft']);
                $row['revision']++;
                return;
            }
            $rules = match ($slot) {
                'name' => 'required|string|max:120',
                'code' => 'required|string|max:40',
                'hsn_code' => 'required|string|max:20',
                default => 'required|integer|min:1',
            };
            validator(['answer' => $value], ['answer' => $rules])->validate();
            $row['family_draft'][$slot] = $value;
            $row['revision']++;
            return;
        }
        [$eye, $slot] = explode('.', $field);
        $rules = match ($slot) {
            'sph', 'cyl' => ['required', 'regex:/^(?:[+-]\d{1,2}(?:\.\d{1,2})?|0(?:\.0{1,2})?)$/D'],
            'qty' => ($row['route'] ?? $state['route']) === 'stock'
                ? 'required|numeric|gt:0|max:99999|decimal:0,4' : 'required|integer|min:1|max:9999',
            'rate' => 'required|numeric|gt:0|max:99999999|decimal:0,4',
            'finish', 'query' => 'required|string|max:80',
            default => 'required',
        };
        validator(['answer' => $value], ['answer' => $rules])->validate();
        if ($slot === 'route') {
            if ($value === 'stock') {
                $row['retry_stock'][$eye] = true;
            } elseif ($value === 'create_family') {
                $row['family_draft'] = ['name' => '', 'code' => '', 'unit_id' => null, 'tax_category_id' => null, 'hsn_code' => ''];
            } else {
                $row['route'] = $value;
                foreach (array_keys($row['eyes'] ?? []) as $side) {
                    // Stock sale units, prices and identities cannot carry over to a custom job.
                    $row['eyes'][$side] = array_diff_key($row['eyes'][$side], array_flip(['identity', 'qty', 'price_source', 'rate']));
                }
            }
        } else {
            if (in_array($slot, ['query', 'identity'], true)) {
                unset($row['eyes'][$eye]['identity'], $row['eyes'][$eye]['qty'], $row['eyes'][$eye]['price_source'], $row['eyes'][$eye]['rate']);
            }
            $row['eyes'][$eye][$slot] = $value;
            if ($slot === 'rate') {
                $row['eyes'][$eye]['price_source'] = 'agreed';
            }
        }
        $row['revision']++;
    }
}
