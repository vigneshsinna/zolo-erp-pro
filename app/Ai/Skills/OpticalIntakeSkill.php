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
use App\Services\Platform\CompanyContext;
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

    /** Check the source across the sheet before any customer or catalogue question. */
    public function sourceQuestion(AiMediaProcessingTask $task, array $state, array $orders, array $links): ?array
    {
        foreach ($orders as $index => $order) {
            $key = 'row-'.$index;
            $row = $state['rows'][$key];
            $orderNum = $index + 1;
            if (isset($links[$key]) || !empty($row['deferred'])) continue;
            foreach ($this->eyes($row, $order) as $eye => $line) {
                foreach (['sph', 'cyl'] as $power) {
                    $field = $eye.'.'.$power;
                    $uncertain = !isset($row['eyes'][$eye][$power])
                        && array_intersect([$eye, $field], $order['uncertain_fields'] ?? []);
                    if ($uncertain || !OpticalPrescription::signedPower((string) $line[$power])) {
                        $options = OpticalPrescription::signOptions($line[$power]);
                        $label = strtoupper($power);
                        $message = 'Order '.$orderNum.' · '.$eye.' · '.($options
                            ? "Which {$label} value is written on the order?"
                            : "What is the verified {$label}, including its sign?");
                        return $this->ask($field, $key, $message, $options, [
                            'affected_rows' => [$orderNum],
                            'entity' => 'prescription',
                            'product_context' => ['Customer' => $order['customer'], 'Source '.$label => $order[$eye][$power === 'sph' ? 0 : 1] ?? 'Blank'],
                            'reason' => $options ? 'Check the sign above the digits. Use Other to correct the value.'
                                : 'Check the original. Enter zero only for a verified zero power.',
                            'source_ref' => ['extraction_id' => $task->extraction_id, 'rows' => [$orderNum]],
                        ]);
                    }
                }
                foreach (['axis' => 'axis', 'add' => 'addition'] as $cell => $slot) {
                    if (in_array($eye.'.'.$cell, $order['uncertain_fields'] ?? [], true) && !isset($row['eyes'][$eye][$slot])) {
                        return $this->sourceCell($task, $key, $orderNum, $eye.'.'.$slot, $line[$slot]);
                    }
                }
            }
            foreach (['type', 'finish', 'qty', 'remark'] as $cell) {
                if (in_array($cell, $order['uncertain_fields'] ?? [], true) && !isset($row['verified_source'][$cell])
                    && !($cell === 'type' && isset($row['type_choice']))) {
                    return $this->sourceCell($task, $key, $orderNum, 'source.'.$cell, $order[$cell] ?? null);
                }
            }
        }
        return null;
    }

    private function sourceCell(AiMediaProcessingTask $task, string $key, int $number, string $field, mixed $value): array
    {
        $label = str_replace(['source.', '.', 'qty'], ['', ' ', 'quantity'], $field);
        return $this->ask($field, $key, "Order {$number} · What is the correct {$label} on the original?", [], [
            'affected_rows' => [$number], 'entity' => 'source',
            'product_context' => ['Extracted value' => filled($value) ? $value : 'Blank'],
            'reason' => 'Check the original before continuing. Defer this order if you cannot verify it.',
            'source_ref' => ['extraction_id' => $task->extraction_id, 'rows' => [$number]],
        ]);
    }

    public function inspect(AiPrincipal $actor, AiMediaProcessingTask $task, array &$state, array $orders, array $links, ?array $eligibleMasters = null, bool $allowMemory = true): array
    {
        $context = app(ActionSecurity::class)->context($actor);
        $memory = $allowMemory && empty($state['cancelled']) && empty($state['paused']) && empty($state['answers_submitted'])
            ? app(\App\Ai\Services\AnswerMemoryService::class)
            : null;
        $ignored = $state['memory_ignored'] ?? [];
        $routes = ['stock' => 'Stock sale'];
        if ($actor->hasTool(OpticalLabAdapter::KEY) && app(IndustryContextResolver::class)->hasLabCapability($context)) {
            foreach (OpticalRxJobService::ROUTES as $route) {
                $routes[$route] = ucfirst(str_replace('_', ' ', $route));
            }
        }
        if ($memory && empty($state['route']) && empty($ignored['register_route:default'])) {
            $savedRoute = $memory->find($actor, \App\Ai\Services\AnswerMemoryService::SCOPE_REGISTER_ROUTE, 'default');
            if ($savedRoute && isset($routes[$savedRoute['answer_value']])) {
                $allOrderNumsForRoute = range(1, count($orders));
                $routeQuestion = $this->ask('route', '', 'How should I fulfil these orders?', $routes, [
                    'affected_rows' => $allOrderNumsForRoute, 'entity' => 'route',
                    'source_ref' => ['extraction_id' => $task->extraction_id, 'rows' => $allOrderNumsForRoute],
                ]);
                $before = \App\Ai\Conversation\BatchQuestionHistory::before($state, $routeQuestion);
                $state['route'] = $savedRoute['answer_value'];
                $memory->markUsed($actor, $savedRoute['id']);
                \App\Ai\Conversation\BatchQuestionHistory::record($state, $routeQuestion, $savedRoute['answer_value'], $before, [
                    'source' => 'answer_memory', 'memory_id' => $savedRoute['id'],
                    'memory_scope' => \App\Ai\Services\AnswerMemoryService::SCOPE_REGISTER_ROUTE, 'memory_key' => 'default',
                ]);
            }
        }
        $productAction = app(\App\Ai\Requirements\ProductSetupRequirementsProvider::class)->actionKey();
        $canCreateFamily = ($eligibleMasters === null || ($eligibleMasters['lines'] ?? null) === $productAction)
            && $actor->hasTool($productAction)
            && app(CommercialPermission::class)->allows('products-add', $context, $actor->actorId)
            && DB::table('units')->where('company_id', $actor->companyId)->where('is_active', true)->exists()
            && DB::table('tax_categories')->where('company_id', $actor->companyId)->exists();
        $question = null;
        $checks = $demand = $selectedSkus = [];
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
        // Reuse a verified receipt as a search hint only. Every eye still needs a compatible SKU.
        $approvedFamilies = [];
        foreach ($state['dependencies'] as $dep) {
            if ($dep['entity'] !== 'product' || !isset($dep['resource_id'], $dep['proposal'], $dep['code'])) continue;
            $query = $dep['family_query'] ?? '';
            if ($query !== '') $approvedFamilies[$query] = $dep['code'];
        }
        $allOrderNums = range(1, count($orders));
        foreach ($orders as $index => $order) {
            $key = 'row-'.$index;
            $orderNum = $index + 1;
            $row = $state['rows'][$key];
            if (isset($links[$key]) || !isset($row['customer_id']) || !empty($row['deferred'])) {
                continue;
            }
            if (isset($row['family_proposal_id']) && !isset($row['product_id'])) {
                $checks[$key] = ['issue' => 'Waiting for product approval.'];
                continue;
            }
            $route = $row['route'] ?? $state['route'] ?? null;
            if ($route && !isset($routes[$route])) {
                $checks[$key] = ['exception' => 'This fulfilment route is no longer available.'];
                continue;
            }
            $eyes = $this->eyes($row, $order);
            if (!$route && array_column($eyes, 'product_id')) {
                $labRoutes = array_diff_key($routes, ['stock' => true]);
                if (!$labRoutes) {
                    $checks[$key] = ['exception' => 'Lab access is no longer available for the selected SKU.'];
                    continue;
                }
                $numbers = [];
                foreach ($state['rows'] as $member => $candidate) {
                    if (!isset($links[$member]) && empty($candidate['deferred']) && empty($candidate['route'])
                        && isset($candidate['customer_id']) && array_column($candidate['eyes'] ?? [], 'product_id')) {
                        $numbers[] = 1 + (int) substr($member, 4);
                    }
                }
                sort($numbers);
                $question ??= $this->ask('lab_route', $key, 'Which lab route should handle the selected base SKU?', $labRoutes, [
                    'affected_rows' => $numbers, 'entity' => 'route',
                    'reason' => 'This SKU is a base for a custom job. Only the listed orders will use this route.',
                    'source_ref' => ['extraction_id' => $task->extraction_id, 'rows' => $numbers],
                ]);
                continue;
            }
            if ((!$route || !empty($row['sku_search'])) && $eyes) {
                if (!$question) {
                    $eye = array_key_first($row['sku_search'] ?? []) ?? array_key_first($eyes);
                    try {
                        $question = $this->skuQuestion($context, $task, $state, $orders, $links, $index, $eye, $eyes[$eye], $route ? [] : $routes, $route);
                    } catch (ValidationException $error) {
                        $checks[$key] = ['exception' => collect($error->errors())->flatten()->first()];
                    }
                }
                continue;
            }
            if (!$route) {
                $checks[$key] = ['exception' => 'No lens readings found. Check the original order.'];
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
                && !array_column($row['eyes'] ?? [], 'identity') && !array_column($row['eyes'] ?? [], 'product_id')) {
                $match = $typeMatches[$text] ??= $rules->resolveType($context, $text, $typePool);
                $exactStock = $route === 'stock' && !in_array('type', $order['uncertain_fields'] ?? [], true)
                    && DB::table('optical_lens_identities as i')->join('products as p', 'p.id', '=', 'i.product_id')
                        ->where('i.company_id', $context->companyId)->where('p.company_id', $context->companyId)
                        ->where('i.lens_form', 'finished_stock')->where('i.is_active', true)->where('p.is_active', true)
                        ->where(fn ($q) => $q->where('p.code', $text)->orWhere('i.lens_family', $text))
                        ->whereIn('i.raw_spec_json->source', ['stock_lens_sp_v1', \App\Services\Optical\StockLensFamily::SOURCE])->exists();
                if ($match['candidates'] && !$exactStock) {
                    $options = $types = [];
                    foreach (array_slice($match['candidates'], 0, 3) as $candidate) {
                        $id = $candidate['id'];
                        $types[$id] = $candidate['name'];
                        $options[$id] = $candidate['name'].' #'.$id.' · '.$candidate['reason'];
                    }
                    $options['original'] = 'Keep original text';
                    $normTypeKey = OpticalRegisterRules::key($text);
                    $siblingNums = [];
                    foreach ($orders as $sibIdx => $sibOrder) {
                        $sibKey = 'row-'.$sibIdx;
                        $sibRow = $state['rows'][$sibKey] ?? [];
                        if (!isset($links[$sibKey]) && empty($sibRow['deferred']) && !isset($sibRow['type_choice'])
                            && OpticalRegisterRules::key((string) ($sibOrder['type'] ?? '')) === $normTypeKey) {
                            $siblingNums[] = $sibIdx + 1;
                        }
                    }
                    sort($siblingNums);
                    $siblingLabel = count($siblingNums) > 1 ? 'Orders '.implode(', ', $siblingNums) : "Order {$orderNum}";
                    $typePrompt = $this->ask('product_type', $key, "{$siblingLabel} · Which product type matches “{$text}”?", $options, [
                        'affected_rows' => $siblingNums ?: [$orderNum], 'entity' => 'product_type', 'types' => $types,
                        'memory_key' => $normTypeKey,
                        'reason' => 'Confirm the type once for all matching orders before searching lenses.',
                        'source_ref' => ['extraction_id' => $task->extraction_id, 'rows' => $siblingNums ?: [$orderNum]],
                    ]);
                    $memTypeKey = \App\Ai\Services\AnswerMemoryService::SCOPE_REGISTER_TYPE.':'.$normTypeKey;
                    if ($memory && $normTypeKey !== '' && empty($ignored[$memTypeKey])) {
                        $savedType = $memory->find($actor, \App\Ai\Services\AnswerMemoryService::SCOPE_REGISTER_TYPE, $normTypeKey);
                        $savedTypeVal = $savedType['answer_value'] ?? null;
                        $matchedPoolType = $savedTypeVal && $savedTypeVal !== 'original' ? $typePool->firstWhere('id', (int) $savedTypeVal) : null;
                        if ($savedType && ($savedTypeVal === 'original' || $matchedPoolType)) {
                            $before = \App\Ai\Conversation\BatchQuestionHistory::before($state, $typePrompt);
                            $choice = $savedTypeVal === 'original' ? ['original' => true]
                                : ['id' => (int) $matchedPoolType->id, 'name' => (string) $matchedPoolType->name];
                            foreach ($siblingNums ?: [$orderNum] as $sibNum) {
                                $sibKey = 'row-'.($sibNum - 1);
                                if (isset($state['rows'][$sibKey]) && !isset($state['rows'][$sibKey]['type_choice'])) {
                                    $state['rows'][$sibKey]['type_choice'] = $choice;
                                    $state['rows'][$sibKey]['revision']++;
                                }
                            }
                            $memory->markUsed($actor, $savedType['id']);
                            \App\Ai\Conversation\BatchQuestionHistory::record($state, $typePrompt, (string) $savedTypeVal, $before, [
                                'source' => 'answer_memory', 'memory_id' => $savedType['id'],
                                'memory_scope' => \App\Ai\Services\AnswerMemoryService::SCOPE_REGISTER_TYPE, 'memory_key' => $normTypeKey,
                            ]);
                            $row = $state['rows'][$key];
                            $typeAppliedFromMemory = true;
                        }
                    }
                    if (empty($typeAppliedFromMemory)) {
                        if (!$question && $eyes) {
                            $eye = array_key_first($eyes);
                            try {
                                $sku = $this->skuQuestion($context, $task, $state, $orders, $links, $index, $eye, $eyes[$eye], [], $route);
                            } catch (ValidationException $error) {
                                $checks[$key] = ['exception' => collect($error->errors())->flatten()->first()];
                                continue;
                            }
                            if ($sku['codes']) {
                                $question = $sku;
                                continue;
                            }
                        }
                        $question ??= $typePrompt;
                        $checks[$key] = ['issue' => 'Confirm the product type.'];
                        continue;
                    }
                    unset($typeAppliedFromMemory);
                }
            }
            $input = $this->input($task, $state, $index, $order);
            $allowSetup = $canCreateFamily && empty($row['family_proposal_id']);
            // Governed missing lens family master flow (never creates a SKU per prescription).
            if (!empty($row['family_draft']) && empty($row['family_proposal_id'])) {
                if (!$allowSetup) {
                    $checks[$key] = ['exception' => 'Product setup is no longer available. Review permissions, units and tax categories.'];
                    continue;
                }
                $draft = $row['family_draft'];
                $prefix = 'Order '.$orderNum.' · '.$order['customer'].(isset($draft['eye']) ? ' · '.$draft['eye'] : '');
                $units = DB::table('units')->where('company_id', $actor->companyId)->where('is_active', true)->pluck('unit_name', 'id')->all();
                $taxes = DB::table('tax_categories')->where('company_id', $actor->companyId)->pluck('name', 'id')->all();
                if (isset($draft['unit_id']) && !isset($units[$draft['unit_id']])) unset($draft['unit_id']);
                if (isset($draft['tax_category_id']) && !isset($taxes[$draft['tax_category_id']])) unset($draft['tax_category_id']);
                if (empty($draft['name'])) {
                    $question ??= $this->ask('family.name', $key, $prefix.' · What name should I use for the new product family?', [], [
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
                    $question ??= $this->ask('family.confirm', $key, $prefix.' · Prepare “'.$draft['name'].'” ('.$draft['code'].') for approval?', [
                        'yes' => 'Prepare for approval',
                        'cancel' => 'Cancel product family setup',
                    ], [
                        'affected_rows' => [$orderNum], 'entity' => 'lens',
                        'reason' => 'Creating a product master requires explicit review and separate approval.',
                        'source_ref' => ['extraction_id' => $task->extraction_id, 'rows' => [$orderNum]],
                    ]);
                }
                if (($question['key'] ?? null) === $key) {
                    $question['entity'] = 'product_setup';
                    $question['action_key'] = $productAction;
                    $question['product_context'] = array_filter([
                        'Name' => $draft['name'], 'SKU' => $draft['code'], 'Unit' => $units[$draft['unit_id'] ?? ''] ?? null,
                        'GST' => $taxes[$draft['tax_category_id'] ?? ''] ?? null, 'HSN' => $draft['hsn_code'],
                        'Product type' => $row['type_choice']['name'] ?? null,
                    ]);
                    $question['id'] = hash('sha256', $question['id'].json_encode($question['product_context'], JSON_THROW_ON_ERROR));
                }
                $checks[$key] = ['issue' => 'Collecting missing lens family master attributes.'];
                continue;
            }

            $label = 'Order '.$orderNum.' · '.$order['customer'];
            try {
                foreach ($input['eyes'] as $eye => $line) {
                    $prefix = $label.' · '.$eye;
                    $meta = ['affected_rows' => [$orderNum], 'entity' => 'product',
                        'product_context' => $this->productContext($line, $order),
                        'source_ref' => ['extraction_id' => $task->extraction_id, 'rows' => [$orderNum]]];
                    if (!empty($row['product_search'][$eye])) {
                        $question ??= $this->ask($eye.'.query', $key, $prefix.' · Which SKU or family should I search?', [], $meta);
                        $checks[$key] = ['issue' => 'Enter a product code or family.'];
                        continue 2;
                    }
                    if ($route === 'stock' || !empty($row['custom_only'][$eye]) || empty($line['query'])) continue;
                    if ($question && !isset($line['product_id'])) {
                        $checks[$key] = ['issue' => 'Confirm the base product for '.$eye.'.'];
                        continue 2;
                    }
                    $products = app(OpticalBaseProducts::class)->candidates($context, $row['customer_id'], $eye, $line);
                    $selected = collect($products)->firstWhere('id', $line['product_id'] ?? null);
                    if ($selected) {
                        $selectedSkus[$key][$eye] = $selected['code'];
                        continue;
                    }
                    if (isset($line['product_id'])) {
                        unset($line['product_id']);
                        $products = app(OpticalBaseProducts::class)->candidates($context, $row['customer_id'], $eye, $line);
                    }
                    $family = $approvedFamilies[mb_strtolower(trim($line['query']))] ?? null;
                    if (!$products && $family) {
                        $lookup = ['query' => $family] + $line;
                        unset($lookup['product_type_id']);
                        $products = app(OpticalBaseProducts::class)->candidates($context, $row['customer_id'], $eye, $lookup);
                        if ($products) $meta['approved_family'] = $family;
                    }
                    $options = $codes = [];
                    foreach (array_slice($products, 0, 6) as $product) {
                        $id = $product['id'];
                        $codes[$id] = $product['code'];
                        $options[$id] = implode(' · ', array_filter([
                            $product['code'], $product['name'], $product['lr'],
                            filled($product['base']) ? 'Base '.$product['base'] : null,
                            filled($product['addition']) ? 'ADD '.$product['addition'] : null,
                            filled($product['dia']) ? 'Ø '.$product['dia'].' mm' : null,
                        ]));
                    }
                    $options['search'] = 'Search another SKU';
                    $options['custom'] = 'Custom Rx without a base SKU';
                    if (!$products && !$family && $allowSetup) $options['create_family'] = 'Configure missing product';
                    $prompt = $products ? 'Which base SKU should the lab use?' : 'No matching base SKU. How should I proceed?';
                    $question ??= $this->ask($eye.'.product_id', $key, $prefix.' · '.$prompt, $options, $meta + [
                        'sku_entry' => true, 'codes' => $codes, 'reason' => (count($products) > 6 ? 'Showing six candidates. Search by SKU to narrow the list. ' : '')
                            .($products ? 'Verify the finish and dimensions against the order. ' : '')
                            .'The prescription stays on the lab job. No stock is deducted.',
                    ]);
                    $checks[$key] = ['issue' => $prompt];
                    continue 2;
                }
                $review = $this->register->review($actor, $task->id, $index, $input);
                // Only a current, exact import can bypass the SKU question. Review again with
                // the identity bound to the input so stock, price and approval use the same SKU.
                $matched = false;
                if ($route === 'stock' && !array_intersect(['type', 'finish'], $order['uncertain_fields'] ?? [])) {
                    foreach ($review['choices'] ?? [] as $eye => $choices) {
                        $line = $input['eyes'][$eye];
                        if (isset($line['identity']) || count($choices) !== 1
                            || array_intersect([$eye.'.axis', $eye.'.add'], $order['uncertain_fields'] ?? [])) continue;
                        $choice = $choices[0];
                        if (empty($choice['verified_import'])) continue;
                        $family = strtoupper($choice['spec']['lens_family']);
                        $query = strtoupper(trim((string) $line['query']));
                        $finish = strtoupper(trim((string) $line['finish']));
                        if (!in_array($query, [strtoupper($choice['code']), $family], true)
                            || ($finish !== '' && !in_array($finish, explode('-', $family), true))) continue;
                        $input['eyes'][$eye]['identity'] = $choice['id'];
                        $matched = true;
                    }
                }
                if ($matched) $review = $this->register->review($actor, $task->id, $index, $input);
            } catch (ValidationException $e) {
                $checks[$key] = ['exception' => collect($e->errors())->flatten()->first()];
                continue;
            }
            $checks[$key] = ['issue' => $review['questions'][0] ?? null, 'preview' => $review['preview'] ?? null];
            foreach ($review['choices'] ?? [] as $eye => $choices) {
                $selected = collect($choices)->firstWhere('id', $input['eyes'][$eye]['identity'] ?? null);
                if ($selected) $selectedSkus[$key][$eye] = $selected['code'];
            }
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
                $whPrompt = $this->ask('warehouse_id', '', 'Which warehouse should I use?', $warehouses, [
                    'affected_rows' => $allOrderNums, 'entity' => 'warehouse',
                    'reason' => 'Stock availability and dispatch routing depend on the active warehouse.',
                    'source_ref' => ['extraction_id' => $task->extraction_id, 'rows' => $allOrderNums],
                ]);
                if ($memory && empty($ignored['register_warehouse:default'])) {
                    $savedWh = $memory->find($actor, \App\Ai\Services\AnswerMemoryService::SCOPE_REGISTER_WAREHOUSE, 'default');
                    if ($savedWh && isset($warehouses[(int) $savedWh['answer_value']])) {
                        $before = \App\Ai\Conversation\BatchQuestionHistory::before($state, $whPrompt);
                        $state['warehouse_id'] = (int) $savedWh['answer_value'];
                        $memory->markUsed($actor, $savedWh['id']);
                        \App\Ai\Conversation\BatchQuestionHistory::record($state, $whPrompt, (string) $savedWh['answer_value'], $before, [
                            'source' => 'answer_memory', 'memory_id' => $savedWh['id'],
                            'memory_scope' => \App\Ai\Services\AnswerMemoryService::SCOPE_REGISTER_WAREHOUSE, 'memory_key' => 'default',
                        ]);
                        $input['warehouse_id'] = $state['warehouse_id'];
                        try {
                            $review = $this->register->review($actor, $task->id, $index, $input);
                        } catch (ValidationException $e) {
                            $checks[$key] = ['exception' => collect($e->errors())->flatten()->first()];
                            continue;
                        }
                    } else {
                        $question ??= $whPrompt;
                        continue;
                    }
                } else {
                    $question ??= $whPrompt;
                    continue;
                }
            }
            foreach ($input['eyes'] as $eye => $line) {
                $prefix = $label.' · '.$eye;
                $meta = [
                    'affected_rows' => [$orderNum],
                    'source_ref' => ['extraction_id' => $task->extraction_id, 'rows' => [$orderNum]],
                ];
                // Fuzzy or unverified matches always require explicit lens selection.
                if ($route === 'stock' && isset($review['choices'][$eye])
                    && !collect($review['choices'][$eye])->firstWhere('id', $line['identity'] ?? null)) {
                    $meta['product_context'] = $this->productContext($line, $order);
                    $choices = $codes = [];
                    foreach ($review['choices'][$eye] ?? [] as $lens) {
                        $codes[$lens['id']] = $lens['code'];
                        $choices[$lens['id']] = implode(' · ', array_filter([$lens['code'], $lens['name'],
                            $lens['spec']['coating'], $lens['spec']['lens_material'], $lens['unit']]));
                    }
                    if ($choices) {
                        $choices['search'] = 'Search another SKU';
                        $question ??= $this->ask($eye.'.identity', $key, $prefix.' · Which stock SKU matches this lens?', $choices, $meta + [
                            'entity' => 'product', 'sku_entry' => true, 'codes' => $codes,
                            'reason' => 'Verify the SKU and finish before checking quantity and price.',
                        ]);
                    } elseif (count($routes) > 1 || $allowSetup) {
                        $alternatives = ['stock' => 'Correct the stock search'] + $routes;
                        $baseProducts = [];
                        if (!$question && count($routes) > 1) {
                            $baseProducts = app(OpticalBaseProducts::class)->candidates($context, $row['customer_id'], $eye, $line);
                        }
                        if ($baseProducts) {
                            $meta['product_context']['Possible lab SKUs'] = implode(', ', array_slice(array_column($baseProducts, 'code'), 0, 6))
                                .(count($baseProducts) > 6 ? '…' : '');
                        } elseif ($family = $approvedFamilies[mb_strtolower(trim((string) $line['query']))] ?? null) {
                            $meta['product_context']['Approved family'] = $family;
                        } elseif ($allowSetup) {
                            $alternatives['create_family'] = 'Configure missing product';
                        }
                        $question ??= $this->ask($eye.'.route', $key, $prefix.' · No matching stock lens. How should I handle this order?', $alternatives, $meta + [
                            'entity' => 'product', 'sku_entry' => true,
                            'reason' => $baseProducts ? 'Choose a lab route to review existing base SKUs. They cannot be sold as finished stock.'
                                : 'Only registered finished lenses qualify for stock. A new family still needs stock registration or a custom Rx job.',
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
        foreach ($selectedSkus as $key => $codes) {
            $checks[$key]['product_codes'] = $codes;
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
            $blanks = Product::where('company_id', $actor->companyId)
                ->where('is_active', true)
                ->when(isset($line['product_id']), fn ($q) => $q->whereKey($line['product_id']),
                    fn ($q) => $q->where(fn ($q) => $q->where('name', $family)->orWhere('code', $family)))
                ->limit(2)->get(['id', 'name', 'code']);
            $blank = $blanks->count() === 1 ? $blanks->first() : null;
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
        $eyes = $this->eyes($row, $order);
        return [
            'mode' => 'check', 'extraction_id' => $task->extraction_id, 'route' => $row['route'] ?? $state['route'],
            'customer' => $order['customer'], 'customer_id' => $row['customer_id'],
            'remember' => !empty($row['remember']),
            'warehouse_id' => $state['warehouse_id'] ?? null, 'date' => $state['date'], 'eyes' => $eyes,
        ];
    }

    private function eyes(array $row, array $order): array
    {
        $eyes = [];
        foreach (['RE', 'LE'] as $eye) {
            if (!array_filter($order[$eye] ?? [], static fn ($v) => $v !== null && $v !== '')) {
                continue;
            }
            $line = ['query' => $row['type_choice']['name'] ?? $order['type'] ?? null, 'finish' => $order['finish'] ?? null];
            foreach (['sph', 'cyl', 'axis', 'addition', 'dia', 'base_curve'] as $i => $key) {
                $raw = $order[$eye][$i] ?? null;
                $line[$key] = in_array($key, ['sph', 'cyl', 'addition'], true) ? OpticalPrescription::reading($raw) : $raw;
            }
            if (isset($row['type_choice']['id']) && !isset($row['eyes'][$eye]['query'])) {
                $line['product_type_id'] = $row['type_choice']['id'];
            }
            $eyes[$eye] = ($row['eyes'][$eye] ?? []) + $line;
        }
        return $eyes;
    }

    private function skuQuestion(CompanyContext $context, AiMediaProcessingTask $task, array $state, array $orders,
        array $links, int $index, string $eye, array $line, array $routes, ?string $route = null): array
    {
        $key = 'row-'.$index;
        $row = $state['rows'][$key];
        $line['query'] = $row['sku_search'][$eye] ?? $line['query'];
        $choices = app(OpticalSkuMatcher::class)->choices($context, $row['customer_id'], $eye, $line,
            !$route || $route === 'stock', $route ? $route !== 'stock' : count($routes) > 1);
        $codes = array_map(fn ($item) => $item['code'], $choices);
        $options = array_map(fn ($item) => $item['label'], $choices);
        $numbers = [$index + 1];
        // Reuse only within a customer's identical request. Different eyes and prescriptions stay independent.
        foreach ($orders as $i => $other) {
            $otherKey = 'row-'.$i;
            $sibling = $state['rows'][$otherKey];
            if ($i <= $index || isset($links[$otherKey]) || !empty($sibling['deferred'])
                || isset($sibling['family_proposal_id']) || !empty($sibling['family_draft'])
                || ($sibling['customer_id'] ?? null) !== $row['customer_id']
                || ($sibling['route'] ?? $state['route'] ?? null) !== $route) continue;
            $otherEyes = $this->eyes($sibling, $other);
            if (isset($sibling['sku_search'][$eye], $otherEyes[$eye])) $otherEyes[$eye]['query'] = $sibling['sku_search'][$eye];
            if (($otherEyes[$eye] ?? null) === $line && !array_column($otherEyes, 'product_id')
                && !array_column($otherEyes, 'identity')) $numbers[] = $i + 1;
        }
        $label = (count($numbers) === 1 ? 'Order ' : 'Orders ').implode(', ', $numbers).' · '.$orders[$index]['customer'].' · '.$eye;
        $prompt = $codes ? 'Which SKU should I use?' : 'No compatible SKU found. Enter a code or family to search.';
        return $this->ask($eye.'.sku', $key, $label.' · '.$prompt, $options + $routes, [
            'affected_rows' => $numbers, 'entity' => 'product', 'sku_entry' => true, 'codes' => $codes,
            'route_options' => $routes,
            'product_context' => $this->productContext($line, $orders[$index]),
            'reason' => 'Choose a compatible SKU or enter its code. A lab base requires a separate lab route.',
            'source_ref' => ['extraction_id' => $task->extraction_id, 'rows' => $numbers],
        ]);
    }

    private function selectSku(AiPrincipal $actor, AiMediaProcessingTask $task, array &$state, array $q, string $answer): void
    {
        [$eye] = explode('.', $q['field']);
        $current = $state['rows'][$q['key']];
        $route = $current['route'] ?? $state['route'] ?? null;
        if (!str_starts_with($answer, 'sku:')) {
            $answer = array_search($answer, $q['options'], true) ?: $answer;
        }
        $code = $q['codes'][$answer] ?? null;
        $selection = $code !== null ? $answer : null;
        if (!$selection) {
            $code = trim(preg_replace('/^sku:/i', '', $answer));
            validator(['sku' => $code], ['sku' => ['required', 'string', 'max:80', 'not_regex:/[<>]/']])->validate();
            $order = $task->extraction->extracted_json['optical_orders'][(int) substr($q['key'], 4)];
            $line = $this->eyes($current, ($current['verified_source'] ?? []) + $order)[$eye];
            $line['query'] = $code;
            $choices = app(OpticalSkuMatcher::class)->choices(app(ActionSecurity::class)->context($actor),
                $current['customer_id'], $eye, $line, !$route || $route === 'stock',
                $route ? $route !== 'stock' : count($q['route_options'] ?? []) > 1);
            $exact = array_filter($choices, static fn ($item) => strcasecmp($item['code'], $code) === 0);
            if (count($exact) === 1) {
                $selection = array_key_first($exact);
                $code = $exact[$selection]['code'];
            } elseif (!$choices) {
                throw ValidationException::withMessages(['answer' => 'No compatible SKU found. Check the code, eye and prescription or enter a family name.']);
            }
        }
        foreach ($q['affected_rows'] as $number) {
            $row = &$state['rows']['row-'.($number - 1)];
            if (!$selection) {
                $row['sku_search'][$eye] = $code;
            } else {
                [$kind, $id] = explode(':', $selection);
                $stock = $kind === 'stock';
                if ($stock) $row['route'] = 'stock';
                unset($row['sku_search'][$eye], $row['product_search'][$eye], $row['custom_only'][$eye],
                    $row['eyes'][$eye]['identity'], $row['eyes'][$eye]['product_id'], $row['eyes'][$eye]['qty'],
                    $row['eyes'][$eye]['price_source'], $row['eyes'][$eye]['rate']);
                $row['eyes'][$eye]['query'] = $code;
                $row['eyes'][$eye][$stock ? 'identity' : 'product_id'] = (int) $id;
            }
            unset($row['remember']);
            $row['revision']++;
            unset($row);
        }
    }

    private function productContext(array $line, array $order): array
    {
        return array_filter([
            'Source' => $order['type'] ?? null,
            'Search' => ($line['query'] ?? null) !== ($order['type'] ?? null) ? $line['query'] : null,
            'Finish' => $line['finish'], 'SPH' => $line['sph'], 'CYL' => $line['cyl'],
            'Axis' => $line['axis'], 'ADD' => $line['addition'], 'Diameter' => $line['dia'], 'Base' => $line['base_curve'],
        ], static fn ($value) => filled($value));
    }

    private function ask(string $field, string $key, string $message, array $options = [], array $meta = []): array
    {
        $id = hash('sha256', json_encode([$field, $key, $message, $options, $meta['product_context'] ?? null], JSON_THROW_ON_ERROR));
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
        if (!empty($question['sku_entry']) && (str_starts_with($value, 'sku:') || str_ends_with($field, '.sku'))) {
            abort_unless($actor && $task, 409);
            $this->selectSku($actor, $task, $state, $question, $value);
            return;
        }
        if (($question['entity'] ?? null) === 'prescription') {
            $value = OpticalPrescription::reading($value);
            if (!OpticalPrescription::signedPower($value)) {
                throw ValidationException::withMessages(['answer' => 'Enter the signed power or a verified zero.']);
            }
        } elseif ($question['options']) {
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
        if ($field === 'lab_route') {
            foreach ($question['affected_rows'] as $number) {
                $member = 'row-'.($number - 1);
                $state['rows'][$member]['route'] = $value;
                $state['rows'][$member]['revision']++;
            }
            return;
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
        if (($question['entity'] ?? null) === 'source') {
            [$part, $slot] = explode('.', $field);
            $rule = match ($slot) {
                'axis' => 'required|integer|min:0|max:180',
                'addition' => 'required|numeric|min:0|max:50|decimal:0,2',
                'qty' => 'required|numeric|gt:0|max:99999|decimal:0,4',
                'remark' => 'required|string|max:250',
                'type', 'finish' => 'required|string|max:80',
            };
            validator(['answer' => $value], ['answer' => $rule])->validate();
            if ($part === 'source') {
                // Sheet quantity is evidence only. Sale units and per-eye quantities still need confirmation.
                $row['verified_source'][$slot] = $value;
            } else {
                $row['eyes'][$part][$slot] = $value;
            }
            $row['revision']++;
            return;
        }
        if ($field === 'product_type') {
            $choice = $value === 'original' ? ['original' => true]
                : ['id' => (int) $value, 'name' => $question['types'][$value]];
            $affected = $question['affected_rows'] ?? [];
            if (count($affected) > 1) {
                foreach ($affected as $orderNum) {
                    $sibKey = 'row-'.($orderNum - 1);
                    if ($sibKey !== $key && isset($state['rows'][$sibKey]) && !isset($state['rows'][$sibKey]['type_choice'])) {
                        $state['rows'][$sibKey]['type_choice'] = $choice;
                        $state['rows'][$sibKey]['revision']++;
                    }
                }
            }
            $row['type_choice'] = $choice;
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
                    'eye' => $draft['eye'] ?? null,
                    'code' => strtoupper($draft['code']),
                    'family_query' => $draft['family_query'] ?? '',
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
                ] + (isset($row['type_choice']['id']) ? ['product_type_id' => $row['type_choice']['id']] : []));
                $row['family_proposal_id'] = $state['dependencies'][$depKey]['proposal']['id'];
                $state['dependencies'][$depKey]['members'][$key] = $row['revision'] + 1;
                unset($row['family_draft']);
                $row['revision']++;
                return;
            }
            $rules = match ($slot) {
                'name' => 'required|string|max:120',
                'code' => ['required', 'string', 'max:40', 'not_regex:/[<>]/'],
                'hsn_code' => 'required|string|max:20',
                default => 'required|integer|min:1',
            };
            validator(['answer' => $value], ['answer' => $rules])->validate();
            if ($slot === 'hsn_code') {
                app(\App\Services\Tax\GstSetupService::class)->validateCode($value, 'hsn');
            }
            if ($slot === 'code' && $actor && Product::where('company_id', $actor->companyId)->where('code', strtoupper($value))->exists()) {
                throw ValidationException::withMessages(['answer' => 'That SKU already exists. Choose another code.']);
            }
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
        if (in_array($slot, ['identity', 'product_id', 'route'], true) && in_array($value, ['search', 'stock'], true)) {
            $row['product_search'][$eye] = true;
        } elseif (in_array($slot, ['product_id', 'route'], true) && $value === 'create_family') {
            $query = $question['product_context']['Search'] ?? $question['product_context']['Source'] ?? '';
            $row['family_draft'] = ['eye' => $eye, 'family_query' => mb_strtolower(trim($query)), 'name' => '', 'code' => '', 'unit_id' => null, 'tax_category_id' => null, 'hsn_code' => ''];
        } elseif ($slot === 'product_id' && $value === 'custom') {
            unset($row['eyes'][$eye]['product_id']);
            $row['custom_only'][$eye] = true;
        } elseif ($slot === 'route') {
            $row['route'] = $value;
            foreach (array_keys($row['eyes'] ?? []) as $side) {
                // Stock sale units, prices and identities cannot carry over to a custom job.
                $row['eyes'][$side] = array_diff_key($row['eyes'][$side], array_flip(['identity', 'qty', 'price_source', 'rate']));
            }
        } else {
            if (in_array($slot, ['query', 'identity', 'product_id', 'sph', 'cyl'], true)) {
                unset($row['product_search'][$eye], $row['eyes'][$eye]['product_id'], $row['custom_only'][$eye]);
                unset($row['eyes'][$eye]['identity'], $row['eyes'][$eye]['qty'], $row['eyes'][$eye]['price_source'], $row['eyes'][$eye]['rate']);
            }
            if ($slot === 'product_id' && isset($question['approved_family'])) {
                $row['eyes'][$eye]['query'] = $question['approved_family'];
            }
            $row['eyes'][$eye][$slot] = $value;
            if ($slot === 'rate') {
                $row['eyes'][$eye]['price_source'] = 'agreed';
            }
        }
        $row['revision']++;
    }
}
