<?php
$operationsApi = true;
require __DIR__ . '/operations.php';

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\SaleApiController;
use App\Http\Controllers\Api\V1\PurchaseApiController;
use App\Http\Controllers\Api\V1\ProductApiController;
use App\Http\Controllers\Api\V1\InventoryApiController;
use App\Http\Controllers\Api\V1\AccountingApiController;
use App\Http\Controllers\Api\V1\PartnerApiController;
use App\Http\Controllers\Api\V1\WaterLogisticsApiController;
use App\Http\Controllers\Api\V1\CafeApiController;
use App\Http\Controllers\Api\V1\RepairApiController;
use App\Http\Controllers\Api\V1\AddonApiController;
use App\Http\Controllers\Api\V1\MeApiController;
use App\Http\Controllers\Api\V1\ExpenseApiController;
use App\Http\Controllers\Api\V1\HrmApiController;
use App\Http\Controllers\Api\V1\ReportApiController;

/*
|--------------------------------------------------------------------------
| API Routes - zoloERP SaaS & Industry Addon Engine (API v1)
|--------------------------------------------------------------------------
|
| Versioned RESTful API endpoints for the zoloERP Enterprise Cloud Engine.
| All endpoints return standardized JSON payloads.
| Protected routes require a Bearer token via Laravel Sanctum.
|
*/

