<?php
require __DIR__ . '/operations.php';

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\TaxController;
use App\Http\Controllers\MaintenanceController;
use App\Http\Controllers\WebviewAuthController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\UnitController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\BrandController;
use App\Http\Controllers\AreaController;
use App\Http\Controllers\AgentController;
use App\Http\Controllers\BillSundryController;
use App\Http\Controllers\SaleTypeController;
use App\Http\Controllers\PurchaseTypeController;
use App\Http\Controllers\StandardRemarkController;
use App\Http\Controllers\DocumentSeriesController;
use App\Http\Controllers\DeliveryChallanController;
use App\Http\Controllers\GoodsReceivedNoteController;
use App\Http\Controllers\TableController;
use App\Http\Controllers\BillerController;
use App\Http\Controllers\CouponController;
use App\Http\Controllers\IncomeController;
use App\Http\Controllers\LabelsController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ReturnController;
use App\Http\Controllers\BarcodeController;
use App\Http\Controllers\ChallanController;
use App\Http\Controllers\CourierController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\HolidayController;
use App\Http\Controllers\InstallController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\PrinterController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\AccountsController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\ProductTypeController;
use App\Http\Controllers\CurrencyController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DeliveryController;
use App\Http\Controllers\DiscountController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\GiftCardController;
use App\Http\Controllers\LanguageController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\RazorpayController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\TransferController;
use App\Http\Controllers\QuotationController;
use App\Http\Controllers\WarehouseController;
use App\Http\Controllers\AdjustmentController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\StockCountController;
use App\Http\Controllers\CustomFieldController;
use App\Http\Controllers\PackingSlipController;
use App\Http\Controllers\SmsTemplateController;
use App\Http\Controllers\TranslationController;
use App\Http\Controllers\AddonInstallController;
use App\Http\Controllers\CashRegisterController;
use App\Http\Controllers\DiscountPlanController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\CustomerGroupController;
use App\Http\Controllers\DesignationController;
use App\Http\Controllers\MoneyTransferController;
use App\Http\Controllers\IncomeCategoryController;
use App\Http\Controllers\InvoiceSettingController;
use App\Http\Controllers\ReturnPurchaseController;
use App\Http\Controllers\ExpenseCategoryController;
use App\Http\Controllers\HrmController;
use App\Http\Controllers\InstallmentPlanController;
use App\Http\Controllers\LeaveController;
use App\Http\Controllers\LeaveTypeController;
use App\Http\Controllers\OvertimeController;
use App\Http\Controllers\SaleAgentController;
use App\Http\Controllers\ShiftController;
use App\Http\Controllers\WhatsappController;

require __DIR__ . '/commercial.php';
require __DIR__ . '/orders.php';
require __DIR__ . '/inventory-reports.php';
require __DIR__ . '/product-aliases.php';
require __DIR__ . '/compliance.php';

Route::get('webview/auth', WebviewAuthController::class)->name('webview.auth');
Route::get('warranty/verify', [\App\Http\Controllers\Warranty\PublicWarrantyController::class, 'verify'])->name('warranty.public.verify');

// SECURITY: Route /migrate DIHAPUS - gunakan 'php artisan migrate' via terminal
// Route::get('migrate', function() { ... }); // DISABLED FOR SECURITY

// The web group enforces CSRF; the existing permission gate grants Admin access.
Route::post('clear', [MaintenanceController::class, 'clear'])->middleware(['auth', 'can:cache-clear'])->name('cache.clear');

// SECURITY: Installer routes otomatis dinonaktifkan jika sudah terinstall
// SECURITY: Cek status instalasi
$isInstalled = false;

// 1. Cek apakah file .env ada
if (file_exists(base_path('.env'))) {
    try {
        // 2. Jika .env ada, baru cek koneksi DB dan tabel users
        // Gunakan try-catch agar tidak error 500 jika DB credentials salah/kosong
        if (Schema::hasTable('users') && DB::table('users')->count() > 0) {
            $isInstalled = true;
        }
    } catch (\Throwable $e) {
        // Jika error koneksi DB, anggap belum terinstall dengan benar
        $isInstalled = false;
    }
} else {
    // Jika .env tidak ada, pasti belum terinstall
    $isInstalled = false;
}

// Redirect logic
if (!$isInstalled) {
    // Aktifkan route installer
    Route::controller(InstallController::class)->group(function () {
        Route::get('install/step-1', 'installStep1')->name('install-step-1');
        Route::get('install/step-2', 'installStep2')->name('install-step-2');
        Route::get('install/step-3', 'installStep3')->name('install-step-3');
        Route::post('install/process', 'installProcess')->name('install-process');
        Route::get('install/step-4', 'installStep4')->name('install-step-4');
    });

    // Jika user mengakses halaman lain (bukan installer), redirect ke installer
    Route::get('/', function () {
        return redirect()->route('install-step-1');
    });
    Route::get('/dashboard', function () {
        return redirect()->route('install-step-1');
    });
    // Note: Kita tidak me-redirect semua route (*) untuk menghindari conflict dengan asset/static files
} else {
    // Jika sudah terinstall, disable installer routes
    Route::get('install/{any?}', function () {
        return redirect('/');
    })->where('any', '.*');
}

Auth::routes();
Route::get('register/payment/{orderToken}', [\App\Http\Controllers\Auth\RegisterController::class, 'showPayment'])->name('register.payment');
Route::post('register/verify-payment', [\App\Http\Controllers\Auth\RegisterController::class, 'verifyPayment'])->name('register.verify_payment');

// Company setup remains reachable before business context exists and before Common reads business data.
Route::middleware(['auth', 'active'])->group(function () {
    Route::get('company/financial-years/setup', [\App\Http\Controllers\CompanyFinancialYearController::class, 'index'])->name('company.financial-years.setup');
    Route::post('company/financial-years/setup', [\App\Http\Controllers\CompanyFinancialYearController::class, 'store'])->name('company.financial-years.store');
    // Post-login group/company picker; it chooses the context, so it runs before company middleware.
    Route::get('select-company', [\App\Http\Controllers\CompanySelectorController::class, 'index'])->name('company.select');
    Route::get('company/create', [\App\Http\Controllers\CompanySelectorController::class, 'create'])->name('company.create');
    Route::get('company-portal', [\App\Http\Controllers\CompanySelectorController::class, 'create'])->name('company.portal');
    Route::post('select-company', [\App\Http\Controllers\CompanySelectorController::class, 'choose'])->name('company.choose');
    Route::post('company-picker/groups', [\App\Http\Controllers\CompanySelectorController::class, 'storeGroup'])->name('company.groups.store');
    Route::post('company-picker/companies', [\App\Http\Controllers\CompanySelectorController::class, 'storeCompany'])->name('company.companies.store');
    Route::post('company-picker/companies/{company}', [\App\Http\Controllers\CompanySelectorController::class, 'updateCompany'])->whereNumber('company')->name('company.companies.update');
    Route::post('company-picker/companies/{company}/delete', [\App\Http\Controllers\CompanySelectorController::class, 'deleteCompany'])->whereNumber('company')->name('company.companies.delete');
    Route::post('company-picker/companies/{company}/restore', [\App\Http\Controllers\CompanySelectorController::class, 'restoreCompany'])->whereNumber('company')->name('company.companies.restore');
    Route::post('company-picker/groups/{group}', [\App\Http\Controllers\CompanySelectorController::class, 'updateGroup'])->whereNumber('group')->name('company.groups.update');
    Route::post('company-picker/groups/{group}/delete', [\App\Http\Controllers\CompanySelectorController::class, 'deleteGroup'])->whereNumber('group')->name('company.groups.delete');
});

