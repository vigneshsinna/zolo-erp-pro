<?php

use App\Http\Controllers\CommercialOrderController;
use App\Http\Controllers\OpticalOrderSheetController;
use App\Http\Middleware\RequireSharedCommercial;
use Illuminate\Support\Facades\Route;

Route::prefix('commercial/orders')->middleware(['auth', 'company.context', RequireSharedCommercial::class])
    ->where(['kind' => 'sale|purchase', 'id' => '[0-9]+'])->group(function () {
        Route::get('{kind}', [CommercialOrderController::class, 'index'])->name('commercial.orders.index');
        Route::post('sale', [CommercialOrderController::class, 'storeSale'])->name('commercial.orders.sale.store');
        Route::get('{kind}/{id}', [CommercialOrderController::class, 'show'])->name('commercial.orders.show');
        Route::put('{kind}/{id}', [CommercialOrderController::class, 'amend'])->name('commercial.orders.amend');
        Route::post('{kind}/{id}/cancel', [CommercialOrderController::class, 'cancel'])->name('commercial.orders.cancel');
    });

Route::prefix('commercial/optical/order-sheet')->middleware(['auth', 'active', 'common', 'company.context', RequireSharedCommercial::class])
    ->group(function () {
        Route::get('/', [OpticalOrderSheetController::class, 'index'])->name('commercial.optical.order_sheet.index');
        Route::get('/products', [OpticalOrderSheetController::class, 'products'])->name('commercial.optical.order_sheet.products');
        Route::post('/', [OpticalOrderSheetController::class, 'store'])->name('commercial.optical.order_sheet.store');
        Route::post('/intake/extract', [OpticalOrderSheetController::class, 'extractUpload'])->name('commercial.optical.order_sheet.intake.extract');
        Route::get('/intake/queue', [OpticalOrderSheetController::class, 'intakeQueue'])->name('commercial.optical.order_sheet.intake.queue');
        Route::get('/intake/{id}/media', [OpticalOrderSheetController::class, 'intakeMedia'])->whereUuid('id')->name('commercial.optical.order_sheet.intake.media');
        Route::post('/intake/{id}/dismiss', [OpticalOrderSheetController::class, 'dismissIntake'])->whereUuid('id')->name('commercial.optical.order_sheet.intake.dismiss');
        Route::post('/intake/{id}/mark-converted', [OpticalOrderSheetController::class, 'markIntakeConverted'])->whereUuid('id')->name('commercial.optical.order_sheet.intake.converted');
    });
