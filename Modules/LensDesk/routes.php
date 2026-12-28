<?php

use App\Http\Middleware\RequireSharedCommercial;
use Illuminate\Support\Facades\Route;
use Modules\LensDesk\Desk;
use Modules\LensDesk\Recovery;
use Modules\LensDesk\OrderHistory;
use Modules\LensDesk\Stock;
use Modules\LensDesk\Settings;

Route::middleware(['web', 'auth', 'active', 'common', 'company.context', RequireSharedCommercial::class])
    ->prefix('lens-desk')->name('lensdesk.')->group(function (): void {
        Route::get('settings', [Settings::class, 'edit'])->name('settings');
        Route::post('settings', [Settings::class, 'update'])->name('settings.update');
        Route::get('orders/create', [Desk::class, 'create'])->name('create');
        Route::put('preferences/order-view', [Desk::class, 'preference'])->name('preference');
        Route::post('orders', [Desk::class, 'store'])->name('store');
        Route::get('orders/recent', [Recovery::class, 'orders'])->name('recent');
        Route::get('orders/history/{id}', [OrderHistory::class, 'show'])->whereNumber('id')->name('history');
        Route::post('orders/history/{id}', [OrderHistory::class, 'update'])->whereNumber('id')->name('history.update');
        Route::middleware(\App\Http\Middleware\RequireCompliance::class)->group(function () {
            Route::post('gst/options', [Recovery::class, 'options'])->name('gst.options');
            Route::post('gst/save', [Recovery::class, 'save'])->name('gst.save');
            Route::post('gst/category', [Recovery::class, 'category'])->name('gst.category');
            Route::post('gst/delivery', [\Modules\LensDesk\Delivery::class, 'setup'])->name('gst.delivery');
        });
        Route::get('catalog', [Desk::class, 'catalog'])->name('catalog');
        Route::get('blanks', [Desk::class, 'blanks'])->name('blanks');
        Route::post('quote', [Desk::class, 'quote'])->name('quote');
        Route::get('paper', [Desk::class, 'paper'])->name('paper');
        Route::get('stock', [Stock::class, 'index'])->name('stock');
        Route::get('template/{type}', [Stock::class, 'template'])->name('template');
        Route::post('preview', [Stock::class, 'preview'])->name('preview');
        Route::post('confirm/{id}', [Stock::class, 'confirm'])->whereUuid('id')->name('confirm');
    });
