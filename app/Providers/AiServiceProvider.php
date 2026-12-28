<?php

declare(strict_types=1);

namespace App\Providers;

use App\Ai\Billing\Contracts\AiCreditMeterInterface;
use App\Ai\Billing\Services\AiCreditMeter;
use App\Ai\Billing\Services\AiCreditReconciliationService;
use App\Ai\Billing\Services\AiCreditReservationService;
use App\Ai\Billing\Services\AiCreditSettlementService;
use App\Ai\Billing\Services\AiTopupService;
use App\Ai\Billing\Services\CreditAccountResolver;
use App\Ai\Billing\Services\ModelCostCalculator;
use App\Ai\Billing\Services\MonthlyCreditGrantService;
use App\Ai\Contracts\AiPrincipalAuthorizerInterface;
use App\Ai\DTOs\AiToolRegistration;
use App\Ai\Gateway\ApprovedModelGateway;
use App\Ai\Multimodal\Clients\NullMultilingualSpeechProvider;
use App\Ai\Multimodal\Clients\GeminiPerceptionClient;
use App\Ai\Multimodal\Clients\NvidiaOmniPerceptionClient;
use App\Ai\Multimodal\Clients\RoutingPerceptionClient;
use App\Ai\Multimodal\Contracts\AudioTranscoderInterface;
use App\Ai\Multimodal\Contracts\MultilingualSpeechProviderInterface;
use App\Ai\Multimodal\Contracts\PdfRasterizerInterface;
use App\Ai\Multimodal\Contracts\PerceptionClientInterface;
use App\Ai\Multimodal\Drivers\DefaultAudioTranscoder;
use App\Ai\Multimodal\Drivers\DefaultPdfRasterizer;
use App\Ai\Handlers\CompanyKnowledgeHandler;
use App\Ai\Handlers\CopilotHelpHandler;
use App\Ai\Handlers\CustomerInvoicesHandler;
use App\Ai\Handlers\CustomerOutstandingHandler;
use App\Ai\Handlers\DocumentPreviewHandler;
use App\Ai\Handlers\DuplicatePurchaseInvoiceHandler;
use App\Ai\Handlers\FinancialStatementsHandler;
use App\Ai\Handlers\GstSummaryHandler;
use App\Ai\Handlers\InventoryStockSummaryHandler;
use App\Ai\Handlers\InvoiceAllocationsHandler;
use App\Ai\Handlers\JobWorkStatusHandler;
use App\Ai\Handlers\ManufacturingBomsHandler;
use App\Ai\Handlers\OpenOrdersHandler;
use App\Ai\Handlers\OpticalLensCandidatesHandler;
use App\Ai\Handlers\OpticalPowerMatrixHandler;
use App\Ai\Handlers\PayablesSummaryHandler;
use App\Ai\Handlers\SalesSummaryHandler;
use App\Ai\Services\AiAuditRecorder;
use App\Ai\Services\AiFeatureGate;
use App\Ai\Services\AiPrincipalAuthorizer;
use App\Ai\Services\AiPrincipalFactory;
use App\Ai\Services\AiToolManifest;
use App\Ai\Services\ErpToolExecutor;
use App\Models\AiMediaAsset;
use App\Policies\AiMediaAssetPolicy;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AiServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(AiToolManifest::class, function ($app) {
            $manifest = new AiToolManifest();
            $receivables = ['accounting.reports.view', 'customer-report', 'due-report', 'sales-index'];
            $orderPermissions = ['sales-index', 'purchases-index'];
            foreach ([
                new AiToolRegistration($app->make(CustomerOutstandingHandler::class), 'CustomerOutstanding', $receivables, legacyReconciliation: true),
                new AiToolRegistration($app->make(CustomerInvoicesHandler::class), 'CustomerInvoices', $receivables),
                new AiToolRegistration($app->make(InvoiceAllocationsHandler::class), 'InvoiceAllocations', $receivables),
                new AiToolRegistration($app->make(InventoryStockSummaryHandler::class), 'InventoryStockSummary', ['warehouse-stock-report', 'product-report', 'products-index'], legacyReconciliation: true),
                new AiToolRegistration($app->make(SalesSummaryHandler::class), 'sales_summary', ['sales-index', 'sale-report']),
                new AiToolRegistration($app->make(PayablesSummaryHandler::class), 'payables_summary', ['accounting.reports.view', 'supplier-report', 'supplier-due-report', 'purchases-index']),
                new AiToolRegistration($app->make(FinancialStatementsHandler::class), 'accounting_statements', ['accounting.reports.view', 'financial-report', 'profit-loss-report', 'trial-balance-report']),
                new AiToolRegistration($app->make(GstSummaryHandler::class), 'tax_gst_summary', ['accounting.reports.view', 'tax-report', 'gst-report', 'sales-index']),
                new AiToolRegistration($app->make(ManufacturingBomsHandler::class), 'manufacturing_boms', ['manufacturing.read'], operationsCapability: 'manufacturing.bom'),
                new AiToolRegistration($app->make(JobWorkStatusHandler::class), 'jobwork_status', ['job_work.read'], operationsCapability: 'operations.job_work'),
                new AiToolRegistration($app->make(OpenOrdersHandler::class), 'orders_open', $orderPermissions),
                new AiToolRegistration($app->make(DocumentPreviewHandler::class), 'document_preview', $orderPermissions),
                new AiToolRegistration($app->make(DuplicatePurchaseInvoiceHandler::class), 'duplicate_purchase_invoice', ['purchases-index']),
                new AiToolRegistration($app->make(CompanyKnowledgeHandler::class), 'company_knowledge', []),
                new AiToolRegistration($app->make(CopilotHelpHandler::class), 'copilot_help', []),
                new AiToolRegistration($app->make(OpticalLensCandidatesHandler::class), 'optical_lens_candidates', ['products-index', 'warehouse-stock-report', 'product-report']),
                new AiToolRegistration($app->make(OpticalPowerMatrixHandler::class), 'optical_power_matrix', ['products-index', 'warehouse-stock-report', 'product-report']),
            ] as $registration) {
                $manifest->register($registration);
            }

            if (config('ai_documents.enabled') && config('ai_documents.qdrant.enabled')) {
                $manifest->register(new AiToolRegistration(
                    $app->make(\App\Ai\Documents\DocumentKnowledgeHandler::class), 'read_document_knowledge', [],
                ));
            }
            foreach (\App\Ai\Infrastructure\OutboundMcpReadCatalog::registrations() as $registration) {
                $manifest->register($registration);
            }
            return $manifest;
        });

        $this->app->singleton(AiPrincipalAuthorizer::class, function ($app) {
            return new AiPrincipalAuthorizer(
                contextResolver: $app->make(\App\Services\Platform\CompanyContextResolver::class),
                principalFactory: $app->make(AiPrincipalFactory::class)
            );
        });
        $this->app->bind(AiPrincipalAuthorizerInterface::class, AiPrincipalAuthorizer::class);

        $this->app->singleton(AiFeatureGate::class, function () {
            return new AiFeatureGate(
                enabledGlobally: (bool) config('erp_ai.enabled', false)
            );
        });

        $this->app->singleton(\App\Ai\Security\AiDataClassificationPolicy::class);
        $this->app->scoped(\App\Ai\Observability\AiTraceRecorder::class);
        $this->app->singleton(\App\Ai\Observability\AiFeedbackLoopService::class);
        $this->app->singleton(\App\Ai\Observability\AiObservabilityService::class);
        $this->app->singleton(AiAuditRecorder::class);
        $this->app->scoped(ErpToolExecutor::class, fn($app) => new ErpToolExecutor(
            $app->make(AiToolManifest::class),
            $app->make(AiPrincipalAuthorizerInterface::class),
            $app->make(AiAuditRecorder::class),
            $app->make(AiFeatureGate::class),
            max(0, (int) config('erp_ai.max_tools_per_run', 3)),
        ));
        // AI Credit Metering & Billing Engine
        $this->app->singleton(\App\Ai\Billing\Services\SubscriptionEntitlementResolver::class);
        $this->app->bind(\App\Ai\Billing\Contracts\SubscriptionEntitlementResolverInterface::class, \App\Ai\Billing\Services\SubscriptionEntitlementResolver::class);
        $this->app->singleton(CreditAccountResolver::class);
        $this->app->singleton(MonthlyCreditGrantService::class);
        $this->app->singleton(ModelCostCalculator::class);
        $this->app->scoped(AiCreditReservationService::class);
        $this->app->scoped(AiCreditSettlementService::class);
        $this->app->scoped(AiCreditMeter::class);
        $this->app->bind(AiCreditMeterInterface::class, AiCreditMeter::class);
        $this->app->singleton(AiTopupService::class);
        $this->app->singleton(AiCreditReconciliationService::class);

        $this->app->scoped(ApprovedModelGateway::class, fn ($app) => new ApprovedModelGateway(
            $app->make(AiFeatureGate::class),
            $app->make(AiCreditMeter::class)
        ));
        $this->app->singleton(AiPrincipalFactory::class);
        $this->app->singleton(\App\Ai\Registries\ActionCapabilityRegistry::class, function () {
            $registry = new \App\Ai\Registries\ActionCapabilityRegistry();
            $registry->registerSetupCapabilities();
            $registry->registerCommercialCapabilities();
            \App\Ai\Registries\ExtendedActionCatalog::register($registry);
            foreach (\App\Ai\Imports\DocumentActionCatalog::definitions() as $definition) $registry->register($definition);
            return $registry;
        });
        $this->app->singleton(\App\Ai\Registries\SetupCapabilityRegistry::class);
        $this->app->singleton(\App\Ai\Services\ActionApprovalSignature::class);

        // Unified Shared Capability Discovery & Governed Proposal Dispatch
        $this->app->singleton(\App\Ai\Capabilities\CapabilitySchemaCompiler::class);
        $this->app->singleton(\App\Ai\Capabilities\CapabilityIntegrityValidator::class);
        $this->app->singleton(\App\Ai\Capabilities\CapabilityCatalog::class, function ($app) {
            return new \App\Ai\Capabilities\CapabilityCatalog(
                $app->make(AiToolManifest::class),
                $app->make(\App\Ai\Registries\ActionCapabilityRegistry::class),
                $app->make(\App\Ai\Registries\ActionRequirementsRegistry::class),
                $app->make(\App\Ai\Capabilities\CapabilitySchemaCompiler::class),
                $app->make(\App\Ai\Capabilities\CapabilityIntegrityValidator::class),
                $app->make(\App\Ai\Knowledge\BusinessKnowledgeRegistry::class),
            );
        });
        $this->app->scoped(\App\Ai\Capabilities\CapabilityExposurePolicy::class);
        $this->app->scoped(\App\Ai\Capabilities\ProposalStatusReader::class);
        $this->app->scoped(\App\Ai\Capabilities\CapabilityDispatcher::class);
        $this->app->scoped(\App\Ai\Infrastructure\McpPreparationDeduplicator::class);
        $this->app->singleton(\App\Ai\Infrastructure\McpClientBindingService::class);

        // Phase 2.3 Multimodal Perception Bindings
        $this->app->bind(PdfRasterizerInterface::class, DefaultPdfRasterizer::class);
        $this->app->bind(AudioTranscoderInterface::class, DefaultAudioTranscoder::class);
        $this->app->bind(MultilingualSpeechProviderInterface::class, NullMultilingualSpeechProvider::class);
        $this->app->singleton(\App\Ai\Services\PlatformAiSettingsService::class);
        $this->app->scoped(PerceptionClientInterface::class, RoutingPerceptionClient::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(AiMediaAsset::class, AiMediaAssetPolicy::class);

        Event::listen(RequestSending::class, function (RequestSending $event): void {
            if ($event->request->method() === 'POST' && $this->app->resolved(ApprovedModelGateway::class)) {
                $this->app->make(ApprovedModelGateway::class)->admitProviderDispatch($event->request->url());
            }
        });

        Event::listen(\Illuminate\Queue\Events\Looping::class, function (\Illuminate\Queue\Events\Looping $event): void {
            $validator = $this->app->make(\App\Ai\Multimodal\Services\MediaQueueConfigValidator::class);
            $queues = array_map('trim', explode(',', (string) $event->queue));
            if (in_array($validator->resolveQueueName(), $queues, true)) {
                $validator->recordWorkerHeartbeat($event->connectionName, $validator->resolveQueueName());
            }
        });

        Event::listen(\Illuminate\Queue\Events\JobProcessing::class, function (\Illuminate\Queue\Events\JobProcessing $event): void {
            $validator = $this->app->make(\App\Ai\Multimodal\Services\MediaQueueConfigValidator::class);
            if ($event->job->getQueue() === $validator->resolveQueueName()) {
                $validator->recordWorkerHeartbeat($event->connectionName, $validator->resolveQueueName());
            }
        });

        Event::listen(\Illuminate\Queue\Events\JobProcessed::class, function (\Illuminate\Queue\Events\JobProcessed $event): void {
            $validator = $this->app->make(\App\Ai\Multimodal\Services\MediaQueueConfigValidator::class);
            if ($event->job->getQueue() === $validator->resolveQueueName()) {
                $validator->recordWorkerHeartbeat($event->connectionName, $validator->resolveQueueName());
            }
        });
    }
}