Route::prefix('v1')->group(function () {

    // Public Health & Ping Endpoints
    Route::get('health', function () {
        return response()->json([
            'status' => 'OK',
            'system' => 'DK Enterprises ERP API v1',
            'timestamp' => now()->toIso8601String(),
        ]);
    })->name('api.v1.health');

    Route::get('ping', function () {
        return response()->json([
            'status' => 'OK',
            'system' => 'DK Enterprises ERP API v1',
            'timestamp' => now()->toIso8601String(),
        ]);
    })->name('api.v1.ping');

    // Public Billing Webhooks (Signature verified server-side)
    Route::post('billing/webhooks/{provider}', [\App\Http\Controllers\Api\V1\AiCreditController::class, 'webhook'])->name('api.v1.billing.webhooks');

    Route::get('orders/whatsapp/webhook', [\App\Http\Controllers\Api\V1\IndustryOrderWebhookController::class, 'verify']);
    Route::post('orders/whatsapp/webhook', [\App\Http\Controllers\Api\V1\IndustryOrderWebhookController::class, 'handle']);

    // Public Optical WhatsApp Intake Webhook (Meta HMAC-SHA256 or n8n shared secret verified server-side)
    Route::get('optical/whatsapp/webhook', [\App\Http\Controllers\Api\V1\OpticalWhatsappWebhookController::class, 'verify'])->name('api.v1.optical.whatsapp.verify');
    Route::post('optical/whatsapp/webhook', [\App\Http\Controllers\Api\V1\OpticalWhatsappWebhookController::class, 'handle'])->name('api.v1.optical.whatsapp.handle');

    // Public Authentication Endpoints
    Route::prefix('auth')->group(function () {
        Route::post('login', [AuthController::class, 'login'])->middleware('throttle:api-login')->name('api.v1.auth.login');
    });

    // Public Mobile Authentication & Bootstrap
    Route::prefix('mobile')->group(function () {
        Route::post('login', [WaterLogisticsApiController::class, 'mobileLogin'])->name('api.v1.mobile.login');
        Route::get('bootstrap', [WaterLogisticsApiController::class, 'mobileBootstrap'])->name('api.v1.mobile.bootstrap');
    });

    // Public Tenant Addons Status
    Route::get('addons/status', [AddonApiController::class, 'status'])->name('api.v1.addons.status');

    // Protected ERP Endpoints (Sanctum Token Required)
    Route::middleware('auth:sanctum')->group(function () {

        // Global Me & Identity Endpoint
        Route::get('me', [MeApiController::class, 'me'])->name('api.v1.me');

        // Setup deliberately does not require an existing branch or financial year.
        Route::get('company-context/financial-years', [\App\Http\Controllers\CompanyFinancialYearController::class, 'index'])->name('api.v1.company.financial-years.setup');
        Route::post('company-context/financial-years', [\App\Http\Controllers\CompanyFinancialYearController::class, 'store'])->name('api.v1.company.financial-years.store');

        // User & Session
        Route::prefix('auth')->group(function () {
            Route::get('me', [MeApiController::class, 'me'])->name('api.v1.auth.me');
            Route::post('logout', [AuthController::class, 'logout'])->name('api.v1.auth.logout');
        });

        // Protected Mobile API Endpoints (Sanctum Required)
        Route::prefix('mobile')->group(function () {
            Route::get('dashboard/{role}', [WaterLogisticsApiController::class, 'roleDashboard'])->name('api.v1.mobile.dashboard');
            Route::get('workspace', [WaterLogisticsApiController::class, 'groupWorkspaceInsights'])->name('api.v1.mobile.workspace');
            Route::get('customers', [WaterLogisticsApiController::class, 'customersList'])->name('api.v1.mobile.customers');
            Route::post('customers', [WaterLogisticsApiController::class, 'customerOnboard'])->name('api.v1.mobile.customers.create');
            Route::get('products', [WaterLogisticsApiController::class, 'productsList'])->name('api.v1.mobile.products');
            Route::get('invoices', [WaterLogisticsApiController::class, 'invoicesList'])->name('api.v1.mobile.invoices');
            Route::get('financials', [WaterLogisticsApiController::class, 'financials'])->name('api.v1.mobile.financials');
            Route::post('customer-onboard', [WaterLogisticsApiController::class, 'customerOnboard'])->name('api.v1.mobile.customer-onboard');
            Route::post('collect-payment', [WaterLogisticsApiController::class, 'collectPayment'])->name('api.v1.mobile.collect-payment');
            Route::post('spot-audit', [WaterLogisticsApiController::class, 'spotAudit'])->name('api.v1.mobile.spot-audit');
            Route::post('driver-surrender', [WaterLogisticsApiController::class, 'driverCashSurrender'])->name('api.v1.mobile.driver-surrender');
            Route::get('fleet/live', [WaterLogisticsApiController::class, 'fleetLive'])->name('api.v1.mobile.fleet.live');
            Route::post('fleet/ping', [WaterLogisticsApiController::class, 'fleetPing'])->name('api.v1.mobile.fleet.ping');
            Route::post('customers/{id}/location', [WaterLogisticsApiController::class, 'updateCustomerLocation'])->name('api.v1.mobile.customers.location');
            Route::get('driver/manifest', [WaterLogisticsApiController::class, 'driverManifest'])->name('api.v1.mobile.driver.manifest');
        });

        // Direct Mobile Convenience Aliases
        Route::get('customers', [WaterLogisticsApiController::class, 'customersList'])->name('api.v1.customers.alias');
        Route::post('customers', [WaterLogisticsApiController::class, 'customerOnboard'])->name('api.v1.customers.create.alias');
        Route::post('customer-onboard', [WaterLogisticsApiController::class, 'customerOnboard'])->name('api.v1.customer-onboard.alias');
        Route::get('financials', [WaterLogisticsApiController::class, 'financials'])->name('api.v1.financials.alias');
        Route::get('invoices', [WaterLogisticsApiController::class, 'invoicesList'])->name('api.v1.invoices.alias');
        Route::post('collect-payment', [WaterLogisticsApiController::class, 'collectPayment'])->name('api.v1.collect-payment.alias');
        Route::post('can-deliveries', [WaterLogisticsApiController::class, 'storeCanDelivery'])->name('api.v1.can-deliveries.alias');
        Route::post('trip-sheets', [WaterLogisticsApiController::class, 'storeTripSheet'])->name('api.v1.trip-sheets.alias');
        Route::post('plant-intakes', [WaterLogisticsApiController::class, 'storePlantIntake'])->name('api.v1.plant-intakes.alias');
        Route::get('routes', [WaterLogisticsApiController::class, 'routes'])->name('api.v1.routes.alias');
        Route::post('driver-surrender', [WaterLogisticsApiController::class, 'driverCashSurrender'])->name('api.v1.driver-surrender.alias');
        Route::post('spot-audit', [WaterLogisticsApiController::class, 'spotAudit'])->name('api.v1.spot-audit.alias');
        Route::post('operations/cafe-pos', [CafeApiController::class, 'storeOrder'])->name('api.v1.cafe-pos.alias');
        Route::post('mobile/operations/cafe-pos', [CafeApiController::class, 'storeOrder'])->name('api.v1.mobile.cafe-pos.alias');
        Route::post('stock-count', [InventoryApiController::class, 'stockCount'])->middleware('company.context')->name('api.v1.stock-count.alias');

        // Sales & Invoicing
        Route::prefix('sales')->group(function () {
            Route::get('/', [SaleApiController::class, 'index'])->middleware('company.context')->name('api.v1.sales.index');
            Route::post('/', [SaleApiController::class, 'store'])->middleware('company.context')->name('api.v1.sales.store');
            Route::get('{id}', [SaleApiController::class, 'show'])->middleware('company.context')->name('api.v1.sales.show');
            Route::post('{id}/payments', [SaleApiController::class, 'addPayment'])->middleware('company.context')->name('api.v1.sales.add-payment');
        });

        // Purchases & Procurement
        Route::prefix('purchases')->group(function () {
            Route::get('/', [PurchaseApiController::class, 'index'])->middleware('company.context')->name('api.v1.purchases.index');
            Route::post('/', [PurchaseApiController::class, 'store'])->middleware('company.context')->name('api.v1.purchases.store');
            Route::get('{id}', [PurchaseApiController::class, 'show'])->middleware('company.context')->name('api.v1.purchases.show');
            Route::post('{id}/payments', [PurchaseApiController::class, 'addPayment'])->middleware('company.context')->name('api.v1.purchases.add-payment');
        });

        // Products & Catalog
        Route::prefix('products')->group(function () {
            Route::get('metadata', [ProductApiController::class, 'metadata'])->middleware('company.context')->name('api.v1.products.metadata');
            Route::get('/', [ProductApiController::class, 'index'])->middleware('company.context')->name('api.v1.products.index');
            Route::post('/', [ProductApiController::class, 'store'])->middleware('company.context')->name('api.v1.products.store');
            Route::get('search/{term}', [ProductApiController::class, 'search'])->middleware('company.context')->name('api.v1.products.search');
            Route::get('{id}', [ProductApiController::class, 'show'])->middleware('company.context')->name('api.v1.products.show');
            Route::put('{id}', [ProductApiController::class, 'update'])->middleware('company.context')->name('api.v1.products.update');
        });

        // Inventory & Warehouse Logistics
        Route::prefix('inventory')->group(function () {
            Route::get('valuation', [InventoryApiController::class, 'valuation'])->middleware('company.context')->name('api.v1.inventory.valuation');
            Route::post('transfer', [InventoryApiController::class, 'transfer'])->middleware('company.context')->name('api.v1.inventory.transfer');
            Route::post('stock-count', [InventoryApiController::class, 'stockCount'])->middleware('company.context')->name('api.v1.inventory.stock-count.direct');
        });

        // Double-Entry Accounting & Financial Ledger
        Route::prefix('accounting')->group(function () {
            Route::get('chart-of-accounts', [AccountingApiController::class, 'chartOfAccounts'])->middleware('company.context')->name('api.v1.accounting.coa');
            Route::get('trial-balance', [AccountingApiController::class, 'trialBalance'])->middleware('company.context')->name('api.v1.accounting.trial-balance');
            Route::get('profit-and-loss', [AccountingApiController::class, 'profitAndLoss'])->middleware('company.context')->name('api.v1.accounting.pnl');
            Route::get('balance-sheet', [AccountingApiController::class, 'balanceSheet'])->middleware('company.context')->name('api.v1.accounting.balance-sheet');
            Route::get('general-ledger/{id}', [AccountingApiController::class, 'generalLedger'])->middleware('company.context')->name('api.v1.accounting.gl');
            Route::post('journal-entries', [AccountingApiController::class, 'storeJournalEntry'])->middleware('company.context')->name('api.v1.accounting.journal-entry.store');
            Route::middleware('company.context')->controller(\App\Http\Controllers\Accounting\VoucherController::class)->group(function () {
                Route::post('vouchers', 'store')->name('api.v1.accounting.vouchers.store');
                Route::post('journal-entries/{id}/reverse', 'reverse')->name('api.v1.accounting.journal.reverse');
                Route::get('open-items', 'openItems')->name('api.v1.accounting.open-items');
                Route::post('allocations', 'allocate')->name('api.v1.accounting.allocations.store');
                Route::post('allocations/{id}/reverse', 'reverseAllocation')->name('api.v1.accounting.allocations.reverse');
                Route::post('period', 'period')->name('api.v1.accounting.period');
                Route::get('day-book', 'book')->defaults('type', 'day')->name('api.v1.accounting.day-book');
                Route::get('cash-book', 'book')->defaults('type', 'cash')->name('api.v1.accounting.cash-book');
                Route::get('ageing', 'ageing')->name('api.v1.accounting.ageing');
                Route::get('monthly-ledger/{id}', 'monthly')->name('api.v1.accounting.monthly-ledger');
            });
            Route::middleware('company.context')->controller(\App\Http\Controllers\Accounting\CollectionController::class)->group(function () {
                Route::get('collections', 'index')->name('api.v1.accounting.collections');
                Route::post('collections', 'store')->name('api.v1.accounting.collections.store');
                Route::put('collections/{id}', 'update')->name('api.v1.accounting.collections.update');
                Route::post('collection-preview', 'preview')->name('api.v1.accounting.collections.preview');
            });
        });

        // Partners (Customers & Suppliers)
        Route::get('customers', [PartnerApiController::class, 'customers'])->middleware('company.context')->name('api.v1.customers.index');
        Route::get('suppliers', [PartnerApiController::class, 'suppliers'])->middleware('company.context')->name('api.v1.suppliers.index');

        // INDUSTRY ADDON: Water Logistics
        Route::prefix('water')->group(function () {
            Route::get('routes', [WaterLogisticsApiController::class, 'routes'])->name('api.v1.water.routes');
            Route::post('trip-sheets', [WaterLogisticsApiController::class, 'storeTripSheet'])->name('api.v1.water.trip-sheets');
            Route::post('can-deliveries', [WaterLogisticsApiController::class, 'storeCanDelivery'])->name('api.v1.water.can-deliveries');
            Route::post('plant-intakes', [WaterLogisticsApiController::class, 'storePlantIntake'])->name('api.v1.water.plant-intakes');
            Route::post('driver-surrender', [WaterLogisticsApiController::class, 'driverCashSurrender'])->name('api.v1.water.driver-surrender');
        });

        // INDUSTRY ADDON: Bakery & Cafe POS
        Route::prefix('cafe')->group(function () {
            Route::get('menu', [CafeApiController::class, 'menu'])->name('api.v1.cafe.menu');
            Route::post('orders', [CafeApiController::class, 'storeOrder'])->name('api.v1.cafe.orders');
            Route::post('drawer-reconcile', [CafeApiController::class, 'reconcileDrawer'])->name('api.v1.cafe.drawer-reconcile');
        });

        // INDUSTRY ADDON: Repair & RMA Service Center
        Route::prefix('repair')->group(function () {
            Route::get('jobs', [RepairApiController::class, 'jobs'])->name('api.v1.repair.jobs');
            Route::post('jobs', [RepairApiController::class, 'storeJob'])->name('api.v1.repair.store-job');
            Route::put('jobs/{id}/status', [RepairApiController::class, 'updateStatus'])->name('api.v1.repair.update-status');
        });

        // Expenses & Operational Outflows
        Route::prefix('expenses')->group(function () {
            Route::get('/', [ExpenseApiController::class, 'index'])->name('api.v1.expenses.index');
            Route::post('/', [ExpenseApiController::class, 'store'])->name('api.v1.expenses.store');
            Route::get('categories', [ExpenseApiController::class, 'categories'])->name('api.v1.expenses.categories');
        });

        // Organization & HRM (Attendance & Leaves)
        Route::prefix('hrm')->group(function () {
            Route::post('attendance/check-in', [HrmApiController::class, 'checkIn'])->name('api.v1.hrm.check-in');
            Route::post('attendance/check-out', [HrmApiController::class, 'checkOut'])->name('api.v1.hrm.check-out');
            Route::get('leaves', [HrmApiController::class, 'leaves'])->name('api.v1.hrm.leaves');
            Route::post('leaves', [HrmApiController::class, 'applyLeave'])->name('api.v1.hrm.apply-leave');
            Route::get('leave-types', [HrmApiController::class, 'leaveTypes'])->name('api.v1.hrm.leave-types');
        });

        // Mobile Analytics & Reporting
        Route::prefix('reports')->group(function () {
            Route::get('sales', [ReportApiController::class, 'sales'])->name('api.v1.reports.sales');
            Route::get('purchases', [ReportApiController::class, 'purchases'])->name('api.v1.reports.purchases');
            Route::get('stock', [ReportApiController::class, 'stock'])->name('api.v1.reports.stock');
            Route::get('customers/{id}/ledger', [ReportApiController::class, 'customerLedger'])->name('api.v1.reports.customer-ledger');
        });

        // AI Guided Initial Setup (Mode A: Pre-Company Bootstrap)
        Route::prefix('ai/setup/bootstrap')->middleware(\App\Http\Middleware\VerifyBootstrapAdminContext::class)->group(function () {
            Route::post('tasks', [\App\Http\Controllers\Api\V1\AiSetupBootstrapController::class, 'initiateTask'])->name('api.v1.ai.setup.bootstrap.tasks');
            Route::post('tasks/{id}/preview', [\App\Http\Controllers\Api\V1\AiSetupBootstrapController::class, 'preview'])->whereUuid('id')->name('api.v1.ai.setup.bootstrap.preview');
            Route::post('tasks/{id}/change-request', [\App\Http\Controllers\Api\V1\AiSetupBootstrapController::class, 'changeRequest'])->whereUuid('id')->name('api.v1.ai.setup.bootstrap.change-request');
            Route::post('tasks/{id}/approve', [\App\Http\Controllers\Api\V1\AiSetupBootstrapController::class, 'approve'])->whereUuid('id')->name('api.v1.ai.setup.bootstrap.approve');
        });

        // AI Operating Layer
        Route::prefix('ai')->middleware('company.context')->group(function () {
            require __DIR__ . '/ai-documents.php';
            Route::get('settings', [\App\Http\Controllers\Api\V1\AiChatController::class, 'settings'])->name('api.v1.ai.settings');
            Route::get('capabilities', [\App\Http\Controllers\Api\V1\AiCapabilityDiscoveryController::class, 'index'])->name('api.v1.ai.capabilities.index');
            Route::get('monitoring', [\App\Http\Controllers\Api\V1\AiChatController::class, 'monitoring'])->name('api.v1.ai.monitoring');
            Route::post('feedback', [\App\Http\Controllers\Api\V1\AiObservabilityController::class, 'submitFeedback'])->name('api.v1.ai.feedback.store');
            Route::prefix('observability')->controller(\App\Http\Controllers\Api\V1\AiObservabilityController::class)->group(function () {
                Route::get('summary', 'summary')->name('api.v1.ai.observability.summary');
                Route::get('traces', 'traces')->name('api.v1.ai.observability.traces');
                Route::get('traces/{runId}', 'traceDetail')->name('api.v1.ai.observability.traces.show');
                Route::get('evals', 'evals')->name('api.v1.ai.observability.evals');
                Route::post('evals/run', 'runEvals')->name('api.v1.ai.observability.evals.run');
                Route::get('feedback', 'feedback')->name('api.v1.ai.observability.feedback');
                Route::post('feedback/{id}/review', 'reviewFeedback')->whereUuid('id')->name('api.v1.ai.observability.feedback.review');
                Route::post('rules/{id}/revoke', 'revokeRule')->whereUuid('id')->name('api.v1.ai.observability.rules.revoke');
            });
            Route::get('threads', [\App\Http\Controllers\Api\V1\AiChatController::class, 'threads'])->name('api.v1.ai.threads.index');
            Route::post('threads', [\App\Http\Controllers\Api\V1\AiChatController::class, 'createThread'])->name('api.v1.ai.threads.store');
            Route::get('threads/{id}', [\App\Http\Controllers\Api\V1\AiChatController::class, 'showThread'])->whereUuid('id')->name('api.v1.ai.threads.show');
            Route::post('chat', [\App\Http\Controllers\Api\V1\AiChatController::class, 'chat'])->name('api.v1.ai.chat');
            Route::match(['GET', 'POST'], 'chat/stream', [\App\Http\Controllers\Api\V1\AiChatController::class, 'stream'])->name('api.v1.ai.chat.stream');
            Route::get('proposals', [\App\Http\Controllers\Api\V1\AiChatController::class, 'proposals'])->name('api.v1.ai.proposals.index');
            Route::post('proposals', [\App\Http\Controllers\Api\V1\AiChatController::class, 'propose'])->name('api.v1.ai.proposals.store');
            Route::post('proposals/{id}/change-request', [\App\Http\Controllers\Api\V1\AiChatController::class, 'changeRequest'])->whereUuid('id')->name('api.v1.ai.proposals.change-request');
            Route::post('proposals/{id}/approve', [\App\Http\Controllers\Api\V1\AiChatController::class, 'approveProposal'])->whereUuid('id')->name('api.v1.ai.proposals.approve');
            Route::post('proposals/{id}/reject', [\App\Http\Controllers\Api\V1\AiChatController::class, 'rejectProposal'])->whereUuid('id')->name('api.v1.ai.proposals.reject');
            Route::get('documents/{type}/{id}/pdf', [\App\Http\Controllers\Api\V1\AiChatController::class, 'downloadDocumentPdf'])->name('api.v1.ai.documents.pdf');
            Route::get('proposals/{id}/pdf', [\App\Http\Controllers\Api\V1\AiChatController::class, 'downloadProposalPdf'])->whereUuid('id')->name('api.v1.ai.proposals.pdf');

            // Centralized AI Credit Metering & Top-Ups
            Route::prefix('credits')->controller(\App\Http\Controllers\Api\V1\AiCreditController::class)->group(function () {
                Route::get('balance', 'balance')->name('api.v1.ai.credits.balance');
                Route::get('usage', 'usage')->name('api.v1.ai.credits.usage');
                Route::get('packs', 'packs')->name('api.v1.ai.credits.packs');
                Route::post('topup-orders', 'createTopupOrder')->name('api.v1.ai.credits.topup-orders');
                Route::get('estimate', 'estimate')->name('api.v1.ai.credits.estimate');
            });

            // Task T03: Scoped ERP Entity Directory Lookup
            Route::get('entity-lookup', [\App\Http\Controllers\Api\V1\AiEntityLookupController::class, 'index'])->name('api.v1.ai.entity-lookup');

            // Reviewed business processes: scoped plan previews, human-driven steps and readonly status.
            Route::prefix('business-workflows')->controller(\App\Http\Controllers\Api\V1\AiBusinessWorkflowController::class)->group(function () {
                Route::get('/', 'index')->name('api.v1.ai.business-workflows.index');
                Route::get('metrics', 'metrics')->name('api.v1.ai.business-workflows.metrics');
                Route::get('definitions/{processId}', 'preview')->where('processId', '[a-z0-9_.]+')->name('api.v1.ai.business-workflows.preview');
                Route::post('/', 'store')->name('api.v1.ai.business-workflows.store');
                Route::get('{id}', 'show')->whereUuid('id')->name('api.v1.ai.business-workflows.show');
                Route::patch('{id}/facts', 'correct')->whereUuid('id')->name('api.v1.ai.business-workflows.correct');
                Route::post('{id}/pause', 'pause')->whereUuid('id')->name('api.v1.ai.business-workflows.pause');
                Route::post('{id}/resume', 'resume')->whereUuid('id')->name('api.v1.ai.business-workflows.resume');
                Route::post('{id}/cancel', 'cancel')->whereUuid('id')->name('api.v1.ai.business-workflows.cancel');
                Route::post('{id}/clarify', 'clarify')->whereUuid('id')->name('api.v1.ai.business-workflows.clarify');
                Route::post('{id}/validate', 'validateStep')->whereUuid('id')->name('api.v1.ai.business-workflows.validate');
                Route::post('{id}/verify-event', 'verifyEvent')->whereUuid('id')->name('api.v1.ai.business-workflows.verify-event');
                Route::post('{id}/link-proposal', 'linkProposal')->whereUuid('id')->name('api.v1.ai.business-workflows.link-proposal');
                Route::post('{id}/verify-return', 'verifyReturn')->whereUuid('id')->name('api.v1.ai.business-workflows.verify-return');
                Route::post('{id}/reconcile', 'reconcile')->whereUuid('id')->name('api.v1.ai.business-workflows.reconcile');
            });

            // Phase 2.1: Unified Multi-Slot Input Collection & Clarification Engine
            Route::prefix('workflow-tasks')->controller(\App\Http\Controllers\Api\V1\AiWorkflowTaskController::class)->group(function () {
                Route::post('/', 'store')->name('api.v1.ai.workflow-tasks.store');
                Route::get('{id}', 'show')->whereUuid('id')->name('api.v1.ai.workflow-tasks.show');
                Route::patch('{id}/inputs', 'updateInputs')->whereUuid('id')->name('api.v1.ai.workflow-tasks.update-inputs');
                Route::post('{id}/prepare-proposal', 'prepareProposal')->whereUuid('id')->name('api.v1.ai.workflow-tasks.prepare-proposal');
                Route::post('{id}/cancel', 'cancel')->whereUuid('id')->name('api.v1.ai.workflow-tasks.cancel');

                // Phase 2.2: Dependent Master Data Creation & Workflow Resumption
                Route::post('{id}/dependent-masters/spawn', 'spawnDependentMaster')->whereUuid('id')->name('api.v1.ai.workflow-tasks.dependent-masters.spawn');
                Route::post('{id}/dependent-masters/preview', 'previewDependentMaster')->whereUuid('id')->name('api.v1.ai.workflow-tasks.dependent-masters.preview');
                Route::post('{id}/dependent-masters/approve-and-execute', 'approveAndExecuteDependentMaster')->whereUuid('id')->name('api.v1.ai.workflow-tasks.dependent-masters.approve-and-execute');
            });

            // Cross-chat scoped AI answer memory
            Route::prefix('memory')->controller(\App\Http\Controllers\Api\V1\AiMemoryController::class)->group(function () {
                Route::get('/', 'index')->name('api.v1.ai.memory.index');
                Route::delete('{id}', 'destroy')->whereUuid('id')->name('api.v1.ai.memory.destroy');
            });

            // Phase 2.4: Scoped Entity Directory & Disambiguation Options
            Route::get('entity-options', [\App\Http\Controllers\Api\V1\AiEntityOptionsController::class, 'index'])->name('api.v1.ai.entity-options');

            // Phase 2.3: Private Multimodal Uploads, Perception & Revisioned Extractions
            Route::prefix('media')->controller(\App\Http\Controllers\Api\V1\AiMediaController::class)->group(function () {
                Route::get('processing-tasks', 'listProcessingTasks')->name('api.v1.ai.media.processing-tasks.index');
                Route::post('processing-tasks', 'createProcessingTask')->name('api.v1.ai.media.processing-tasks.store');
                Route::get('processing-tasks/{taskId}', 'showProcessingTask')->whereUuid('taskId')->name('api.v1.ai.media.processing-tasks.show');
                Route::post('stock-family-rules', 'stockFamilyRules')->middleware('throttle:30,1')->name('api.v1.ai.media.stock-family-rules');
                Route::post('processing-tasks/{taskId}/conversation', 'batchTurn')->whereUuid('taskId')->name('api.v1.ai.media.batch-turn');
                Route::post('processing-tasks/{taskId}/orders/{index}', 'opticalOrder')->whereUuid('taskId')->whereNumber('index')->name('api.v1.ai.media.optical-order');
                Route::post('register-aliases/{matchId}/revoke', 'revokeRegisterAlias')->whereNumber('matchId')->name('api.v1.ai.media.register-alias.revoke');
                Route::post('processing-tasks/{taskId}/retry', 'retryProcessingTask')->whereUuid('taskId')->name('api.v1.ai.media.processing-tasks.retry');
                Route::post('processing-tasks/{taskId}/cancel', 'cancelProcessingTask')->whereUuid('taskId')->name('api.v1.ai.media.processing-tasks.cancel');
                Route::post('/', 'store')->name('api.v1.ai.media.store');
                Route::post('prepare', 'prepare')->name('api.v1.ai.media.prepare');
                Route::get('{id}', 'show')->whereUuid('id')->name('api.v1.ai.media.show');
                Route::get('{id}/preview', 'preview')->whereUuid('id')->name('api.v1.ai.media.preview');
                Route::post('{id}/extract', 'extract')->whereUuid('id')->name('api.v1.ai.media.extract');
                Route::get('{id}/extraction', 'extraction')->whereUuid('id')->name('api.v1.ai.media.extraction');
                Route::patch('{id}/extraction', 'updateExtraction')->whereUuid('id')->name('api.v1.ai.media.extraction.update');
                Route::post('{id}/confirm', 'confirm')->whereUuid('id')->name('api.v1.ai.media.confirm');
                Route::post('{id}/prepare', 'prepareExisting')->whereUuid('id')->name('api.v1.ai.media.prepare-existing');
                Route::post('{id}/handoff', 'handoff')->whereUuid('id')->name('api.v1.ai.media.handoff');
                Route::delete('{id}', 'destroy')->whereUuid('id')->name('api.v1.ai.media.destroy');
            });
        });
    });
});

if (app()->environment('testing')) {
    Route::post('/__test/ai/credit-reserve-settle', [\App\Http\Controllers\Api\V1\AiCreditController::class, 'testReserveSettle'])
        ->name('api.test.ai.credit-reserve-settle');
}

require __DIR__ . '/compliance_api.php';
