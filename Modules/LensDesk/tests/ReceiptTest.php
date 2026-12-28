<?php

declare(strict_types=1);

namespace Modules\LensDesk\Tests;

use App\Services\Commercial\PurchaseApplicationService;
use App\Services\Commercial\PurchaseCommand;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\LensDesk\ImportPlan;
use Tests\Support\CommercialTestCase;

final class ReceiptTest extends CommercialTestCase
{
    public function test_desk_finished_receipt_matches_the_order_eye_and_bill(): void
    {
        self::assertSame('1', getenv('ERP_TEST_MYSQL'));
        self::assertStringStartsWith('zolo_test_', DB::connection()->getDatabaseName());
        (require dirname(__DIR__).'/migrations/2026_12_26_000001_create_lens_desk_tables.php')->up();
        (require database_path('migrations/2026_11_27_000100_add_optical_spec_columns_to_commercial_order_items.php'))->up();
        $ctx = $this->context();
        $product = $this->stock(0);
        DB::table('units')->insert(['id'=>2,'name'=>'Pair','unit_code'=>'pair','company_id'=>$ctx->companyId]);
        DB::table('product_uom_conversions')->insert(['company_id'=>$ctx->companyId,'product_id'=>$product->id,'from_uom_id'=>2,
            'to_uom_id'=>1,'factor'=>2,'rounding_scale'=>4]);
        $product->forceFill(['unit_id'=>1,'purchase_unit_id'=>1,'sale_unit_id'=>2])->save();
        $rx = ['product_id'=>$product->id,'lr'=>'R','sph'=>'-2.00','cyl'=>'-0.50','axis'=>'90'];
        $order = app(\App\Services\Commercial\OrderLifecycleService::class)->createSale(
            $this->saleData($product,['items'=>[$rx + ['sale_unit_id'=>2,'qty'=>0.5,'net_unit_price'=>420,
                'prescription_json'=>['brand_name'=>'LB']]]]),'rx-test-order',$ctx,1
        );
        $item = $order->items->sole();
        DB::table('lens_desk_order_lines')->insert(['company_id'=>$ctx->companyId,'branch_id'=>$ctx->branchId,
            'source'=>'third-party','order_id'=>$order->id,'item_id'=>$item->id,'eye'=>'R','supplier_id'=>1,
            'pair_rate'=>420,'price_source'=>'catalog']);
        // Same catalog product but a different prescription, already received on a separate bill.
        $other = $this->purchaseData($product, ['status'=>1, 'items'=>[[
            'product_id'=>$product->id,'qty'=>1,'net_unit_cost'=>5,'purchase_unit_id'=>1,'lr'=>'L','sph'=>'+3.00',
        ]]]);
        app(PurchaseApplicationService::class)->create(new PurchaseCommand($other,'unrelated-stock',1,$ctx));
        $data = $this->purchaseData($product, ['status'=>2, 'items'=>[$rx + [
            'qty'=>1,'net_unit_cost'=>5,'received_qty'=>0,'purchase_unit_id'=>1,
        ]]]);
        $bill = app(PurchaseApplicationService::class)->create(new PurchaseCommand($data,'rx-bill',1,$ctx));
        self::assertEquals(0, $bill->productPurchases()->sole()->recieved);
        self::assertEquals(1, $product->fresh()->qty);
        $gate = getenv('LENS_DESK_RECEIPT_GATE') === '1';
        if ($gate) {
            \Illuminate\Support\Facades\Schema::table('warehouses', fn ($t) => $t->boolean('is_active')->default(true));
            foreach (['2026_10_13_000004_create_optech_dc_and_grn_tables',
                '2026_10_17_000007_post_material_documents_physically',
                '2026_10_18_000011_add_material_item_variants'] as $migration) {
                (require database_path("migrations/$migration.php"))->up();
            }
            \App\Models\Accounting\ChartOfAccount::forceCreate(['company_id'=>$ctx->companyId,'code'=>'GDNI',
                'name'=>'goods_delivered_not_invoiced','type'=>'asset','sub_type'=>'goods_delivered_not_invoiced']);
            app(\App\Services\Accounting\SemanticAccountResolver::class)->seedCompany($ctx->companyId);
            DB::table('lens_desk_settings')->insert(['company_id'=>$ctx->companyId,'enabled'=>true,'receiving'=>true]);
            request()->attributes->set("industry_profile_key_{$ctx->companyId}_b_{$ctx->branchId}",'opticals');
            $probe = function (string $stage) use ($ctx,$rx,$order,$item,$product): array {
                $results = [];
                foreach (['linked','direct','dispatch','missing','backdated'] as $path) {
                    DB::beginTransaction();
                    try {
                        $before = $product->fresh()->qty;
                        if ($path === 'dispatch') {
                            $response = $this->postJson('/delivery-challans', [
                                'customer_id'=>1,'warehouse_id'=>1,'purpose'=>'approval','challan_date'=>'2026-10-04',
                                'sales_order_id'=>$order->id,'order_item_id'=>[$item->id],'product_id'=>[$product->id],
                                'unit_id'=>[2],'qty'=>[0.5],'rate'=>[420],
                            ]);
                        } else {
                            $line = $rx + ['sale_unit_id'=>2,'qty'=>0.5,'net_unit_price'=>420];
                            $header = ['business_date'=>'2026-10-04'];
                            if ($path === 'missing') {
                                unset($line['lr'], $line['sph'], $line['axis'], $line['cyl']);
                            }
                            if ($path === 'backdated') {
                                $header['business_date'] = '2026-10-03';
                            }
                            if (in_array($path, ['linked','backdated'], true)) {
                                $header['sales_order_id'] = $order->id;
                                $line['order_item_id'] = $item->id;
                            }
                            $response = $this->postJson('/commercial/sale', $this->saleData($product,$header+['items'=>[$line]]),
                                ['Idempotency-Key'=>"gate-$stage-$path"]);
                        }
                        $results[$path] = [$response->status(), $before - $product->fresh()->qty];
                        fwrite(STDERR, "$stage $path ".json_encode($results[$path]).' '.substr((string)$response->json('message'),0,160).PHP_EOL);
                    } finally {
                        DB::rollBack();
                    }
                }
                return $results;
            };
            $early = $probe('before');
        }
        $receipt = ['kind'=>'finished','warehouse'=>1,'supplier'=>1,'bill'=>$bill->reference_no,'date'=>'2026-10-04',
            'rows'=>[2=>[$order->reference_no,(string) $item->id,'LB',$product->name,'R','-2.00','-0.50','90','','1']]];
        $planner = new ImportPlan();
        $plan = $planner->build($ctx,$receipt);
        self::assertSame((string) $item->id,$plan[0]['item_id']);
        $wrong = $receipt;
        $wrong['rows'][2][4] = 'L';
        try {
            $planner->build($ctx,$wrong);
            self::fail('Wrong eye accepted.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('row2',$e->errors());
        }
        DB::transaction(fn () => $planner->commit($ctx,$receipt,$plan,(string) Str::uuid(),1));
        self::assertEquals(2,$product->fresh()->qty);
        self::assertSame($item->id,DB::table('lens_desk_receipt_links')->value('item_id'));
        if ($gate) {
            $late = $probe('after');
            foreach ($late as $path => $outcome) {
                $blocked = in_array($path, ['missing','backdated'], true);
                self::assertEquals($blocked ? [422,0] : [201,1],$outcome,"After receipt $path");
            }
            foreach ($early as $path => $outcome) {
                self::assertEquals([422,0],$outcome,"Before receipt $path");
            }
        }
    }

    public function test_desk_blank_receipt_posts_stock_once_without_new_payable(): void
    {
        self::assertSame('1', getenv('ERP_TEST_MYSQL'));
        self::assertStringStartsWith('zolo_test_', DB::connection()->getDatabaseName());
        (require dirname(__DIR__).'/migrations/2026_12_26_000001_create_lens_desk_tables.php')->up();
        $ctx = $this->context();
        $product = $this->stock(0);
        $product->forceFill(['unit_id'=>1, 'purchase_unit_id'=>1])->save();
        $data = $this->purchaseData($product, ['status'=>2, 'items'=>[[
            'product_id'=>$product->id,'qty'=>1201,'net_unit_cost'=>5,'received_qty'=>1,'purchase_unit_id'=>1,
        ]]]);
        $purchase = app(PurchaseApplicationService::class)->create(new PurchaseCommand($data,'partial-desk',1,$ctx));
        $planner = new ImportPlan();
        $input = ['kind'=>'master','rows'=>[2=>['LB','Progressive','2','1.25','R',$product->code]]];
        DB::transaction(fn () => $planner->commit($ctx,$input,$planner->build($ctx,$input), (string) Str::uuid(),1));
        $receipt = ['kind'=>'blank','rows'=>[2=>['LB','Progressive','2','1.25','R','1200']],
            'warehouse'=>1,'supplier'=>1,'bill'=>$purchase->reference_no,'date'=>'2026-10-04'];
        $plan = $planner->build($ctx,$receipt);
        self::assertEquals(1,$product->fresh()->qty);
        DB::transaction(fn () => $planner->commit($ctx,$receipt,$plan,(string) Str::uuid(),1));
        self::assertEquals(1201,$product->fresh()->qty);
        self::assertEquals(6005,DB::table('account_open_items')->sum('open_amount'));
        self::assertEquals(6005,DB::table('stock_movement_lines')->sum('value'));
        $this->expectException(ValidationException::class);
        $planner->build($ctx,$receipt);
    }
}
