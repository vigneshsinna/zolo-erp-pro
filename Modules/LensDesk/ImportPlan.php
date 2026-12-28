<?php

declare(strict_types=1);

namespace Modules\LensDesk;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\SalesOrder;
use App\Models\Supplier;
use App\Models\Unit;
use App\Services\Commercial\OrderLifecycleService;
use App\Services\Commercial\PurchaseReceiptService;
use App\Services\Optical\OpticalSpecNormalizer as Rx;
use App\Services\Platform\CompanyContext;
use App\Support\LedgerAmount;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ImportPlan
{
    private array $errors = [];

    private function requireMatch(bool $ok, string $message): void
    {
        if (!$ok) {
            throw ValidationException::withMessages(['match' => $message]);
        }
    }

    private function power(string $value, bool $addition): string
    {
        if ($value === '' && $addition) {
            return '';
        }
        $this->requireMatch((bool) preg_match('/^\d{1,2}(\.\d{1,2})?$/D', $value), 'Invalid base or addition.');
        $n = LedgerAmount::units($value);
        $this->requireMatch($addition ? $n >= 7500 && $n <= 40000 && $n % 2500 === 0 : $n <= 200000,
            'Base must be 0–20. Addition must be 0.75–4 in quarter steps.');
        return substr(LedgerAmount::decimal($n), 0, -2);
    }

    public function build(CompanyContext $ctx, array $input, bool $lock = false): array
    {
        $kind = $input['kind'];
        $receiving = in_array($kind, ['blank','finished','restock'], true);
        $this->errors = [];
        $plan = $seen = [];
        if ($receiving) {
            $this->requireMatch(Supplier::forCompany($ctx)->whereKey($input['supplier'])->where('is_active',true)->exists(),
                'Select an active supplier.');
            $bill = Purchase::visibleIn($ctx)->where('reference_no', $input['bill'])
                ->where('branch_id',$ctx->branchId)->where('financial_year_id',$ctx->financialYearId)
                ->where('warehouse_id', $input['warehouse'])->where('supplier_id', $input['supplier'])
                ->whereNotNull('posted_at')->whereNull('reversed_at')->when($lock, fn ($q) => $q->lockForUpdate())->get();
            $this->requireMatch($bill->count() === 1, 'Select one active posted supplier bill for this warehouse and supplier.');
            $bill = $bill->first();
            $billLines = $bill->productPurchases()->forCompany($ctx)->whereColumn('qty','>','recieved')
                ->when($lock, fn ($q) => $q->lockForUpdate())->get()->groupBy('product_id');
        }
        if (in_array($kind, ['master','prices'], true)) {
            $products = Product::forCompany($ctx)->where('is_active', true)
                ->whereIn('code', array_column($input['rows'], $kind === 'master' ? 5 : 1))
                ->get()->groupBy('code');
        }
        if ($kind === 'prices') {
            $customers = Customer::forCompany($ctx)->where('is_active', true)
                ->whereIn('id', array_column($input['rows'], 0))->pluck('name','id');
        }
        foreach ($input['rows'] as $num => $r) {
            try {
                if ($kind === 'prices') {
                    [$customer,$code,$rate,$start,$end] = $r;
                    $product = $products->get($code);
                    $this->requireMatch(ctype_digit($customer) && isset($customers[$customer]) && $product?->count() === 1,
                        'Unknown customer or ambiguous product code.');
                    $product = $product->first();
                    $product->assertAllowedOnBill('sale','sku');
                    validator(['rate'=>$rate,'starts'=>$start,'ends'=>$end], [
                        'rate'=>['required','regex:/^\d{1,8}(\.\d{1,4})?$/D'],
                        'starts'=>'required|date_format:Y-m-d','ends'=>'required|date_format:Y-m-d|after_or_equal:starts',
                    ])->validate();
                    $key = $customer.'-'.$product->id;
                    foreach ($seen[$key] ?? [] as [$from,$to]) {
                        $this->requireMatch($start > $to || $end < $from, 'Overlapping dates in file.');
                    }
                    $seen[$key][] = [$start,$end];
                    $this->requireMatch(!Access::table('customer_prices', $ctx)->where('customer_id',$customer)
                        ->where('product_id',$product->id)->where('starts','<=',$end)->where('ends','>=',$start)->exists(),
                        'An existing rate overlaps these dates.');
                    $plan[] = ['customer_id'=>$customer,'product_id'=>$product->id,'starts'=>$start,'ends'=>$end,
                        'rate'=>LedgerAmount::decimal(LedgerAmount::units($rate)), 'label'=>$customers[$customer].' / '.$code];
                    continue;
                }
                if ($kind === 'restock') {
                    [$code,$qty] = $r;
                    $products = Product::forCompany($ctx)->forBill('purchase')->where('is_active',true)
                        ->where('code',$code)->where('type','standard')->limit(2)->get();
                    $this->requireMatch($products->count() === 1, 'Choose an active stock SKU using its exact code.');
                    $product = $products->first();
                    $itemId = null;
                } elseif ($kind === 'finished') {
                    [$orderRef,$itemId,$brand,$lens,$eye,$sph,$cyl,$axis,$add,$qty] = $r;
                    $this->requireMatch(ctype_digit($itemId) && $qty === '1', 'Use one piece per saved order eye.');
                    $link = Access::table('order_lines', $ctx)->where('branch_id',$ctx->branchId)
                        ->where('item_id',$itemId)->where('source','third-party')->where('supplier_id',$bill->supplier_id)
                        ->where('eye',$eye)->first();
                    $this->requireMatch($link && !Access::table('receipt_links',$ctx)->where('item_id',$itemId)->exists(),
                        'This eye is not pending for the supplier.');
                    $order = SalesOrder::visibleIn($ctx)->where('reference_no',$orderRef)->where('warehouse_id',$bill->warehouse_id)
                        ->where('financial_year_id',$ctx->financialYearId)->whereIn('status',['open','partial'])
                        ->when($lock, fn ($q) => $q->lockForUpdate())->find($link->order_id);
                    $this->requireMatch($order !== null, 'Order or warehouse mismatch.');
                    $item = collect(app(OrderLifecycleService::class)->remaining('sale',$order->id,$ctx)['items'])
                        ->firstWhere('order_item_id', (int) $itemId);
                    $this->requireMatch($item && $item['remaining_qty'] == 0.5 && $item['remaining_delivery_qty'] == 0.5,
                        'Order eye is no longer open.');
                    $spec = $item['optical_spec_json'];
                    $this->requireMatch(empty($item['variant_id']) && empty($item['product_batch_id']) && empty($item['batch_no']),
                        'Tracked order lines require manual ERP review.');
                    $product = Product::forCompany($ctx)->where('name',$lens)->find($item['product_id']);
                    $this->requireMatch($product && ($spec['prescription_json']['brand_name'] ?? '') === $brand,
                        'Product or brand mismatch. Rebranding requires a reviewed conversion.');
                    $expected = ['lr'=>$eye,'sph'=>Rx::normalizePower($sph),'cyl'=>Rx::normalizePower($cyl),
                        'axis'=>Rx::normalizeAxis($axis),'addition'=>Rx::normalizePower($add)];
                    foreach ($expected as $key => $value) {
                        $this->requireMatch(($spec[$key] ?? null) === $value, 'Order Rx mismatch for '.$key);
                    }
                    $this->requireMatch(LedgerAmount::units($item['qty_base']) === 10000, 'One eye must convert to one base piece.');
                } else {
                    [$brand,$lens,$base,$add,$eye,$last] = $r;
                    $this->requireMatch($brand !== '' && mb_strlen($brand)<=60 && $lens !== '' && mb_strlen($lens)<=100
                        && in_array($eye,['R','L'],true), 'Provide brand, product and R or L.');
                    $identity = ['brand'=>mb_strtoupper($brand),'lens'=>mb_strtoupper($lens),
                        'base'=>$this->power($base,false),'addition'=>$this->power($add,true),'eye'=>$eye];
                    $sku = Access::table('skus',$ctx)->where($identity)->first();
                    if ($kind === 'master') {
                        $matches = $products->get($last);
                        $this->requireMatch($matches?->count() === 1, 'Unknown or ambiguous ERP SKU.');
                        $product = $matches->first();
                        $product->assertAllowedOnBill('purchase','sku');
                        $key = json_encode($identity);
                        $this->requireMatch(!$sku && !isset($seen[$key]) && !isset($seen[$product->id])
                            && !Access::table('skus',$ctx)->where('product_id',$product->id)->exists(),
                            'Each optical identity requires its own unused ERP SKU.');
                        $seen[$key] = $seen[$product->id] = true;
                        $plan[] = $identity + ['product_id'=>$product->id,'label'=>$last];
                        continue;
                    }
                    $this->requireMatch((bool) $sku, 'Map this blank in the SKU master first.');
                    $product = Product::forCompany($ctx)->where('is_active',true)->find($sku->product_id);
                    $this->requireMatch((bool) $product, 'Inactive SKU.');
                    $qty = $last;
                    $itemId = null;
                }
                $this->requireMatch((bool) preg_match('/^[1-9]\d{0,7}$/D',$qty), 'Use whole positive pieces.');
                $matches = $billLines->get($product->id, collect());
                if ($kind === 'finished') {
                    $matches = $matches->filter(function ($line) use ($expected, $spec) {
                        if (Rx::normalizeDia($line->dia) !== ($spec['dia'] ?? null)
                            || Rx::normalizePower($line->base) !== ($spec['base'] ?? null)) {
                            return false;
                        }
                        foreach ($expected as $key => $value) {
                            if ($key === 'lr') {
                                if ($line->lr !== $value) return false;
                            } elseif (($key === 'axis' ? Rx::normalizeAxis($line->axis) : Rx::normalizePower($line->$key)) !== $value) {
                                return false;
                            }
                        }
                        return true;
                    });
                }
                $this->requireMatch($matches->count() === 1, 'Expected one matching unreceived bill line. Check Rx and SKU.');
                $line = $matches->first();
                if ($kind !== 'finished') {
                    $this->requireMatch(!$line->lr && $line->sph === null && $line->cyl === null
                        && empty($line->stock_details_json['optical_spec']) && empty($line->stock_details_json['prescription_json']),
                        'Use the matching order eye for prescription stock.');
                }
                $this->requireMatch(!isset($seen[$line->id]) && LedgerAmount::units($line->qty) - LedgerAmount::units($line->recieved) >= LedgerAmount::units($qty),
                    'Duplicate or excess receipt.');
                $seen[$line->id] = true;
                $this->requireMatch($line->purchase_unit_id == $product->unit_id && Unit::forCompany($ctx)->whereKey($product->unit_id)
                    ->whereIn('unit_code',['pc','pcs','piece','pieces','nos'])->exists(), 'Receipt must use verified base pieces.');
                $this->requireMatch(!$line->variant_id && !$line->product_batch_id && empty($line->stock_details_json['batch'])
                    && empty($line->stock_details_json['variant_id']) && empty($line->stock_details_json['product_batch_id'])
                    && empty($line->stock_details_json['stock_identity_id']), 'Tracked variants and lots require manual ERP review.');
                $plan[] = ['purchase_id'=>$bill->id,'purchase_line_id'=>$line->id,'item_id'=>$itemId,
                    'quantity'=>$qty,'label'=>$product->code,'unit_cost'=>$line->net_unit_cost,'bill_value'=>$line->valuation_amount];
            } catch (ValidationException $e) {
                $this->errors['row'.$num] = 'Row '.$num.' — '.collect($e->errors())->flatten()->first();
            }
        }
        if ($this->errors) {
            throw ValidationException::withMessages($this->errors);
        }
        return $plan;
    }

    public function commit(CompanyContext $ctx, array $data, array $plan, string $id, int $actor): void
    {
        $stamp = ['company_id'=>$ctx->companyId,'created_at'=>now(),'updated_at'=>now()];
        if (in_array($data['kind'], ['prices','master'], true)) {
            $table = $data['kind'] === 'prices' ? 'customer_prices' : 'skus';
            foreach (array_chunk($plan, 250) as $chunk) {
                DB::table('lens_desk_'.$table)->insert(array_map(static function ($row) use ($stamp,$actor) {
                    unset($row['label']);
                    return $row + $stamp + ['user_id'=>$actor];
                }, $chunk));
            }
            return;
        }
        $purchase = Purchase::visibleIn($ctx)->findOrFail($plan[0]['purchase_id']);
        // All portions and their movement links share the outer transaction.
        foreach (array_chunk($plan, 500) as $n => $part) {
            $items = array_map(fn ($r) => ['line_id'=>$r['purchase_line_id'],'qty'=>$r['quantity']], $part);
            app(PurchaseReceiptService::class)->receive($purchase, [
                'business_date'=>$data['date'],'items'=>$items,
            ], "lensdesk:$id:$n", $ctx);
            foreach ($part as $row) {
                unset($row['label'],$row['unit_cost'],$row['bill_value']);
                DB::table('lens_desk_receipt_links')->insert($stamp + $row + ['branch_id'=>$ctx->branchId,'import_id'=>$id]);
            }
        }
    }
}
