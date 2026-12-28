<?php

declare(strict_types=1);

namespace Modules\LensDesk;

use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

final class LensDeskServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(\App\Services\Commercial\OrderLifecycleService::class, GuardedOrders::class);
        $this->app->bind(\App\Http\Controllers\DueManagementController::class, SalesDues::class);
        $this->app->bind(\App\Services\Accounting\AccountingService::class, static function ($app) {
            return $app->bound('request') && $app['request']->attributes->has(Delivery::class)
                ? new DeliveryAccounting() : new \App\Services\Accounting\AccountingService();
        });
        $this->app->bind(\App\Http\Controllers\CommercialController::class, Delivery::class);
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/views', 'lensdesk');
        $this->loadMigrationsFrom(__DIR__.'/migrations');
        $this->loadRoutesFrom(__DIR__.'/routes.php');
        $this->app['events']->listen(\Illuminate\Routing\Events\RouteMatched::class, static function ($event): void {
            $route = $event->route;
            $middleware = match ($route->getName()) {
                'dues.settle', 'dues.batchSettle' => PaymentCheck::class,
                'sales.index', 'dues.index', 'commercial.optical.order_sheet.products', 'lensdesk.catalog' => RegisterPlan::class,
                default => $route->getActionName() === \App\Http\Controllers\SaleController::class.'@saleData'
                    ? RegisterPlan::class : null,
            };
            if ($middleware && !in_array($middleware, $route->middleware(), true)) {
                $route->middleware($middleware);
            }
        });
        if ($this->app->runningInConsole()) {
            $this->commands([Configure::class]);
        }
        View::composer('backend.optical.order_sheet', static function (): void {
            if (!request()->routeIs('commercial.optical.order_sheet.index')) {
                return;
            }
            try {
                $ctx = Access::context(request());
                $simple = Access::table('preferences', $ctx)->where('user_id', auth()->id())->value('mode') === 'simple';
                View::startPush('scripts', view('lensdesk::switch', compact('simple'))->render());
            } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface | \Illuminate\Auth\Access\AuthorizationException) {
                // Disabled for this company.
            } catch (\Throwable $error) {
                report($error); // The original sheet must remain usable during module maintenance.
            }
        });
        View::composer('backend.layout.main', static function (): void {
            if (!request()->routeIs('sales.index', 'sales.create', 'delivery-challans.index', 'lensdesk.stock', 'dues.index')) {
                return;
            }
            try {
                $context = Access::context(request());
                View::startPush('scripts', view('lensdesk::recovery', [
                    'billScope' => $context->companyId.'-'.auth()->id(),
                ])->render());
            } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface | \Illuminate\Auth\Access\AuthorizationException) {
                // No controls outside the enabled optical company.
            } catch (\Throwable $error) {
                report($error);
            }
        });
    }
}
