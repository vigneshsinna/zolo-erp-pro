<?php

declare(strict_types=1);

namespace Modules\LensDesk\Tests;

use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Platform\CompanyContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\LensDesk\Access;
use Modules\LensDesk\Desk;
use Modules\LensDesk\LensDeskServiceProvider;
use Modules\LensDesk\Stock;
use Modules\LensDesk\Workbook;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\OpticalOrderSheetTest;

final class LensDeskTest extends OpticalOrderSheetTest
{
    private function prepareDesk(): Request
    {
        self::assertSame('1', getenv('ERP_TEST_MYSQL'));
        self::assertStringStartsWith('zolo_test_', DB::connection()->getDatabaseName());
        app()->register(LensDeskServiceProvider::class);
        (require dirname(__DIR__).'/migrations/2026_12_26_000001_create_lens_desk_tables.php')->up();
        $ctx = new CompanyContext($this->company->id, $this->branch->id, $this->year->id);
        DB::table('company_user')->updateOrInsert(['company_id' => $ctx->companyId, 'user_id' => 1], ['is_default' => true]);
        DB::table('lens_desk_settings')->insert(['company_id' => $ctx->companyId, 'enabled' => true]);
        $request = Request::create('/', 'POST');
        $request->attributes->set(CompanyContext::class, $ctx);
        $request->setUserResolver(fn () => User::findOrFail(1));
        return $request;
    }

    public function test_desk_switch_is_scoped_and_disabled_access_fails(): void
    {
        $request = $this->prepareDesk();
        foreach (['simple', 'default', 'simple'] as $mode) {
            $request->replace(compact('mode'));
            app(Desk::class)->preference($request);
            self::assertSame($mode, DB::table('lens_desk_preferences')->sole()->mode);
        }
        $ctx = Access::context($request);
        $before = DB::selectOne('select @@session.optimizer_switch as flags')->flags;
        try {
            (new \Modules\LensDesk\RegisterPlan)->handle($request, function () {
                self::assertStringContainsString('semijoin=off',DB::selectOne('select @@session.optimizer_switch as flags')->flags);
                throw new \RuntimeException('stop');
            });
        } catch (\RuntimeException $e) {
            self::assertSame('stop',$e->getMessage());
        }
        self::assertSame($before,DB::selectOne('select @@session.optimizer_switch as flags')->flags);
        $route = app('router')->getRoutes()->getByName('commercial.optical.order_sheet.index');
        request()->setRouteResolver(fn () => $route);
        request()->attributes->set(CompanyContext::class, $ctx);
        request()->setUserResolver($request->getUserResolver());
        auth()->setUser($request->user());
        view()->callComposer(view('backend.optical.order_sheet'));
        self::assertStringContainsString('data-preferred="simple"', view()->yieldPushContent('scripts'));
        view()->flushState();
        self::assertFalse(Access::table('preferences', $ctx)->where('user_id', 2)->exists());
        self::assertFalse(DB::table('lens_desk_preferences')->where('company_id', $this->other->id)->exists());
        $admin = app(\Modules\LensDesk\Settings::class);
        $scope = $admin->edit($request)->getData()['scope'];
        $request->replace(['scope'=>$scope,'enabled'=>'0']);
        $admin->update($request);
        self::assertFalse((bool) Access::table('settings',$ctx)->value('enabled'));
        $request->replace(['scope'=>$scope,'enabled'=>'1']);
        $admin->update($request);
        self::assertTrue((bool) Access::table('settings',$ctx)->value('enabled'));
        $other = new CompanyContext($this->other->id, $this->otherBranch->id, $this->otherYear->id);
        DB::table('lens_desk_settings')->insert(['company_id'=>$other->companyId,'enabled'=>true]);
        $request->attributes->set(CompanyContext::class,$other);
        try {
            Access::context($request);
            self::fail('A textile company should not see LensDesk.');
        } catch (HttpException $e) {
            self::assertSame(403,$e->getStatusCode());
        }
        $request->attributes->set(CompanyContext::class,$ctx);
        Access::table('settings',$ctx)->update(['enabled'=>false]);
        $this->expectException(HttpException::class);
        Access::context($request);
    }

    public function test_desk_import_preview_and_confirm(): void
    {
        $request = $this->prepareDesk();
        $ctx = Access::context($request);
        $path = tempnam(sys_get_temp_dir(),'desk');
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $book->getActiveSheet()->setTitle('Data');
        $sheet->fromArray([Workbook::HEADERS['prices'], ['11','PROG-ES','420','2026-01-01','2026-12-31']]);
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
        $request->files->set('file', new \Illuminate\Http\UploadedFile($path, 'prices.xlsx', null, null, true));
        $request->replace(['kind'=>'prices']);
        $stock = app(Stock::class);
        $review = $stock->preview($request)->getData();
        self::assertSame('420.0000', $review['plan'][0]['rate']);
        self::assertSame(0, Access::table('customer_prices',$ctx)->count());
        $stock->confirm($request,$review['id']);
        $stock->confirm($request,$review['id']);
        self::assertSame(1, Access::table('customer_prices',$ctx)->count());
        self::assertNull(Access::table('imports',$ctx)->value('payload'));
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $stock->preview($request);
    }

    public function test_desk_saves_once_with_repeated_skus_and_customer_rate(): void
    {
        $request = $this->prepareDesk();
        DB::table('lens_desk_customer_prices')->insert([
            'company_id' => $this->company->id, 'customer_id' => 11, 'user_id' => 1, 'product_id' => 101,
            'rate' => 420, 'starts' => '2026-01-01', 'ends' => '2026-12-31',
        ]);
        $line = ['source' => 'in-house', 'product' => 101, 'rate' => '420'];
        $request->replace(['token' => (string) Str::uuid(), 'customer' => 11, 'warehouse' => 1, 'date' => '2026-12-21',
            'lines' => [
                $line + ['eyes' => ['re' => ['sph' => 'PL'], 'le' => ['sph' => '-2']]],
                $line + ['eyes' => ['re' => ['sph' => '+1']]],
            ],
        ]);
        $desk = app(Desk::class);
        $quote = clone $request;
        $quote->merge(['products'=>[101]]);
        self::assertEquals(420,$desk->quote($quote)->getData(true)[101]['rate']);
        $result = $desk->store($request)->getData(true);
        self::assertSame($result['id'],app(\Modules\LensDesk\Recovery::class)->orders($request)->getData(true)['orders'][0]['id']);
        self::assertSame($result['id'], $desk->store($request)->getData(true)['id']);
        self::assertEquals(630, $result['total']);
        self::assertCount(3, SalesOrder::findOrFail($result['id'])->items);
        self::assertSame(3, DB::table('lens_desk_order_lines')->where('price_source', 'customer')->count());
        $request->merge(['customer' => 12]);
        $this->expectException(HttpException::class);
        $desk->store($request);
    }
}