// Settings › Company profile: names, address, GSTIN, logo, currency and industry of the current company.
Route::middleware(['auth', 'active', 'company.context', 'common'])->group(function () {
    Route::get('settings', [\App\Http\Controllers\SettingsWorkspaceController::class, 'index'])->name('settings.workspace');
    Route::get('settings/company', [\App\Http\Controllers\CompanyProfileController::class, 'edit'])->name('settings.company');
    Route::post('settings/company', [\App\Http\Controllers\CompanyProfileController::class, 'update'])->name('settings.company.update');
    Route::get('settings/warranty', [\App\Http\Controllers\Warranty\WarrantySettingsController::class, 'edit'])->name('warranty.settings');
    Route::post('settings/warranty', [\App\Http\Controllers\Warranty\WarrantySettingsController::class, 'update'])->name('warranty.settings.update');
    Route::get('settings/lab-receipt', [\App\Http\Controllers\Fulfillment\FulfillmentSettingsController::class, 'editLabReceipt'])->name('fulfillment.lab-settings');
    Route::post('settings/lab-receipt', [\App\Http\Controllers\Fulfillment\FulfillmentSettingsController::class, 'updateLabReceipt'])->name('fulfillment.lab-settings.update');
    Route::get('settings/shipping-labels', [\App\Http\Controllers\Fulfillment\FulfillmentSettingsController::class, 'editShippingLabels'])->name('fulfillment.shipping-settings');
    Route::post('settings/shipping-labels', [\App\Http\Controllers\Fulfillment\FulfillmentSettingsController::class, 'updateShippingLabels'])->name('fulfillment.shipping-settings.update');

    // Warranty & Claims Desk
    Route::controller(\App\Http\Controllers\Warranty\WarrantyController::class)->prefix('warranties')->name('warranties.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('create', 'create')->name('create');
        Route::post('/', 'store')->name('store');
        Route::get('order-lookup', 'orderLookup')->name('order_lookup');
        Route::get('serial-lookup', 'serialLookup')->name('serial_lookup');
        Route::get('{id}', 'show')->whereNumber('id')->name('show');
        Route::get('{id}/edit', 'edit')->whereNumber('id')->name('edit');
        Route::put('{id}', 'update')->whereNumber('id')->name('update');
        Route::post('{id}/claim', 'updateClaim')->whereNumber('id')->name('claim');
        Route::get('{id}/print-card', 'printCard')->whereNumber('id')->name('print_card');
        Route::delete('{id}', 'destroy')->whereNumber('id')->name('destroy');
    });

    // AI Operating Layer Workspace
    Route::prefix('ai/orders')->name('ai.orders.')->controller(\App\Http\Controllers\Ai\IndustryOrderController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('replica', 'replica')->name('replica');
        Route::post('replica/inbound', 'replicaInbound')->middleware('throttle:30,1')->name('replica.inbound');
        Route::post('replica/status', 'replicaStatus')->middleware('throttle:30,1')->name('replica.status');
        Route::get('replica/media/{mediaId}', 'replicaMedia')->where('mediaId', '[A-Za-z0-9_]+')->middleware('throttle:60,1')->name('replica.media');
        Route::get('{id}/media', 'media')->whereUuid('id')->middleware('throttle:30,1')->name('media');
        Route::post('{id}/{operation}', 'update')->whereUuid('id')
            ->whereIn('operation', ['read', 'review', 'edit', 'approve', 'reconcile', 'send', 'dismiss', 'customer_prepare', 'customer_approve', 'product_prepare', 'product_approve'])
            ->middleware('throttle:30,1')->name('update');
    });
    Route::get('ai', [\App\Http\Controllers\Ai\AiWorkspaceController::class, 'index'])->name('ai.workspace');
    Route::get('ai/operations', [\App\Http\Controllers\Ai\AiOperationsController::class, 'index'])->name('ai.operations');
    Route::get('ai/operations/exceptions', [\App\Http\Controllers\Ai\AiExceptionTriageController::class, 'index'])->name('ai.exceptions.index');
    Route::get('ai/operations/events', [\App\Http\Controllers\Ai\AiEventInboxController::class, 'index'])->name('ai.events.index');
    Route::get('ai/operations/builder', [\App\Http\Controllers\Ai\AiAutomationBuilderController::class, 'index'])->name('ai.builder.index');
    Route::get('ai/operations/builder/catalog', [\App\Http\Controllers\Ai\AiAutomationBuilderController::class, 'catalog'])
        ->middleware('throttle:60,1')->name('ai.builder.catalog');
    Route::post('ai/operations/builder', [\App\Http\Controllers\Ai\AiAutomationBuilderController::class, 'store'])
        ->middleware('throttle:10,1')->name('ai.builder.store');
    Route::post('ai/operations/builder/{id}/cancel', [\App\Http\Controllers\Ai\AiAutomationBuilderController::class, 'cancel'])
        ->whereUuid('id')->middleware('throttle:10,1')->name('ai.builder.cancel');
    Route::get('ai/operations/builder/{id}/runs', [\App\Http\Controllers\Ai\AiAutomationBuilderController::class, 'runs'])
        ->whereUuid('id')->name('ai.builder.runs');
    Route::get('ai/operations/performance', [\App\Http\Controllers\Ai\AiAutomationPerformanceController::class, 'index'])
        ->name('ai.performance.index');
    Route::get('ai/operations/observability', [\App\Http\Controllers\Ai\AiObservabilityWebController::class, 'index'])
        ->name('ai.observability.index');
    Route::post('ai/operations/performance/reviews', [\App\Http\Controllers\Ai\AiAutomationPerformanceController::class, 'review'])
        ->middleware('throttle:10,1')->name('ai.performance.review');
    Route::get('ai/operations/reversals', [\App\Http\Controllers\Ai\AiReversalReviewController::class, 'index'])->name('ai.reversals.index');
    Route::post('ai/operations/reversals', [\App\Http\Controllers\Ai\AiReversalReviewController::class, 'store'])
        ->middleware('throttle:10,1')->name('ai.reversals.store');
    Route::get('ai/operations/policies', [\App\Http\Controllers\Ai\AiAutonomyPolicyController::class, 'index'])->name('ai.autonomy.index');
    Route::post('ai/operations/policies/{actionKey}', [\App\Http\Controllers\Ai\AiAutonomyPolicyController::class, 'store'])
        ->where('actionKey', '[a-z0-9_.]+')->name('ai.autonomy.store');
    // PH1 review desk is read-only until an explicitly reviewed action capability is enabled.
    Route::get('ai/action-review', [\App\Http\Controllers\Ai\ActionReviewCenterController::class, 'index'])->name('ai.actions.review');
});

// Session-authenticated endpoints used by the workspace.
Route::middleware(['auth', 'company.context', 'throttle:ai-web'])->prefix('ai')->name('ai.')->group(function () {
    require __DIR__ . '/ai-documents.php';
    Route::controller(\App\Http\Controllers\Api\V1\AiChatController::class)->group(function () {
        Route::post('chat/stream', 'stream')->name('chat.stream');
        Route::get('settings', 'settings')->name('settings');
        Route::get('monitoring', 'monitoring')->name('monitoring');
        Route::post('feedback', [\App\Http\Controllers\Api\V1\AiObservabilityController::class, 'submitFeedback'])->name('feedback.store');
        Route::prefix('observability')->controller(\App\Http\Controllers\Api\V1\AiObservabilityController::class)->group(function () {
            Route::get('summary', 'summary')->name('observability.summary');
            Route::get('traces', 'traces')->name('observability.traces');
            Route::get('traces/{runId}', 'traceDetail')->name('observability.traces.show');
            Route::get('evals', 'evals')->name('observability.evals');
            Route::post('evals/run', 'runEvals')->name('observability.evals.run');
            Route::get('feedback', 'feedback')->name('observability.feedback');
            Route::post('feedback/{id}/review', 'reviewFeedback')->whereUuid('id')->name('observability.feedback.review');
            Route::post('rules/{id}/revoke', 'revokeRule')->whereUuid('id')->name('observability.rules.revoke');
        });
        Route::get('threads', 'threads')->name('threads.index');
        Route::post('threads', 'createThread')->name('threads.store');
        Route::get('threads/{id}', 'showThread')->whereUuid('id')->name('threads.show');
        Route::post('chat', 'chat')->name('chat');
        Route::get('proposals', 'proposals')->name('proposals.index');
        Route::post('proposals', 'propose')->name('proposals.store');
        Route::post('proposals/{id}/change-request', 'changeRequest')->whereUuid('id')->name('proposals.change-request');
        Route::post('proposals/{id}/approve', 'approveProposal')->whereUuid('id')->name('proposals.approve');
        Route::post('proposals/{id}/reject', 'rejectProposal')->whereUuid('id')->name('proposals.reject');
        Route::get('documents/{type}/{id}/pdf', 'downloadDocumentPdf')->name('documents.pdf');
        Route::get('proposals/{id}/pdf', 'downloadProposalPdf')->whereUuid('id')->name('proposals.pdf');
    });

    // AI Credit Metering & Top-Ups (Session-authenticated workspace routes)
    Route::prefix('credits')->controller(\App\Http\Controllers\Api\V1\AiCreditController::class)->group(function () {
        Route::get('balance', 'balance')->name('credits.balance');
        Route::get('usage', 'usage')->name('credits.usage');
        Route::get('packs', 'packs')->name('credits.packs');
        Route::post('topup-orders', 'createTopupOrder')->name('credits.topup-orders');
        Route::get('estimate', 'estimate')->name('credits.estimate');
    });

    // Task T03: Scoped ERP Entity Directory Lookup (Session-authenticated workspace routes)
    Route::get('entity-lookup', [\App\Http\Controllers\Api\V1\AiEntityLookupController::class, 'index'])->name('entity-lookup');
    Route::get('entity-options', [\App\Http\Controllers\Api\V1\AiEntityLookupController::class, 'index'])->name('entity-options');

    // Phase 2.1 & 2.2: Workflow Tasks & Dependent Masters (Session-authenticated workspace routes)
    Route::prefix('workflow-tasks')->controller(\App\Http\Controllers\Api\V1\AiWorkflowTaskController::class)->group(function () {
        Route::post('/', 'store')->name('workflow-tasks.store');
        Route::get('{id}', 'show')->whereUuid('id')->name('workflow-tasks.show');
        Route::patch('{id}/inputs', 'updateInputs')->whereUuid('id')->name('workflow-tasks.update-inputs');
        Route::post('{id}/prepare-proposal', 'prepareProposal')->whereUuid('id')->name('workflow-tasks.prepare-proposal');
        Route::post('{id}/cancel', 'cancel')->whereUuid('id')->name('workflow-tasks.cancel');

        // Phase 2.2: Dependent Master Data Creation & Workflow Resumption
        Route::post('{id}/dependent-masters/spawn', 'spawnDependentMaster')->whereUuid('id')->name('workflow-tasks.dependent-masters.spawn');
        Route::post('{id}/dependent-masters/preview', 'previewDependentMaster')->whereUuid('id')->name('workflow-tasks.dependent-masters.preview');
        Route::post('{id}/dependent-masters/approve-and-execute', 'approveAndExecuteDependentMaster')->whereUuid('id')->name('workflow-tasks.dependent-masters.approve-and-execute');
    });

    // Session-authenticated business workflow plans routes (matches API v1 parity)
    Route::prefix('business-workflows')->controller(\App\Http\Controllers\Api\V1\AiBusinessWorkflowController::class)->group(function () {
        Route::get('/', 'index')->name('business-workflows.index');
        Route::get('metrics', 'metrics')->name('business-workflows.metrics');
        Route::get('definitions/{processId}', 'preview')->where('processId', '[a-z0-9_.]+')->name('business-workflows.preview');
        Route::post('/', 'store')->name('business-workflows.store');
        Route::get('{id}', 'show')->whereUuid('id')->name('business-workflows.show');
        Route::patch('{id}/facts', 'correct')->whereUuid('id')->name('business-workflows.correct');
        Route::post('{id}/pause', 'pause')->whereUuid('id')->name('business-workflows.pause');
        Route::post('{id}/resume', 'resume')->whereUuid('id')->name('business-workflows.resume');
        Route::post('{id}/cancel', 'cancel')->whereUuid('id')->name('business-workflows.cancel');
        Route::post('{id}/clarify', 'clarify')->whereUuid('id')->name('business-workflows.clarify');
        Route::post('{id}/validate', 'validateStep')->whereUuid('id')->name('business-workflows.validate');
        Route::post('{id}/verify-event', 'verifyEvent')->whereUuid('id')->name('business-workflows.verify-event');
        Route::post('{id}/link-proposal', 'linkProposal')->whereUuid('id')->name('business-workflows.link-proposal');
        Route::post('{id}/verify-return', 'verifyReturn')->whereUuid('id')->name('business-workflows.verify-return');
        Route::post('{id}/reconcile', 'reconcile')->whereUuid('id')->name('business-workflows.reconcile');
    });

    // Cross-chat scoped AI answer memory (session-authenticated workspace routes)
    Route::prefix('memory')->controller(\App\Http\Controllers\Api\V1\AiMemoryController::class)->group(function () {
        Route::get('/', 'index')->name('memory.index');
        Route::delete('{id}', 'destroy')->whereUuid('id')->name('memory.destroy');
    });

    // Phase 2.3: Multimodal Uploads, Preview & Extractions (Session-authenticated workspace routes)
    Route::prefix('media')->controller(\App\Http\Controllers\Api\V1\AiMediaController::class)->group(function () {
        Route::get('processing-tasks', 'listProcessingTasks')->name('media.processing-tasks.index');
        Route::post('processing-tasks', 'createProcessingTask')->name('media.processing-tasks.store');
        Route::get('processing-tasks/{taskId}', 'showProcessingTask')->whereUuid('taskId')->name('media.processing-tasks.show');
        Route::post('stock-family-rules', 'stockFamilyRules')->middleware('throttle:30,1')->name('media.stock-family-rules');
        Route::post('processing-tasks/{taskId}/conversation', 'batchTurn')->whereUuid('taskId')->name('media.batch-turn');
        Route::post('processing-tasks/{taskId}/orders/{index}', 'opticalOrder')->whereUuid('taskId')->whereNumber('index')->name('media.optical-order');
        Route::post('register-aliases/{matchId}/revoke', 'revokeRegisterAlias')->whereNumber('matchId')->name('media.register-alias.revoke');
        Route::post('processing-tasks/{taskId}/retry', 'retryProcessingTask')->whereUuid('taskId')->name('media.processing-tasks.retry');
        Route::post('processing-tasks/{taskId}/cancel', 'cancelProcessingTask')->whereUuid('taskId')->name('media.processing-tasks.cancel');
        Route::post('/', 'store')->name('media.store');
        Route::post('prepare', 'prepare')->name('media.prepare');
        Route::get('{id}', 'show')->whereUuid('id')->name('media.show');
        Route::get('{id}/preview', 'preview')->whereUuid('id')->name('media.preview');
        Route::post('{id}/extract', 'extract')->whereUuid('id')->name('media.extract');
        Route::get('{id}/extraction', 'extraction')->whereUuid('id')->name('media.extraction');
        Route::patch('{id}/extraction', 'updateExtraction')->whereUuid('id')->name('media.extraction.update');
        Route::post('{id}/confirm', 'confirm')->whereUuid('id')->name('media.confirm');
        Route::post('{id}/prepare', 'prepareExisting')->whereUuid('id')->name('media.prepare-existing');
        Route::post('{id}/handoff', 'handoff')->whereUuid('id')->name('media.handoff');
        Route::delete('{id}', 'destroy')->whereUuid('id')->name('media.destroy');
    });
});

