<?php

declare(strict_types=1);

namespace Modules\LensDesk\Tests;

use App\Services\Accounting\SemanticAccountResolver;
use App\Services\Commercial\SaleApplicationService;
use App\Services\Commercial\SaleCommand;
use Illuminate\Support\Facades\DB;
use Tests\Support\CommercialTestCase;

final class BillingTest extends CommercialTestCase
{
    public function test_desk_delivery_is_charged_once_in_both_bill_modes(): void
    {
        $ctx = $this->context();
        foreach (['product_sales', 'sales'] as $table) {
            if (!\Illuminate\Support\Facades\Schema::hasColumn($table, 'tax_snapshot_json')) {
                \Illuminate\Support\Facades\Schema::table($table, fn ($t) => $t->json('tax_snapshot_json')->nullable());
            }
        }
        $product = $this->stock(10);
        $note = 'Leave at counter | Delivery [Shipping ₹12.50, extras ₹2.25]';
        foreach ([0, 1] as $nonGst) {
            $data = $this->saleData($product, [
                'shipping_cost' => '14.75', 'sale_note' => $note,
                'is_non_gst' => $nonGst, 'bill_type' => $nonGst ? 'non_gst' : 'gst',
            ]);
            $sale = app(SaleApplicationService::class)->create(new SaleCommand($data, 'delivery-'.$nonGst, 1, $ctx));
            self::assertEquals(14.75, $sale->shipping_cost);
            self::assertEquals(34.75 + ($sale->attributes_json['round_off'] ?? 0), $sale->grand_total);
            self::assertSame($note, $sale->sale_note);
            $entry = DB::table('journal_entries')->where('company_id', $ctx->companyId)
                ->where('reference_type', 'sale')->where('reference_id', $sale->id)->sole();
            $account = app(SemanticAccountResolver::class)->resolve('shipping_income', $ctx);
            $line = DB::table('journal_items')->where('company_id', $ctx->companyId)
                ->where('journal_entry_id', $entry->id)->where('chart_of_account_id', $account->id)->sole();
            self::assertEquals(14.75, $line->credit);
        }
    }
}