// Developer portal: multi-tenant SaaS licensing, plans, module entitlements, tenant onboarding, screen switches & admin logins.
Route::middleware(['auth', 'active', 'common'])->prefix('developer')->name('developer.')->controller(\App\Http\Controllers\DeveloperController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('tenants', 'storeTenant')->name('tenants.store');
    Route::post('groups', 'storeGroup')->name('groups.store');
    Route::post('groups/{group}', 'updateGroup')->whereNumber('group')->name('groups.update');
    Route::delete('groups/{group}', 'deleteGroup')->whereNumber('group')->name('groups.destroy');
    Route::post('tenants/{company}/group', 'assignGroup')->whereNumber('company')->name('tenants.group');
    Route::post('tenants/{company}/plan', 'assignPlan')->whereNumber('company')->name('tenants.plan');
    Route::post('tenants/{company}/modules', 'saveModules')->whereNumber('company')->name('tenants.modules');
    Route::post('tenants/{company}/lifecycle', 'lifecycle')->whereNumber('company')->name('tenants.lifecycle');
    Route::post('tenants/{company}/switches', 'switches')->whereNumber('company')->name('tenants.switches');
    Route::post('tenants/{company}/profile', 'applyIndustry')->whereNumber('company')->name('tenants.profile');
    Route::post('tenants/{company}/branches', 'storeBranch')->whereNumber('company')->name('tenants.branches.store');
    Route::post('tenants/{company}/branches/{branch}/gates', 'updateBranchGate')->whereNumber(['company', 'branch'])->name('tenants.branches.gates');
    Route::post('tenants/{company}/branches/{branch}/admin', 'assignBranchAdmin')->whereNumber(['company', 'branch'])->name('tenants.branches.admin');
    Route::post('tenants/{company}/owner', 'assignOwner')->whereNumber('company')->name('tenants.owner');
    Route::post('tenants/{company}/users/{user}/matrix', 'updateUserMatrix')->whereNumber(['company', 'user'])->name('tenants.users.matrix');
    Route::post('activations/{user}/approve', 'approvePendingUser')->whereNumber('user')->name('activations.approve');
    Route::post('plans', 'storePlan')->name('plans.store');
    Route::post('plans/{plan}', 'updatePlan')->whereNumber('plan')->name('plans.update');
    Route::post('plans/{plan}/toggle', 'togglePlan')->whereNumber('plan')->name('plans.toggle');
    Route::post('admins', 'storeAdmin')->name('admins.store');
    Route::post('admins/{user}/status', 'status')->whereNumber('user')->name('admins.status');
    Route::post('admins/{user}/password', 'password')->whereNumber('user')->name('admins.password');
    Route::post('admins/{user}/companies', 'companies')->whereNumber('user')->name('admins.companies');
    Route::delete('admins/{user}', 'destroyAdmin')->whereNumber('user')->name('admins.destroy');
    Route::post('switches', 'switches')->name('switches');
    Route::post('ai-engine', 'updateAiEngine')->name('ai-engine.update');
});

Route::group(['middleware' => 'auth'], function () {
    Route::controller(HomeController::class)->group(function () {
        Route::get('home', 'home');
    });
});

Route::group(['middleware' => ['common', 'auth', 'active', 'legacy.company']], function () {

    // Company document attachments are delivered only to members of the owning company.
    Route::get('secure-documents/{folder}/{file}', [\App\Http\Controllers\DocumentFileController::class, 'show'])
        ->where(['folder' => '[a-z_-]+', 'file' => '[^/]+'])->name('documents.file');

    Route::get('/languages', [LanguageController::class, 'index'])->name('languages');
    Route::post('/languages/create', [LanguageController::class, 'store']);
    Route::post('/languages/{id}/set-default', [LanguageController::class, 'setDefault']);
    Route::put('/languages/{id}', [LanguageController::class, 'update']);
    Route::delete('/languages/{id}', [LanguageController::class, 'destroy']);

    Route::get('/translations', [TranslationController::class, 'index'])->name('translations');
    Route::get('/translations/{locale}', [TranslationController::class, 'fetchByLanguage']);
    Route::post('/translations', [TranslationController::class, 'store']);
    Route::put('/translations/{id}', [TranslationController::class, 'update']);
    Route::delete('/translations/{id}', [TranslationController::class, 'destroy']);

    Route::controller(HomeController::class)->group(function () {
        Route::get('/', 'index');
        Route::get('/dashboard', 'dashboard')->name('dashboard');

        Route::get('new-release', 'newVersionReleasePage')->name('new-release');
        Route::post('version-upgrade', 'versionUpgrade')->name('version-upgrade');

        Route::get('/yearly-best-selling-price', 'yearlyBestSellingPrice');
        Route::get('/yearly-best-selling-qty', 'yearlyBestSellingQty');
        Route::get('/monthly-best-selling-qty', 'monthlyBestSellingQty');
        Route::get('/recent-sale', 'recentSale');
        Route::get('/recent-purchase', 'recentPurchase');
        Route::get('/recent-quotation', 'recentQuotation');
        Route::get('/recent-payment', 'recentPayment');
        Route::get('switch-theme/{theme}', 'switchTheme')->name('switchTheme');
        Route::get('/dashboard-filter/{start_date}/{end_date}/{warehouse_id}', 'dashboardFilter');
        Route::get('addon-list', 'addonList');
        Route::get('my-transactions/{year}/{month}', 'myTransaction');
    });

    // Need to check again
    Route::resource('products', ProductController::class)->except(['show']);
    Route::controller(ProductController::class)->group(function () {
        Route::post('products/product-data', 'productData');
        Route::get('products/gencode', 'generateCode')->name('product.gencode');
        Route::get('products/search', 'search');
        Route::get('products/saleunit/{id}', 'saleUnit')->name('product-saleunit');
        Route::get('products/getdata/{id}/{variant_id}', 'getData')->name('products.getdata');
        Route::get('products/product_warehouse/{id}', 'productWarehouseData')->name('product.warehouse');
        Route::get('products/print_barcode', 'printBarcode')->name('product.printBarcode');
        Route::get('products/lims_product_search', 'limsProductSearch')->name('product.search');
        Route::post('products/deletebyselection', 'deleteBySelection')->name('products.deletebyselection');
        Route::post('products/update', 'updateProduct')->name('products.updateProduct');
        Route::get('products/variant-data/{id}', 'variantData');
        Route::get('products/history', 'history')->name('products.history');
        Route::post('products/sale-history-data', 'saleHistoryData');
        Route::post('products/purchase-history-data', 'purchaseHistoryData');
        Route::post('products/sale-return-history-data', 'saleReturnHistoryData');
        Route::post('products/purchase-return-history-data', 'purchaseReturnHistoryData');

        Route::post('importproduct', [\App\Http\Controllers\ReviewedProductImportController::class, 'preview'])->name('product.import');
        Route::post('exportproduct', 'exportProduct')->name('product.export');
        Route::get('products/all-product-in-stock', 'allProductInStock')->name('product.allProductInStock');
        Route::get('products/show-all-product-online', 'showAllProductOnline')->name('product.showAllProductOnline');
        Route::get('check-batch-availability/{product_id}/{batch_no}/{warehouse_id}', 'checkBatchAvailability');
        Route::get('product-price/{id}', 'getProductPrice');
    });

    Route::post('products/quick-store', [App\Http\Controllers\CommercialController::class, 'quickStoreProduct'])->name('products.quick-store');
    Route::get('products/{id}/quick-edit', [App\Http\Controllers\CommercialController::class, 'quickEditProduct'])->whereNumber('id')->name('products.quick-edit');
    Route::post('products/{id}/quick-update', [App\Http\Controllers\CommercialController::class, 'quickUpdateProduct'])->whereNumber('id')->name('products.quick-update');
    Route::post('categories/quick-store', [App\Http\Controllers\CommercialController::class, 'quickStoreCategory'])->name('categories.quick-store');
    Route::post('brands/quick-store', [App\Http\Controllers\CommercialController::class, 'quickStoreBrand'])->name('brands.quick-store');
    Route::post('parties/quick-store', [App\Http\Controllers\CommercialController::class, 'quickStoreParty'])->name('parties.quick-store');
    Route::post('parties/gst-lookup', [App\Http\Controllers\CommercialController::class, 'gstLookup'])->name('parties.gst-lookup');
    Route::post('parties/gst-search-name', [App\Http\Controllers\CommercialController::class, 'gstSearchByName'])->name('parties.gst-search-name');



    Route::get('language_switch/{id}', [LanguageController::class, 'switchLanguage']);

    Route::resource('role', RoleController::class);
    Route::controller(RoleController::class)->group(function () {
        Route::get('role/permission/{id}', 'permission')->name('role.permission');
        Route::post('role/set_permission', 'setPermission')->name('role.setPermission');
    });

    //Sms Template
    Route::resource('smstemplates', SmsTemplateController::class);
    Route::resource('unit', UnitController::class)->only(['index', 'store', 'edit', 'update', 'destroy'])->where(['unit' => '[0-9]+']);
    Route::controller(UnitController::class)->group(function () {
        Route::post('importunit', 'importUnit')->name('unit.import');
        Route::post('unit/deletebyselection', 'deleteBySelection');
        Route::get('unit/lims_unit_search', 'limsUnitSearch')->name('unit.search');
    });

    Route::controller(CategoryController::class)->group(function () {
        Route::post('category/import', 'import')->name('category.import');
        Route::post('category/deletebyselection', 'deleteBySelection');
        Route::post('category/category-data', 'categoryData');
    });
    Route::resource('category', CategoryController::class);

    Route::resource('product_types', ProductTypeController::class);
    Route::resource('product_type', ProductTypeController::class);


    Route::controller(BrandController::class)->group(function () {
        Route::post('importbrand', 'importBrand')->name('brand.import');
        Route::post('brand/deletebyselection', 'deleteBySelection');
        Route::get('brand/lims_brand_search', 'limsBrandSearch')->name('brand.search');
    });
    Route::resource('brand', BrandController::class);


    Route::controller(SupplierController::class)->group(function () {
        Route::post('importsupplier', 'importSupplier')->name('supplier.import');
        Route::post('supplier/deletebyselection', 'deleteBySelection');
        Route::post('suppliers/clear-due', 'clearDue')->name('supplier.clearDue');
        Route::get('suppliers/all', 'suppliersAll')->name('supplier.all');
        Route::get('suppliers/ledger/{id}', 'ledger')->name('suppliers.ledger');
        Route::get('supplier-due/{id}', 'supplierDue')->name('supplier.due');
        Route::get('suppliers/{supplier_id}', 'supplierPayments')->name('suppliers.payments');
    });
    Route::resource('supplier', SupplierController::class);


    Route::controller(WarehouseController::class)->group(function () {
        Route::post('importwarehouse', 'importWarehouse')->name('warehouse.import');
        Route::post('warehouse/deletebyselection', 'deleteBySelection');
        Route::get('warehouse/lims_warehouse_search', 'limsWarehouseSearch')->name('warehouse.search');
        Route::get('warehouse/all', 'warehouseAll')->name('warehouse.all');
    });
    Route::resource('warehouse', WarehouseController::class);

    Route::resource('printers', PrinterController::class);

    Route::resource('tables', TableController::class);
    Route::resource('area', AreaController::class);
    Route::resource('agent', AgentController::class);
    Route::resource('bill-sundry', BillSundryController::class);
    Route::resource('sale-type', SaleTypeController::class);
    Route::resource('purchase-type', PurchaseTypeController::class);
    Route::resource('standard-remark', StandardRemarkController::class);
    Route::resource('document-series', DocumentSeriesController::class);
    Route::post('delivery-challans/{id}/convert-to-sale', [DeliveryChallanController::class, 'convertToSale'])->name('delivery-challans.convert-to-sale');
    Route::post('delivery-challans/{id}/return', [DeliveryChallanController::class, 'returnGoods'])->name('delivery-challans.return');
    Route::post('goods-received-notes/{id}/return', [GoodsReceivedNoteController::class, 'returnGoods'])->name('goods-received-notes.return');
    Route::resource('delivery-challans', DeliveryChallanController::class)->except(['create', 'edit']);
    Route::post('goods-received-notes/{id}/convert-to-purchase', [GoodsReceivedNoteController::class, 'convertToPurchase'])->name('goods-received-notes.convert-to-purchase');
    Route::resource('goods-received-notes', GoodsReceivedNoteController::class)->except(['create', 'edit']);


    Route::controller(TaxController::class)->group(function () {
        Route::post('importtax', 'importTax')->name('tax.import');
        Route::post('tax/deletebyselection', 'deleteBySelection');
        Route::get('tax/lims_tax_search', 'limsTaxSearch')->name('tax.search');
    });
    Route::resource('tax', TaxController::class);


    Route::controller(CustomerGroupController::class)->group(function () {
        Route::post('importcustomer_group', 'importCustomerGroup')->name('customer_group.import');
        Route::post('customer_group/deletebyselection', 'deleteBySelection');
        Route::get('customer_group/lims_customer_group_search', 'limsCustomerGroupSearch')->name('customer_group.search');
        Route::get('customer_group/all', 'customerGroupAll')->name('customer_group.all');
    });
    Route::resource('customer_group', CustomerGroupController::class);


    Route::resource('discount-plans', DiscountPlanController::class);
    Route::resource('discounts', DiscountController::class);
    Route::get('discounts/product-search/{code}', [DiscountController::class, 'productSearch']);


    Route::controller(CustomerController::class)->group(function () {
        Route::post('importcustomer', 'importCustomer')->name('customer.import');
        Route::post('customer/deletebyselection', 'deleteBySelection');
        Route::get('customer/lims_customer_search', 'limsCustomerSearch')->name('customer.search');
        Route::post('customers/clear-due', 'clearDue')->name('customer.clearDue');
        Route::post('customers/customer-data', 'customerData');
        Route::get('customers/all', 'customersAll')->name('customer.all');

        // customer deposit route
        Route::get('customer/getDeposit/{id}', 'getDeposit');
        Route::post('customer/add_deposit', 'addDeposit')->name('customer.addDeposit');
        Route::post('customer/update_deposit', 'updateDeposit')->name('customer.updateDeposit');
        Route::post('customer/deleteDeposit', 'deleteDeposit')->name('customer.deleteDeposit');

        //customer points route
        Route::post('customer/deletePoints', 'deletePoints')->name('customer.deletePoints');
        Route::post('customer/add-point', 'addPoint')->name('customer.addPoint');
        Route::get('customer/getPoints/{id}', 'getPoints');
        Route::post('customer/update_point', 'updatePoint')->name('customer.updatePoint');
        Route::get('customers/{customer_id}', 'customerPayments')->name('customers.payments');
        Route::get('customers/ledger/{id}', 'ledger')->name('customers.ledger');
    });

    Route::resource('customer', CustomerController::class)->where(['customer' => '[0-9]+']);


    Route::controller(BillerController::class)->group(function () {
        Route::post('importbiller', 'importBiller')->name('biller.import');
        Route::post('biller/deletebyselection', 'deleteBySelection');
        Route::get('biller/lims_biller_search', 'limsBillerSearch')->name('biller.search');
    });
    Route::resource('biller', BillerController::class);


    Route::controller(SaleController::class)->group(function () {
        Route::post('sales/sale-data', 'saleData');
        Route::post('sales/sendmail', 'sendMail')->name('sale.sendmail');
        Route::get('sales/sale_by_csv', 'saleByCsv')->middleware('permission:sales-import');
        Route::get('sales/deleted_data', 'showDeletedSales')
            ->middleware('hasPermanentDeletePermission');
        Route::delete('sales/force-delete-selected', 'forceDeleteSelected')
            ->name('sales.forceDeleteSelected')
            ->middleware('hasPermanentDeletePermission');
        Route::delete('sales/{id}/force-delete', 'forceDelete')
            ->name('sales.forceDelete')
            ->middleware('hasPermanentDeletePermission');
        Route::get('sales/product_sale/{id}', 'productSaleData');
        Route::get('sales/get-sale/{id}', 'getSale');
        Route::get('sales/{id}/json', 'getSaleJson');
        Route::get('sales/{id}', 'show')->whereNumber('id')->name('sales.show');
        Route::post('sales/{id}/convert-to-gst', [\App\Http\Controllers\CommercialController::class, 'convertToGst'])->defaults('kind', 'sale')->name('sales.convert-to-gst');
        Route::post('importsale', 'importSale')->name('sale.import');
        Route::get('pos/{id?}', 'posSale')->name('sale.pos');
        Route::get('sales/recent-sale', 'recentSale');
        Route::get('sales/recent-draft', 'recentDraft');
        Route::get('sales/lims_sale_search', 'limsSaleSearch')->name('sale.search');
        Route::get('sales/lims_product_search', 'limsProductSearch')->name('product_sale.search');
        Route::get('sales/getcustomergroup/{id}', 'getCustomerGroup')->name('sale.getcustomergroup');

        Route::get('sales/getproduct/{id}', 'getProduct')->name('sale.getproduct');

        Route::get('sales/getproducts/{warehouse_id}/{key}/{value}', 'getProducts');

        Route::get('sales/search/{warehouse_id}/{search}', 'search');

        Route::get('sales/get_gift_card', 'getGiftCard');
        Route::get('sales/paypalSuccess', 'paypalSuccess');
        Route::get('sales/paypalPaymentSuccess/{id}', 'paypalPaymentSuccess');
        Route::get('sales/gen_invoice/{id}', 'genInvoice')->name('sale.invoice');
        Route::get('sales/lab_receipt/{id}', 'genLabReceipt')->name('sale.lab_receipt');
        Route::get('sales/bulk-lab-receipts', 'bulkLabReceipts')->name('sale.bulk_lab_receipts');
        Route::get('sales/bulk-invoices', 'bulkInvoices')->name('sale.bulk_invoices');
        Route::get('sales/next-lab-no', 'nextLabNo')->name('sale.lab_no.next');
        Route::post('sales/update-lab-no/{id}', 'updateLabNo')->name('sale.lab_no.update');
        Route::get('sales/address-print/{id}', 'addressPrint')->name('sale.address_print');
        Route::get('sales/packing_slip/{id}', 'packingSlip')->name('sale.packing_slip');
        Route::post('sales/add_payment', 'addPayment')->name('sale.add-payment');
        Route::get('sales/getpayment/{id}', 'getPayment')->name('sale.get-payment');
        Route::post('sales/updatepayment', 'updatePayment')->name('sale.update-payment');
        Route::post('sales/deletepayment', 'deletePayment')->name('sale.delete-payment');
        Route::post('sales/deletebyselection', 'deleteBySelection');
        Route::get('customer-display', 'customerDisplay')->name('sales.customerDisplay');
        Route::get('sales/print-last-reciept', 'printLastReciept')->name('sales.printLastReciept');
        Route::get('sales/today-sale', 'todaySale');
        Route::get('sales/today-profit/{warehouse_id}', 'todayProfit');
        Route::get('sales/check-discount', 'checkDiscount');
        Route::get('sales/get-sold-items/{id}', 'getSoldItem');
        Route::post('sales/sendsms', 'sendSMS')->name('sale.sendsms');
        Route::post('sales/whatsapp-notification', 'whatsappNotificationSend')->name('sale.wappnotification');
        Route::get('customer-sales/{customer_id}', 'customerSales')->name('sales.customer');
    });
    Route::resource('sales', SaleController::class)->except('show');

    Route::get('/installmentplan/{id}', [InstallmentPlanController::class, 'show'])->name('installmentplan.show');

    Route::post('/razorpay/pay', [RazorpayController::class, 'createOrder']);
    Route::post('/razorpay/verify', [RazorpayController::class, 'verifyPayment']);

    Route::controller(PackingSlipController::class)->group(function () {
        Route::prefix('packing-slips')->group(function () {
            Route::get('/', 'index')->name('packingSlip.index');
            Route::post('packing-slip-data', 'packingSlipData');
            Route::post('store', 'store')->name('packingSlip.store');
            Route::post('delete/{id}', 'delete')->name('packingSlip.delete');
            Route::get('invoice/{id}', 'genInvoice')->name('packingSlip.genInvoice');
            Route::get('sale/{sale_id}', 'bySale')->whereNumber('sale_id')->name('packingSlip.bySale');
            Route::get('bill/{bill_id}', 'byBill')->whereNumber('bill_id')->name('packingSlip.byBill');
            Route::match(['get', 'post'], 'combined', 'combined')->name('packingSlip.combined');
            Route::match(['get', 'post'], 'bulk', 'bulk')->name('packingSlip.bulk');
        });
    });

    Route::controller(ChallanController::class)->group(function () {
        Route::prefix('challans')->group(function () {
            Route::get('/', 'index')->name('challan.index');
            Route::post('challan-data', 'challanData');
            Route::post('create', 'create')->name('challan.create');
            Route::post('store', 'store')->name('challan.store');
            Route::get('invoice/{id}', 'genInvoice')->name('challan.genInvoice');
            Route::get('money-reciept/{id}', 'moneyReciept')->name('challan.moneyReciept');
            Route::get('finalize/{id}', 'finalize')->name('challan.finalize');
            Route::post('update/{id}', 'update')->name('challan.update');
        });
    });

    Route::controller(DeliveryController::class)->group(function () {
        Route::prefix('delivery')->group(function () {
            Route::get('/', 'index')->name('delivery.index');
            Route::get('delivery_list_data', 'deliveryListData');
            Route::get('product_delivery/{id}', 'productDeliveryData');
            Route::get('create/{id}', 'create');
            Route::post('store', 'store')->name('delivery.store');
            Route::post('sendmail', 'sendMail')->name('delivery.sendMail');
            Route::get('{id}/edit', 'edit');
            Route::post('update', 'update')->name('delivery.update');
            Route::post('deletebyselection', 'deleteBySelection');
            Route::post('delete/{id}', 'delete')->name('delivery.delete');
        });
    });


    Route::controller(QuotationController::class)->group(function () {
        Route::prefix('quotations')->group(function () {
            Route::post('quotation-data', 'quotationData')->name('quotations.data');
            Route::get('product_quotation/{id}', 'productQuotationData');
            Route::get('lims_product_search', 'limsProductSearch')->name('product_quotation.search');
            Route::get('getcustomergroup/{id}', 'getCustomerGroup')->name('quotation.getcustomergroup');
            Route::get('getproduct/{id}', 'getProduct')->name('quotation.getproduct');
            Route::get('{id}/create_sale', 'createSale')->name('quotation.create_sale');
            Route::get('{id}/create_purchase', 'createPurchase')->name('quotation.create_purchase');
            Route::get('{id}/conversion', 'conversionData')->whereNumber('id')->name('quotation.conversion');
            Route::post('sendmail', 'sendMail')->name('quotation.sendmail');
            Route::post('deletebyselection', 'deleteBySelection');
        });
    });
    Route::resource('quotations', QuotationController::class);


    Route::controller(PurchaseController::class)->group(function () {
        Route::prefix('purchases')->group(function () {
            Route::post('purchase-data', 'purchaseData')->name('purchases.data');
            Route::get('product_purchase/{id}', 'productPurchaseData');
            Route::get('lims_product_search', 'limsProductSearch')->name('product_purchase.search');
            Route::post('add_payment', 'addPayment')->name('purchase.add-payment');
            Route::get('getpayment/{id}', 'getPayment')->name('purchase.get-payment');
            Route::post('updatepayment', 'updatePayment')->name('purchase.update-payment');
            Route::post('deletepayment', 'deletePayment')->name('purchase.delete-payment');
            Route::get('purchase_by_csv', 'purchaseByCsv')->middleware('permission:purchases-import');
            Route::get('deleted_data', 'showDeletedPurchases')
                ->middleware('hasPermanentDeletePermission');
            Route::get('duplicate/{id}', 'duplicate')->name('purchase.duplicate');
            Route::post('deletebyselection', 'deleteBySelection');
            Route::delete('force-delete-selected', 'forceDeleteSelected')
                ->name('purchases.forceDeleteSelected')
                ->middleware('hasPermanentDeletePermission');
            Route::delete('{id}/force-delete', 'forceDelete')
                ->name('purchases.forceDelete')
                ->middleware('hasPermanentDeletePermission');
            Route::post('{id}/convert-to-gst', [\App\Http\Controllers\CommercialController::class, 'convertToGst'])->defaults('kind', 'purchase')->name('purchases.convert-to-gst');
            Route::get('supplier/{supplier_id}', 'supplierPurchase')->name('purchase.supplier');
        });
        Route::post('importpurchase', 'importPurchase')->name('purchase.import');
    });
    Route::resource('purchases', PurchaseController::class);



    Route::controller(TransferController::class)->group(function () {
        Route::prefix('transfers')->group(function () {
            Route::post('transfer-data', 'transferData')->name('transfers.data');
            Route::get('product_transfer/{id}', 'productTransferData');
            Route::get('transfer_by_csv', 'transferByCsv')->middleware('permission:transfers-import');
            Route::get('getproduct/{id}', 'getProduct')->name('transfers.getproduct');
            Route::put('change-status/{id}', 'changeStatus')->name('transfers.changeStatus');
            Route::get('lims_product_search', 'limsProductSearch')->name('product_transfer.search');
            Route::post('deletebyselection', 'deleteBySelection');
        });
        Route::post('importtransfer', 'importTransfer')->name('transfer.import');
    });
    Route::resource('transfers', TransferController::class);



    Route::controller(AdjustmentController::class)->group(function () {
        Route::get('qty_adjustment/getproduct/{id}', 'getProduct')->name('adjustment.getproduct');
        Route::get('qty_adjustment/lims_product_search', 'limsProductSearch')->name('product_adjustment.search');
        Route::post('qty_adjustment/deletebyselection', 'deleteBySelection');
    });
    Route::resource('qty_adjustment', AdjustmentController::class);


    Route::controller(ReturnController::class)->group(function () {
        Route::prefix('return-sale')->group(function () {
            Route::post('return-data', 'returnData');
            Route::get('getcustomergroup/{id}', 'getCustomerGroup')->name('return-sale.getcustomergroup');
            Route::post('sendmail', 'sendMail')->name('return-sale.sendmail');
            Route::get('getproduct/{id}', 'getProduct')->name('return-sale.getproduct');
            Route::get('lims_product_search', 'limsProductSearch')->name('product_return-sale.search');
            Route::get('product_return/{id}', 'productReturnData');
            Route::post('deletebyselection', 'deleteBySelection');
        });
    });
    Route::resource('return-sale', ReturnController::class);


    Route::controller(ReturnPurchaseController::class)->group(function () {
        Route::prefix('return-purchase')->group(function () {
            Route::post('return-data', 'returnData');
            Route::get('getcustomergroup/{id}', 'getCustomerGroup')->name('return-purchase.getcustomergroup');
            Route::post('sendmail', 'sendMail')->name('return-purchase.sendmail');
            Route::get('getproduct/{id}', 'getProduct')->name('return-purchase.getproduct');
            Route::get('lims_product_search', 'limsProductSearch')->name('product_return-purchase.search');
            Route::get('product_return/{id}', 'productReturnData');
            Route::post('deletebyselection', 'deleteBySelection');
        });
    });
    Route::resource('return-purchase', ReturnPurchaseController::class);


    Route::controller(ReportController::class)->group(function () {
        Route::prefix('report')->group(function () {
            Route::prefix('warranty')->name('warranty.reports.')->controller(\App\Http\Controllers\Warranty\WarrantyReportController::class)->group(function () {
                Route::get('register', 'register')->name('register');
                Route::get('claims', 'claims')->name('claims');
                Route::get('periodic-billing', 'periodicBilling')->name('periodic_billing');
            });
            Route::match(['get', 'post'], 'product_quantity_alert', 'productQuantityAlert')->name('report.qtyAlert');
            Route::match(['get', 'post'], 'qty_alert_report', 'productQuantityAlert');
            Route::match(['get', 'post'], 'daily-sale-objective', 'dailySaleObjective')->name('report.dailySaleObjective');
            Route::match(['get', 'post'], 'daily_sale_objective', 'dailySaleObjective');
            Route::post('daily-sale-objective-data', 'dailySaleObjectiveData');
            Route::get('product-expiry', 'productExpiry')->name('report.productExpiry');
            Route::match(['get', 'post'], 'stock', 'stockReport')->name('report.stock');
            Route::match(['get', 'post'], 'stock_report', 'stockReport');
            Route::post('stock_report_data', 'stockReportData')->name('report.stockData');
            Route::get('warehouse_stock', 'warehouseStock')->name('report.warehouseStock');
            Route::get('daily_sale/{year}/{month}', 'dailySale');
            Route::post('daily_sale/{year}/{month}', 'dailySaleByWarehouse')->name('report.dailySaleByWarehouse');
            Route::get('monthly_sale/{year}', 'monthlySale');
            Route::post('monthly_sale/{year}', 'monthlySaleByWarehouse')->name('report.monthlySaleByWarehouse');
            Route::get('daily_purchase/{year}/{month}', 'dailyPurchase');
            Route::post('daily_purchase/{year}/{month}', 'dailyPurchaseByWarehouse')->name('report.dailyPurchaseByWarehouse');
            Route::get('monthly_purchase/{year}', 'monthlyPurchase');
            Route::post('monthly_purchase/{year}', 'monthlyPurchaseByWarehouse')->name('report.monthlyPurchaseByWarehouse');
            Route::get('best_seller', 'bestSeller');
            Route::post('best_seller', 'bestSellerByWarehouse')->name('report.bestSellerByWarehouse');
            Route::get('product_report', 'productReport')->name('report.product');
            Route::post('product_report_data', 'productReportData');
            Route::match(['get', 'post'], 'purchase', 'purchaseReport')->name('report.purchase');
            Route::match(['get', 'post'], 'purchase_report', 'purchaseReport');
            Route::post('purchase_report_data', 'purchaseReportData');
            Route::match(['get', 'post'], 'sale_report', 'saleReport')->name('report.sale');
            Route::post('sale_report_data', 'saleReportData');
            Route::get('challan-report', 'challanReport')->name('report.challan');
            Route::match(['get', 'post'], 'sale-report-chart', 'saleReportChart')->name('report.saleChart');
            Route::match(['get', 'post'], 'sale_report_chart', 'saleReportChart');
            Route::match(['get', 'post'], 'payment_report_by_date', 'paymentReportByDate')->name('report.paymentByDate');
            Route::match(['get', 'post'], 'warehouse_report', 'warehouseReport')->name('report.warehouse');
            Route::post('warehouse-sale-data', 'warehouseSaleData');
            Route::post('warehouse-purchase-data', 'warehousePurchaseData');
            Route::post('warehouse-expense-data', 'warehouseExpenseData');
            Route::post('warehouse-quotation-data', 'warehouseQuotationData');
            Route::post('warehouse-return-data', 'warehouseReturnData');
            Route::match(['get', 'post'], 'user_report', 'userReport')->name('report.user');
            Route::post('user-sale-data', 'userSaleData');
            Route::post('user-purchase-data', 'userPurchaseData');
            Route::post('user-expense-data', 'userExpenseData');
            Route::post('user-quotation-data', 'userQuotationData');
            Route::post('user-payment-data', 'userPaymentData');
            Route::post('user-transfer-data', 'userTransferData');
            Route::post('user-payroll-data', 'userPayrollData');
            Route::match(['get', 'post'], 'biller_report', 'billerReport')->name('report.biller');
            Route::match(['get', 'post'], 'biller', 'billerReport');
            Route::post('biller-sale-data', 'billerSaleData');
            Route::post('biller-quotation-data', 'billerQuotationData');
            Route::post('biller-payment-data', 'billerPaymentData');
            Route::match(['get', 'post'], 'customer_report', 'customerReport')->name('report.customer');
            Route::post('customer-sale-data', 'customerSaleData');
            Route::post('customer-payment-data', 'customerPaymentData');
            Route::post('customer-quotation-data', 'customerQuotationData');
            Route::post('customer-return-data', 'customerReturnData');
            Route::match(['get', 'post'], 'customer-group', 'customerGroupReport')->name('report.customer_group');
            Route::match(['get', 'post'], 'customer_group', 'customerGroupReport');
            Route::get('customer-group/summary-print', 'customerGroupSummaryPrint')->name('report.customerGroupSummaryPrint');
            Route::get('customer-group/excel', 'customerGroupExcel')->name('report.customerGroupExcel');
            Route::post('customer-group-sale-data', 'customerGroupSaleData');
            Route::post('customer-group-payment-data', 'customerGroupPaymentData');
            Route::post('customer-group-quotation-data', 'customerGroupQuotationData');
            Route::post('customer-group-return-data', 'customerGroupReturnData');
            Route::match(['get', 'post'], 'supplier', 'supplierReport')->name('report.supplier');
            Route::match(['get', 'post'], 'supplier_report', 'supplierReport');
            Route::post('supplier-purchase-data', 'supplierPurchaseData');
            Route::post('supplier-payment-data', 'supplierPaymentData');
            Route::post('supplier-return-data', 'supplierReturnData');
            Route::post('supplier-quotation-data', 'supplierQuotationData');
            Route::match(['get', 'post'], 'outstanding-due-report', 'outstandingDuesReport')->name('report.outstandingDues');
            Route::match(['get', 'post'], 'outstanding-dues', 'outstandingDuesReport');
            Route::match(['get', 'post'], 'customer-due-report', 'customerDueReportByDate')->name('report.customerDueByDate');
            Route::post('customer-due-report-data', 'customerDueReportData');
            Route::match(['get', 'post'], 'supplier-due-report', 'supplierDueReportByDate')->name('report.supplierDueByDate');
            Route::post('supplier-due-report-data', 'supplierDueReportData');
        });
    });


    Route::controller(UserController::class)->group(function () {
        Route::get('user/profile/{id}', 'profile')->name('user.profile');
        Route::put('user/update_profile/{id}', 'profileUpdate')->name('user.profileUpdate');
        Route::put('user/changepass/{id}', 'changePassword')->name('user.password');
        Route::get('user/genpass', 'generatePassword');
        Route::post('user/deletebyselection', 'deleteBySelection');
        Route::get('user/notification', 'notificationUsers')->name('user.notification');
        Route::get('user/all', 'allUsers')->name('user.all');
        Route::post('user/toggle-status', [UserController::class, 'toggleStatus'])->name('user.toggleStatus');

    });
    Route::resource('user', UserController::class);


    Route::controller(SettingController::class)->group(function () {
        Route::prefix('setting')->group(function () {
            Route::get('activity-log', 'activityLog')->name('setting.activityLog');
            Route::get('general_setting', 'generalSetting')->name('setting.general');
            Route::post('general_setting_store', 'generalSettingStore')->name('setting.generalStore');

            Route::get('reward-point-setting', 'rewardPointSetting')->name('setting.rewardPoint');
            Route::post('reward-point-setting_store', 'rewardPointSettingStore')->name('setting.rewardPointStore');

            Route::get('general_setting/change-theme/{theme}', 'changeTheme');
            Route::get('mail_setting', 'mailSetting')->name('setting.mail');
            Route::get('sms_setting', 'smsSetting')->name('setting.sms');
            Route::get('createsms', 'createSms')->name('setting.createSms');
            Route::post('sendsms', 'sendSMS')->name('setting.sendSms');
            Route::get('payment-gateways/list', 'gateway')->name('setting.gateway');
            Route::post('payment-gateways/update', 'gatewayUpdate')->name('setting.gateway.update');
            Route::get('hrm_setting', 'hrmSetting')->name('setting.hrm');
            Route::post('hrm_setting_store', 'hrmSettingStore')->name('setting.hrmStore');
            Route::post('mail_setting_store', 'mailSettingStore')->name('setting.mailStore');
            Route::post('sms_setting_store', 'smsSettingStore')->name('setting.smsStore');
            Route::get('pos_setting', 'posSetting')->name('setting.pos');
            Route::post('pos_setting_store', 'posSettingStore')->name('setting.posStore');
            Route::post('empty-database', 'emptyDatabase')->name('setting.emptyDatabase');

        });
        Route::get('backup', 'backup')->name('setting.backup');
    });

    Route::prefix('setting')->name('settings.')->group(function () {
        Route::resource('invoice', InvoiceSettingController::class);
    });

    Route::get('/barcodes/set_default/{id}', [BarcodeController::class, 'setDefault']);
    Route::controller(BarcodeController::class)->group(function () {
        Route::post('barcodes/barcode-data', 'barcodeData')->name('barcodes.data');
    });
    Route::resource('barcodes', BarcodeController::class);


    Route::get('/labels/show', [LabelsController::class, 'show'])->name('print.labels');
    Route::get('/labels/add-product-row', [LabelsController::class, 'addProductRow']);
    Route::get('/labels/print', [LabelsController::class, 'printLabel'])->name('print.label');

    Route::controller(ExpenseCategoryController::class)->group(function () {
        Route::get('expense_categories/gencode', 'generateCode');
        Route::post('expense_categories/import', 'import')->name('expense_category.import');
        Route::post('expense_categories/deletebyselection', 'deleteBySelection');
        Route::get('expense_categories/all', 'expenseCategoriesAll')->name('expense_category.all');
        ;
    });
    Route::resource('expense_categories', ExpenseCategoryController::class);


    Route::controller(ExpenseController::class)->group(function () {
        Route::post('expenses/expense-data', 'expenseData')->name('expenses.data');
        Route::post('expenses/deletebyselection', 'deleteBySelection');
    });
    Route::resource('expenses', ExpenseController::class);

    // IncomeCategory & Income Start
    Route::controller(IncomeCategoryController::class)->group(function () {
        Route::get('income_categories/gencode', 'generateCode');
        Route::post('income_categories/import', 'import')->name('income_category.import');
        Route::post('income_categories/deletebyselection', 'deleteBySelection');
        Route::get('income_categories/all', 'incomeCategoriesAll')->name('income_category.all');
        ;
    });
    Route::resource('income_categories', IncomeCategoryController::class);


    Route::controller(IncomeController::class)->group(function () {
        Route::post('incomes/income-data', 'incomeData')->name('incomes.data');
        Route::post('incomes/deletebyselection', 'deleteBySelection');
    });
    Route::resource('incomes', IncomeController::class);
    // IncomeCategory & Income End


    Route::controller(GiftCardController::class)->group(function () {
        Route::get('gift_cards/gencode', 'generateCode');
        Route::post('gift_cards/recharge/{id}', 'recharge')->name('gift_cards.recharge');
        Route::post('gift_cards/deletebyselection', 'deleteBySelection');
    });
    Route::resource('gift_cards', GiftCardController::class);

    Route::resource('couriers', CourierController::class);

    Route::controller(CouponController::class)->group(function () {
        Route::get('coupons/gencode', 'generateCode');
        Route::post('coupons/deletebyselection', 'deleteBySelection');
    });
    Route::resource('coupons', CouponController::class);

    Route::get('phpfileinfo', function () {
        phpinfo();
    })->name('phpfileinfo');


    //accounting routes
    Route::controller(AccountsController::class)->group(function () {
        Route::post('make-default/{id}', 'makeDefault');
        Route::post('account-statement', 'accountStatement')->name('accounts.statement');
        Route::get('accounts/all', 'accountsAll')->name('account.all');
    });
    Route::resource('accounts', AccountsController::class);

    // Double-Entry Accounting & Financial Ledger Routes
    Route::prefix('accounting')->middleware('company.context')->group(function () {
        Route::get('chart-of-accounts', [\App\Http\Controllers\Accounting\ChartOfAccountsController::class, 'index'])->name('accounting.coa');
        Route::post('chart-of-accounts', [\App\Http\Controllers\Accounting\ChartOfAccountsController::class, 'store'])->name('accounting.coa.store');
        Route::put('chart-of-accounts/{id}', [\App\Http\Controllers\Accounting\ChartOfAccountsController::class, 'update'])->name('accounting.coa.update');
        Route::delete('chart-of-accounts/{id}', [\App\Http\Controllers\Accounting\ChartOfAccountsController::class, 'destroy'])->name('accounting.coa.destroy');

        Route::get('journal-entries', [\App\Http\Controllers\Accounting\JournalEntryController::class, 'index'])->name('accounting.journal-entries');
        Route::post('journal-entries', [\App\Http\Controllers\Accounting\JournalEntryController::class, 'store'])->name('accounting.journal-entries.store');
        Route::get('journal-entries/{id}', [\App\Http\Controllers\Accounting\JournalEntryController::class, 'show'])->name('accounting.journal-entries.show');
        Route::get('voucher/entry', [\App\Http\Controllers\Accounting\JournalEntryController::class, 'voucherEntry'])->name('accounting.voucher.entry');
        Route::post('voucher/inline-account', [\App\Http\Controllers\Accounting\JournalEntryController::class, 'inlineAccount'])->name('accounting.voucher.inline-account');
        Route::get('voucher/next-number', [\App\Http\Controllers\Accounting\JournalEntryController::class, 'nextVoucherNumber'])->name('accounting.voucher.next-number');

        Route::get('trial-balance', [\App\Http\Controllers\Accounting\FinancialReportController::class, 'trialBalance'])->name('accounting.trial-balance');
        Route::get('profit-loss', [\App\Http\Controllers\Accounting\FinancialReportController::class, 'profitLoss'])->name('accounting.profit-loss');
        Route::get('balance-sheet', [\App\Http\Controllers\Accounting\FinancialReportController::class, 'balanceSheet'])->name('accounting.balance-sheet');
        Route::get('general-ledger', [\App\Http\Controllers\Accounting\FinancialReportController::class, 'generalLedger'])->name('accounting.general-ledger');
    });


    Route::resource('money-transfers', MoneyTransferController::class);


    //HRM routes
    Route::post('departments/deletebyselection', [DepartmentController::class, 'deleteBySelection']);
    Route::resource('departments', DepartmentController::class);
    Route::resource('designations', DesignationController::class);
    Route::resource('shift', ShiftController::class);
    Route::resource('overtime', OvertimeController::class);
    Route::resource('leave-type', LeaveTypeController::class);
    Route::resource('leave', LeaveController::class);
    Route::get('hrm-panel', [HrmController::class, 'index'])->name('hrm-panel');
    Route::resource('sale-agents', SaleAgentController::class)->except('show');
    Route::get('/payroll/monthly-data', [PayrollController::class, 'monthlyData'])->name('payroll.monthlyData');
    Route::get('payroll/get-employees-by-warehouse', [PayrollController::class, 'getEmployeesByWarehouse'])->name('payroll.getEmployeesByWarehouse');
    Route::post('payroll/store-multiple', [PayrollController::class, 'storeMultiple'])->name('payroll.storeMultiple');
    Route::post('payroll/generate', [PayrollController::class, 'generateCards'])->name('payroll.generateCards');





    Route::post('employees/deletebyselection', [EmployeeController::class, 'deleteBySelection']);
    Route::resource('employees', EmployeeController::class);


    Route::post('payroll/deletebyselection', [PayrollController::class, 'deleteBySelection']);
    Route::resource('payroll', PayrollController::class);


    Route::post('attendance/delete/{date}/{employee_id}', [AttendanceController::class, 'delete'])->name('attendances.delete');
    Route::post('attendance/deletebyselection', [AttendanceController::class, 'deleteBySelection']);
    Route::post('attendance/importDeviceCsv', [AttendanceController::class, 'importDeviceCsv'])->name('attendances.importDeviceCsv');
    Route::resource('attendance', AttendanceController::class);

    Route::controller(StockCountController::class)->group(function () {
        Route::post('stock-count/finalize', 'finalize')->name('stock-count.finalize');
        Route::get('stock-count/stockdif/{id}', 'stockDif');
        Route::get('stock-count/{id}/qty_adjustment', 'qtyAdjustment')->name('stock-count.adjustment');
    });
    Route::resource('stock-count', StockCountController::class);


    Route::controller(HolidayController::class)->group(function () {
        Route::post('holidays/deletebyselection', 'deleteBySelection');
        Route::get('approve-holiday/{id}', 'approveHoliday')->name('approveHoliday');
        Route::get('holidays/my-holiday/{year}/{month}', 'myHoliday')->name('myHoliday');
    });
    Route::resource('holidays', HolidayController::class);


    Route::controller(CashRegisterController::class)->group(function () {
        Route::prefix('cash-register')->group(function () {
            Route::get('/', 'index')->name('cashRegister.index');
            Route::get('check-availability/{warehouse_id}', 'checkAvailability')->name('cashRegister.checkAvailability');
            Route::post('store', 'store')->name('cashRegister.store');
            Route::get('getDetails/{id}', 'getDetails');
            Route::post('close', 'close')->name('cashRegister.close');
        });
    });


    Route::controller(NotificationController::class)->group(function () {
        Route::prefix('notifications')->group(function () {
            Route::get('/', 'index')->name('notifications.index');
            Route::post('store', 'store')->name('notifications.store');
            Route::get('mark-as-read', 'markAsRead');
        });
    });


    Route::resource('currency', CurrencyController::class);

    Route::resource('custom-fields', CustomFieldController::class);

    Route::controller(AddonInstallController::class)->group(function () {
        Route::post('saas-install', 'saasInstall')->name('saas.install');
        Route::post('ecommerce-install', 'ecommerceInstall')->name('ecommerce.install');
        Route::post('woocommerce-install', 'woocommerceInstall')->name('woocommerce.install');
        Route::post('api-install', 'apiInstall')->name('api.install');
    });

    // Addon Management & SaaS Feature Toggles
    Route::post('addon/toggle', [HomeController::class, 'addonToggle'])->name('addon.toggle');

    // Module: Damage Stock Write-offs
    Route::controller(\App\Http\Controllers\DamageStockController::class)->group(function () {
        Route::get('damage-stock', 'index')->name('damage-stock.index');
        Route::post('damage-stock', 'store')->name('damage-stock.store');
    });

    // Module: Installment Plans & Consumer Financing
    Route::controller(\App\Http\Controllers\InstallmentPlanController::class)->group(function () {
        Route::get('installmentplan', 'index')->name('installmentplan.index');
        Route::post('installmentplan', 'store')->name('installmentplan.store');
    });

    // Module: Counter Product Exchange & Returns
    Route::controller(\App\Http\Controllers\ExchangeController::class)->group(function () {
        Route::get('exchange', 'index')->name('exchange.index');
        Route::get('exchange/create', 'create')->name('exchange.create');
        Route::post('exchange', 'store')->name('exchange.store');
    });

    // Accounting Extended: Cash Flow, Periodic Inventory Close, Semantic Mappings
    Route::prefix('accounting')->middleware('company.context')->group(function () {
        Route::controller(\App\Http\Controllers\Accounting\VoucherController::class)->group(function () {
            Route::get('vouchers', 'index')->name('accounting.vouchers');
            Route::get('vouchers/{id}', 'show')->whereNumber('id')->name('accounting.vouchers.show');
            Route::post('vouchers', 'store')->name('accounting.vouchers.store');
            Route::post('journal-entries/{id}/reverse', 'reverse')->name('accounting.journal.reverse');
            Route::get('open-items', 'openItems')->name('accounting.open-items');
            Route::post('allocations', 'allocate')->name('accounting.allocations.store');
            Route::post('allocations/{id}/reverse', 'reverseAllocation')->name('accounting.allocations.reverse');
            Route::post('period', 'period')->name('accounting.period');
            Route::post('settlement-accounts/{id}/link', 'linkAccount')->name('accounting.settlement-accounts.link');
            Route::get('day-book', 'book')->defaults('type', 'day')->name('accounting.day-book');
            Route::get('cash-book', 'book')->defaults('type', 'cash')->name('accounting.cash-book');
            Route::get('ageing', 'ageing')->name('accounting.ageing');
            Route::get('monthly-ledger/{id}', 'monthly')->name('accounting.monthly-ledger');
        });
        Route::controller(\App\Http\Controllers\Accounting\CollectionController::class)->group(function () {
            Route::get('collections', 'index')->name('accounting.collections');
            Route::post('collections', 'store')->name('accounting.collections.store');
            Route::put('collections/{id}', 'update')->name('accounting.collections.update');
            Route::post('collection-preview', 'preview')->name('accounting.collections.preview');
        });
        Route::get('cash-flow-statement', [\App\Http\Controllers\Accounting\FinancialReportController::class, 'cashFlowStatement'])->name('accounting.cash-flow');
        Route::get('inventory-close', [\App\Http\Controllers\Accounting\PeriodicInventoryCloseController::class, 'index'])->name('accounting.inventory-close');
        Route::post('inventory-close', [\App\Http\Controllers\Accounting\PeriodicInventoryCloseController::class, 'postClose'])->name('accounting.inventory-close.store');
        Route::post('inventory-close/post', [\App\Http\Controllers\Accounting\PeriodicInventoryCloseController::class, 'postClose'])->name('accounting.inventory-close.post');
        Route::get('semantic-account-mappings', [\App\Http\Controllers\Accounting\SemanticMappingController::class, 'index'])->name('accounting.semantic-mappings');
        Route::post('semantic-account-mappings', [\App\Http\Controllers\Accounting\SemanticMappingController::class, 'update'])->name('accounting.semantic-mappings.store');
        Route::post('semantic-account-mappings/update', [\App\Http\Controllers\Accounting\SemanticMappingController::class, 'update'])->name('accounting.semantic-mappings.update');
    });

    // Module: Water Supply & Fleet Logistics
    Route::controller(\App\Http\Controllers\WaterLogisticsController::class)->group(function () {
        Route::get('water-logistics', 'index')->name('water-logistics.index');
        Route::get('water-logistics/fleet/tracking', 'index')->name('fleet.tracking');
        Route::post('water-logistics/trip-sheets', 'storeTripSheet')->name('water-logistics.trip-sheets.store');
        Route::post('water-logistics/trip', 'storeTripSheet')->name('water-logistics.trip.store');
        Route::post('water-logistics/can-deliveries', 'storeCanDelivery')->name('water-logistics.can-deliveries.store');
        Route::post('water-logistics/can', 'storeCanDelivery')->name('water-logistics.can.store');
        Route::get('water-logistics/credit-aging', 'creditAging')->name('water-logistics.credit-aging');
    });

    // Module: Cafe & Bakery Operations
    Route::controller(\App\Http\Controllers\CafeOperationsController::class)->group(function () {
        Route::get('cafe', 'index')->name('cafe.index');
        Route::get('cafe/pos', 'pos')->name('cafe.pos');
        Route::post('cafe/orders', 'storeOrder')->name('cafe.orders.store');
        Route::post('cafe/reconcile-drawer', 'reconcileDrawer')->name('cafe.reconcile-drawer');
        Route::post('cafe/drawer', 'reconcileDrawer')->name('cafe.drawer.store');
        Route::post('cafe/raw-materials', 'storeRawMaterial')->name('cafe.raw-materials.store');
        Route::post('cafe/raw-material', 'storeRawMaterial')->name('cafe.raw-material.store');
    });

    // Module: Dynamic Catalogue QR
    Route::controller(\App\Http\Controllers\CatalogueQrController::class)->group(function () {
        Route::get('qr', 'index')->name('qr.index');
        Route::post('qr', 'store')->name('qr.store');
        Route::get('menu/{slug}', 'showPublicMenu')->name('qr.menu');
    });

    // Module: Bookings & Appointments Calendar
    Route::controller(\App\Http\Controllers\BookingController::class)->group(function () {
        Route::get('bookings/calendar', 'calendar')->name('bookings.calendar');
        Route::post('bookings', 'store')->name('bookings.store');
    });

    // Module: Repair & Service Center
    Route::controller(\App\Http\Controllers\RepairController::class)->group(function () {
        Route::get('repair/dashboard', 'dashboard')->name('repair.dashboard');
        Route::get('repair/services', 'services')->name('repair.services');
        Route::post('repair/services', 'storeService')->name('repair.services.store');
        Route::get('repair/device-types', 'deviceTypes')->name('repair.device-types');
        Route::post('repair/device-types', 'storeDeviceType')->name('repair.device-types.store');
    });

    // Module: Project Management
    Route::controller(\App\Http\Controllers\ProjectManagementController::class)->group(function () {
        Route::get('project-management/projects', 'projects')->name('project-management.projects');
        Route::post('project-management/projects', 'storeProject')->name('project-management.projects.store');
        Route::get('project-management/categories', 'categories')->name('project-management.categories');
        Route::post('project-management/categories', 'storeCategory')->name('project-management.categories.store');
        Route::get('project-management/tasks', 'tasks')->name('project-management.tasks');
        Route::post('project-management/tasks', 'storeTask')->name('project-management.tasks.store');
        Route::post('project-management/tasks/{id}/status', 'updateTaskStatus')->name('project-management.tasks.status');
    });

    Route::prefix('whatsapp')->group(function () {
        Route::get('/settings', [WhatsappController::class, 'settings'])->name('whatsapp.settings');
        Route::post('/settings', [WhatsappController::class, 'updateSettings'])->name('whatsapp.settings.update');

        Route::get('/templates', [WhatsappController::class, 'templates'])->name('whatsapp.templates');
        Route::delete('/template/delete/{name}', [WhatsappController::class, 'deleteTemplate'])->name('whatsapp.template.delete');

        Route::get('/send', [WhatsappController::class, 'sendPage'])->name('whatsapp.send.page');
        Route::post('/send', [WhatsappController::class, 'sendMessage'])->name('whatsapp.send');
    });

    //ticket routes
    if (class_exists(\App\Http\Controllers\landlord\TicketController::class)) {
        Route::controller(\App\Http\Controllers\landlord\TicketController::class)->group(function () {
            Route::get('tickets', 'index')->name('tickets.index');
            Route::get('tickets/create', 'create')->name('tickets.create');
            Route::post('tickets', 'store')->name('tickets.store');
            Route::get('tickets/{id}', 'show')->name('tickets.show');
            Route::post('tickets/{id}/reply', 'reply')->name('tickets.reply');
            Route::delete('tickets/{id}', 'destroy')->name('tickets.destroy');
        });
    }

});

if (app()->environment('testing')) {
    Route::post('/__test/ai/credit-reserve-settle', [\App\Http\Controllers\Api\V1\AiCreditController::class, 'testReserveSettle'])
        ->withoutMiddleware([\App\Http\Middleware\VerifyCsrfToken::class]);
}

require __DIR__ . '/product-imports.php';
