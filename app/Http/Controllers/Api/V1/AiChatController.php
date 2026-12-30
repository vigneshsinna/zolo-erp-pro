<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Ai\Agents\DeepSeekAgent;
use App\Ai\Agents\ErpCopilot;
use App\Ai\DTOs\AiPrincipal;
use App\Ai\Evidence\FinancialResponseVerifier;
use App\Ai\Evidence\ResponseRiskClassifier;
use App\Ai\Evidence\VerifiedFactExtractor;
use App\Ai\Gateway\ApprovedModelGateway;
use App\Ai\Multimodal\Services\NormalizedInputBuilder;
use App\Ai\Orchestration\ChatTurnContext;
use App\Ai\Orchestration\ChatTurnOrchestrator;
use App\Ai\Planning\AiAgentOrchestrator;
use App\Ai\Services\AiFeatureGate;
use App\Ai\Services\AiPrincipalFactory;
use App\Ai\Services\AiTurnReceiptService;
use App\Ai\Services\VerifiedSummaryBuilder;
use App\Ai\Skills\RuntimeSkillSelector;
use App\Http\Controllers\Controller;
use App\Models\AiMediaAsset;
use App\Services\Commercial\CommercialPermission;
use App\Services\Platform\CompanyContext;
use App\Services\Platform\CompanyContextResolver;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Responses\AgentResponse;
use stdClass;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;

class AiChatController extends Controller
{
    public function __construct(
        protected CompanyContextResolver $contextResolver,
        protected AiPrincipalFactory $principalFactory,
        protected AiFeatureGate $featureGate,
        protected ApprovedModelGateway $modelGateway,
    ) {
    }

    public function settings(Request $request): JsonResponse
    {
        $principal = $this->principal($request);
        $multimodalEnabled = $this->featureGate->isMultimodalEnabledForCompany($principal->companyId);

        return response()->json([
            'enabled' => $this->featureGate->isEnabledForCompany($principal->companyId),
            'read_only' => $this->featureGate->isReadOnly($principal->companyId),
            'multimodal_enabled' => $multimodalEnabled,
            'perception_model' => $multimodalEnabled ? $this->modelGateway->resolveApprovedPerceptionModel() : null,
            'allowed_tools' => $principal->permittedToolNames,
            ...$this->modelGateway->resolveApprovedModel(),
            'scope' => $this->scope($principal),
        ]);
    }

    public function monitoring(Request $request): JsonResponse
    {
        $principal = $this->principal($request);
        if (!$this->contextResolver->canManageFinancialYears($principal->actorId, $principal->companyId)) {
            return $this->error('AI_FORBIDDEN', 'Administrator privileges are required to view AI telemetry and monitoring.', 403);
        }

        $quotaDate = now('UTC')->toDateString();
        $model = $this->modelGateway->resolveApprovedModel();
        $rpmUsage = $this->modelGateway->getProviderRpmUsage($model['provider']);

        // Today's aggregated usage for active company
        $counters = DB::table('ai_usage_counters')
            ->where('company_id', $principal->companyId)
            ->where('date', $quotaDate)
            ->selectRaw('SUM(request_count) as user_requests, SUM(input_tokens) as input_tokens, SUM(output_tokens) as output_tokens, SUM(reserved_tokens) as reserved_tokens')
            ->first();

        $todayModelCalls = DB::table('ai_model_invocations')
            ->where('company_id', $principal->companyId)
            ->whereDate('created_at', $quotaDate)
            ->count();
        $todayHttpAttempts = (int) DB::table('ai_model_invocations')
            ->where('company_id', $principal->companyId)->whereDate('created_at', $quotaDate)->sum('http_attempts');
        $todayRetries = (int) DB::table('ai_model_invocations')
            ->where('company_id', $principal->companyId)->whereDate('created_at', $quotaDate)
            ->sum(DB::raw('GREATEST(COALESCE(http_attempts, 0) - 1, 0)'));

        $todayToolCalls = DB::table('ai_tool_invocations')
            ->join('ai_runs', 'ai_runs.id', '=', 'ai_tool_invocations.run_id')
            ->where('ai_runs.company_id', $principal->companyId)
            ->whereDate('ai_tool_invocations.created_at', $quotaDate)
            ->count();

        $companySetting = DB::table('ai_feature_settings')
            ->where('company_id', $principal->companyId)
            ->first();

        $inputTokens = (int) ($counters->input_tokens ?? 0);
        $outputTokens = (int) ($counters->output_tokens ?? 0);
        $totalTokens = $inputTokens + $outputTokens;
        $dailyTokenLimit = (int) ($companySetting->daily_token_limit ?? config('erp_ai.daily_company_tokens', 100000));

        // Latest runs with step and tool counts
        $recentRuns = DB::table('ai_runs')
            ->where('company_id', $principal->companyId)
            ->latest('started_at')
            ->limit(10)
            ->get(['id as run_id', 'model_provider', 'model_key', 'status', 'input_tokens', 'output_tokens', 'started_at', 'completed_at'])
            ->map(function (stdClass $run): array {
                $modelCalls = DB::table('ai_model_invocations')->where('run_id', $run->run_id)->count();
                $toolCalls = DB::table('ai_tool_invocations')->where('run_id', $run->run_id)->count();

                return [
                    'run_id' => $run->run_id,
                    'provider' => $run->model_provider,
                    'model' => $run->model_key,
                    'status' => $run->status,
                    'input_tokens' => (int) $run->input_tokens,
                    'output_tokens' => (int) $run->output_tokens,
                    'total_tokens' => (int) ($run->input_tokens + $run->output_tokens),
                    'model_calls' => $modelCalls,
                    'erp_tool_calls' => $toolCalls,
                    'started_at' => $run->started_at,
                    'completed_at' => $run->completed_at,
                ];
            });

        return response()->json([
            'status' => 'ok',
            'provider' => $model['provider'],
            'model' => $model['model'],
            'rpm' => $rpmUsage,
            'today' => [
                'date' => $quotaDate,
                'user_requests' => (int) ($counters->user_requests ?? 0),
                'model_invocations' => $todayModelCalls,
                'perception_invocations' => (int) DB::table('ai_model_invocations')
                    ->where('company_id', $principal->companyId)
                    ->whereDate('created_at', $quotaDate)
                    ->whereNotNull('model_purpose')
                    ->where('model_purpose', '!=', 'reasoning')
                    ->count(),
                'media_uploads' => (int) DB::table('ai_media_assets')
                    ->where('company_id', $principal->companyId)
                    ->whereDate('created_at', $quotaDate)
                    ->count(),
                'provider_http_attempts' => $todayHttpAttempts,
                'provider_retries' => $todayRetries,
                'erp_tool_calls' => $todayToolCalls,
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'total_tokens' => $totalTokens,
                'daily_token_limit' => $dailyTokenLimit,
                'tokens_remaining' => max(0, $dailyTokenLimit - $totalTokens),
            ],
            'recent_runs' => $recentRuns,
            'scope' => $this->scope($principal),
        ]);
    }

    public function threads(Request $request): JsonResponse
    {
        $principal = $this->principal($request);
        if ($denial = $this->accessDenial($principal)) {
            return $denial;
        }

        return response()->json([
            'threads' => $this->ownedThreads($principal)->latest('updated_at')->limit(50)
                ->get(['id', 'title', 'created_at', 'updated_at']),
            'scope' => $this->scope($principal),
        ]);
    }

    public function proposals(Request $request): JsonResponse
    {
        $principal = $this->principal($request);
        if ($denial = $this->accessDenial($principal)) {
            return $denial;
        }

        if (!config('ai_actions.foundation_enabled', false)) {
            return $this->error('AI_ACTIONS_DISABLED', 'Copilot action proposals are unavailable.', 403);
        }

        $query = DB::table('ai_action_proposals')
            ->where('company_id', $principal->companyId)
            ->where('branch_id', $principal->branchId)
            ->where('financial_year_id', $principal->financialYearId);

        // Strict actor filtering: ordinary users only see their own proposals.
        // Reviewers with ai.action.approve can inspect company-wide proposals only when requesting all=1.
        $canReviewAll = app(\App\Services\Commercial\CommercialPermission::class)->allows(
            'ai.action.approve',
            new \App\Services\Platform\CompanyContext($principal->companyId, $principal->branchId, $principal->financialYearId),
            $principal->actorId
        );

        if ($request->boolean('all', false)) {
            if (!$canReviewAll) {
                return response()->json(['error_code' => 'UNAUTHORIZED', 'error_message' => 'Unauthorized to view all proposals.'], 403);
            }
        } else {
            $query->where('actor_id', $principal->actorId);
        }

        $rows = $query->orderByDesc('created_at')
            ->limit(50)
            ->get();

        return response()->json([
            'proposals' => $rows->map(function ($row) {
                return [
                    'id' => $row->id,
                    'action_key' => $row->action_key,
                    'action_title' => $row->action_title,
                    'risk_tier' => $row->risk_tier,
                    'version' => (int) $row->version,
                    'status' => $row->status,
                    'payload_hash' => $row->payload_hash,
                    'source_state_hash' => $row->source_state_hash,
                    'preview' => json_decode((string) $row->preview_json, true) ?? [],
                    'expires_at' => $row->expires_at,
                    'created_at' => $row->created_at,
                ];
            }),
        ]);
    }

    public function propose(Request $request): JsonResponse
    {
        $principal = $this->principal($request);
        if ($denial = $this->accessDenial($principal)) {
            return $denial;
        }

        if (!config('ai_actions.foundation_enabled', false)) {
            return $this->error('AI_ACTIONS_DISABLED', 'Copilot action proposals are unavailable.', 403);
        }

        $actionKey = (string) $request->input('action_key');
        $slots = (array) $request->input('slots', []);
        $threadId = $request->input('thread_id') ? (string) $request->input('thread_id') : null;

        $proposal = DB::transaction(function () use ($principal, $actionKey, $slots, $threadId): array {
            $supplierInChat = $actionKey === 'setup.supplier.create.v1' && $threadId !== null;
            if ($supplierInChat && !$this->ownedThreads($principal)->where('id', $threadId)->lockForUpdate()->first()) {
                abort(404, 'Conversation is unavailable.');
            }
            $proposal = app(\App\Ai\Services\ActionProposalService::class)->create($principal, $actionKey, $slots, $threadId);
            if ($supplierInChat) {
                $preview = json_decode($proposal['preview_json'], true, flags: JSON_THROW_ON_ERROR);
                if ($preview['is_existing'] ?? false) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['name' => 'A matching supplier already exists. Use the existing supplier.']);
                }
                $answer = 'Review the supplier proposal before approving it.';
                $facts = [
                    [
                        'tool' => $actionKey,
                        'data' => $preview + [
                            'proposal_id' => $proposal['id'],
                            'version' => (int) $proposal['version'],
                            'action_key' => $actionKey,
                        ]
                    ]
                ];
                $response = new AgentResponse(
                    $principal->requestId,
                    $answer,
                    new \Laravel\Ai\Responses\Data\TextUsage,
                    new \Laravel\Ai\Responses\Data\Meta
                );
                $this->storeTurn($principal, $threadId, 'Preview supplier proposal', $answer, $response, ['facts' => $facts]);
                $this->ownedThreads($principal)->where('id', $threadId)->update(['updated_at' => now()]);
            }
            return $proposal;
        });

        return response()->json([
            'status' => 'pending',
            'proposal' => [
                'id' => $proposal['id'],
                'action_key' => $proposal['action_key'],
                'version' => (int) $proposal['version'],
                'status' => $proposal['status'] ?? 'pending',
                'payload_hash' => $proposal['payload_hash'],
                'source_state_hash' => $proposal['source_state_hash'],
                'preview' => json_decode((string) $proposal['preview_json'], true) ?? [],
                'expires_at' => $proposal['expires_at'],
            ],
        ], 201);
    }

    public function changeRequest(Request $request, string $id): JsonResponse
    {
        $principal = $this->principal($request);
        if ($denial = $this->accessDenial($principal)) {
            return $denial;
        }

        if (!config('ai_actions.foundation_enabled', false)) {
            return $this->error('AI_ACTIONS_DISABLED', 'Copilot action proposals are unavailable.', 403);
        }

        $changes = (array) $request->input('changes', []);
        $expectedVersion = (int) $request->input('expected_version', 1);

        $proposal = app(\App\Ai\Services\ActionProposalService::class)->applyChangeRequest(
            $principal,
            $id,
            $changes,
            $expectedVersion
        );

        return response()->json([
            'status' => 'pending',
            'proposal' => [
                'id' => $proposal['id'],
                'version' => (int) $proposal['version'],
                'status' => $proposal['status'] ?? 'pending',
                'payload_hash' => $proposal['payload_hash'],
                'source_state_hash' => $proposal['source_state_hash'],
                'preview' => json_decode((string) $proposal['preview_json'], true) ?? [],
                'expires_at' => $proposal['expires_at'],
            ],
        ]);
    }

    public function approveProposal(Request $request, string $id): JsonResponse
    {
        $principal = $this->principal($request);
        if ($denial = $this->accessDenial($principal)) {
            return $denial;
        }

        if (!config('ai_actions.foundation_enabled', false)) {
            return $this->error('AI_ACTIONS_DISABLED', 'Copilot action proposals are unavailable.', 403);
        }

        $expectedVersion = (int) $request->input('expected_version', 1);

        if (config('ai_actions.execution_enabled', false)) {
            $existingExecution = DB::table('ai_action_executions')
                ->where('company_id', $principal->companyId)
                ->where('proposal_id', $id)
                ->where('version', $expectedVersion)
                ->first();

            if ($existingExecution && $existingExecution->status === 'completed') {
                $execution = app(\App\Ai\Services\ApprovedActionExecutor::class)->execute($principal, $id, $expectedVersion);
                return response()->json([
                    'status' => 'completed',
                    'proposal_id' => $id,
                    'version' => $expectedVersion,
                    'execution' => $execution,
                ]);
            }
        }

        $approval = app(\App\Ai\Services\ActionApprovalService::class)->approve($principal, $id, $expectedVersion);

        if (config('ai_actions.execution_enabled', false)) {
            if (config('ai_infrastructure.async_execution_enabled', false)) {
                return response()->json(app(\App\Ai\Infrastructure\AsyncActionDispatch::class)->dispatch($principal, $id, $expectedVersion), 202);
            }
            $execution = app(\App\Ai\Services\ApprovedActionExecutor::class)->execute($principal, $id, $expectedVersion);
            return response()->json([
                'status' => 'completed',
                'proposal_id' => $id,
                'version' => $expectedVersion,
                'execution' => $execution,
            ]);
        }

        return response()->json([
            'status' => 'approved',
            'proposal_id' => $id,
            'version' => $expectedVersion,
            'approval' => $approval,
        ]);
    }

    public function rejectProposal(Request $request, string $id): JsonResponse
    {
        $principal = $this->principal($request);
        if ($denial = $this->accessDenial($principal)) {
            return $denial;
        }

        if (!config('ai_actions.foundation_enabled', false)) {
            return $this->error('AI_ACTIONS_DISABLED', 'Copilot action proposals are unavailable.', 403);
        }

        $expectedVersion = (int) $request->input('expected_version', 1);

        app(\App\Ai\Services\ActionProposalService::class)->reject($principal, $id, $expectedVersion);

        return response()->json([
            'status' => 'cancelled',
            'proposal_id' => $id,
        ]);
    }

    public function downloadDocumentPdf(Request $request, string $type, int|string $id): \Illuminate\Http\Response|JsonResponse
    {
        $principal = $this->principal($request);
        if ($denial = $this->accessDenial($principal)) {
            return $denial;
        }

        $context = new CompanyContext(
            companyId: $principal->companyId,
            branchId: $principal->branchId,
            financialYearId: $principal->financialYearId
        );

        $normalizedType = str_replace('-', '_', strtolower($type));

        $isPurchase = in_array($normalizedType, ['purchase', 'purchase_order', 'purchases', 'purchase_bill', 'purchase_bills', 'po'], true);
        $isSale = in_array($normalizedType, ['sale', 'sales_order', 'sales', 'invoice', 'sales_invoice', 'so'], true);
        $isQuotation = in_array($normalizedType, ['quotation', 'quotations', 'quote'], true);

        if (!$isPurchase && !$isSale && !$isQuotation) {
            return $this->error('AI_INVALID_DOCUMENT_TYPE', "Unsupported document type [{$type}].", 422);
        }

        $permission = $isPurchase ? 'purchases-index' : ($isQuotation ? 'quotes-index' : 'sales-index');
        if (!app(CommercialPermission::class)->allows($permission, $context, $principal->actorId)) {
            return $this->error('AI_TOOL_FORBIDDEN', 'Access denied to document.', 403);
        }

        $docContext = $context;
        $documentId = null;

        if ($isPurchase) {
            $purchase = is_numeric($id)
                ? \App\Models\Purchase::where('company_id', $principal->companyId)->find((int) $id)
                : null;
            if (!$purchase) {
                $purchase = \App\Models\Purchase::where('company_id', $principal->companyId)
                    ->where('reference_no', (string) $id)
                    ->first();
            }
            if ($purchase) {
                $documentId = (int) $purchase->id;
                $docContext = new CompanyContext(
                    companyId: $principal->companyId,
                    branchId: (int) $purchase->branch_id,
                    financialYearId: $principal->financialYearId
                );
            }
        } elseif ($isQuotation) {
            $quote = is_numeric($id)
                ? \App\Models\Quotation::where('company_id', $principal->companyId)->find((int) $id)
                : null;
            if (!$quote) {
                $quote = \App\Models\Quotation::where('company_id', $principal->companyId)
                    ->where('reference_no', (string) $id)
                    ->first();
            }
            if ($quote) {
                $documentId = (int) $quote->id;
                $docContext = new CompanyContext(
                    companyId: $principal->companyId,
                    branchId: (int) $quote->branch_id,
                    financialYearId: $principal->financialYearId
                );
            }
        } else {
            $sale = is_numeric($id)
                ? \App\Models\Sale::where('company_id', $principal->companyId)->find((int) $id)
                : null;
            if (!$sale) {
                $sale = \App\Models\Sale::where('company_id', $principal->companyId)
                    ->where('reference_no', (string) $id)
                    ->first();
            }
            if ($sale) {
                $documentId = (int) $sale->id;
                $docContext = new CompanyContext(
                    companyId: $principal->companyId,
                    branchId: (int) $sale->branch_id,
                    financialYearId: $principal->financialYearId
                );
            }
        }

        if (!$documentId) {
            return $this->error('AI_DOCUMENT_NOT_FOUND', 'Document not found.', 404);
        }

        try {
            $renderer = app(\App\Services\Documents\DocumentRenderingService::class);

            if ($isQuotation) {
                $quote = \App\Models\Quotation::where('company_id', $principal->companyId)->findOrFail($documentId);
                $customer = $quote->customer;
                $company = \App\Models\Company::findOrFail($docContext->companyId);
                $print = $renderer->printSettings($docContext);

                $lines = [];
                foreach ($quote->productQuotations as $pq) {
                    $lines[] = [
                        'name' => $pq->product->name ?? 'Product',
                        'code' => $pq->product->code ?? '',
                        'unit' => $pq->unit->unit_code ?? 'units',
                        'discount' => (float) ($pq->discount ?? 0),
                        'qty' => (float) ($pq->qty ?? 1),
                        'price' => (float) ($pq->net_unit_price ?? 0),
                        'taxable_value' => (float) ($pq->total ?? 0) - (float) ($pq->tax ?? 0),
                        'tax_rate' => (float) ($pq->tax_rate ?? 0),
                        'cess_rate' => 0,
                        'tax' => (float) ($pq->tax ?? 0),
                        'total' => (float) ($pq->total ?? 0),
                        'hsn_sac' => $pq->product->hsn_code ?? '',
                        'cgst' => 0,
                        'sgst' => 0,
                        'igst' => 0,
                        'cess' => 0,
                    ];
                }

                $docDto = [
                    'kind' => 'quotation',
                    'order' => true,
                    'title' => 'Customer Quotation',
                    'number' => (string) $quote->reference_no,
                    'date' => substr((string) $quote->created_at, 0, 10),
                    'company_name' => $company->legal_name ?? $company->name,
                    'company_trade_name' => $company->trade_name,
                    'company_address' => app(\App\Services\Platform\CompanyProfileService::class)->fullAddress($company),
                    'company_gstin' => $company->vat_number ?? '',
                    'company_state' => $company->state_code ?? '',
                    'party_name' => $customer->name ?? 'Customer',
                    'party_address' => $customer->address ?? '',
                    'party_gstin' => $customer->tax_no ?? '',
                    'party_state' => '',
                    'party_contact' => ['phone' => $customer->phone_number ?? null, 'email' => $customer->email ?? null],
                    'currency' => 'INR',
                    'lines' => $lines,
                    'total_tax' => (float) ($quote->total_tax ?? 0),
                    'discount' => (float) ($quote->order_discount ?? 0),
                    'shipping' => (float) ($quote->shipping_cost ?? 0),
                    'grand_total' => (float) ($quote->grand_total ?? 0),
                    'round_off' => 0,
                    'print' => $print,
                    'note' => $quote->note,
                    'reversed_at' => null,
                    'transport' => [],
                    'material_documents' => [],
                    'references' => [],
                    'ship_to' => null,
                    'source_number' => null,
                ];

                $profile = $renderer->profile('sale', $docContext, null, 'a4');
                $html = $renderer->html($docDto, $profile);
                $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadHTML($html)->setPaper('a4', 'portrait');
                $filename = 'Quotation_' . str_replace(['/', '\\'], '_', (string) $quote->reference_no) . '.pdf';
                $disposition = ($request->has('download') || $request->boolean('download')) ? 'attachment' : 'inline';

                return response($pdf->output(), 200, [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => $disposition . '; filename="' . $filename . '"',
                ]);
            }

            $docKind = $isPurchase ? 'purchase' : ($normalizedType === 'sales_order' ? 'sales_order' : 'sale');
            $dto = $renderer->dto($docKind, $documentId, $docContext);
            $profile = $renderer->profile($docKind, $docContext, null, 'a4');
            $html = $renderer->html($dto, $profile);

            $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadHTML($html)->setPaper('a4', 'portrait');
            $filename = str_replace(' ', '_', ($dto['title'] ?? 'Document') . '_' . ($dto['number'] ?? $documentId)) . '.pdf';
            $disposition = ($request->has('download') || $request->boolean('download')) ? 'attachment' : 'inline';

            return response($pdf->output(), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => $disposition . '; filename="' . $filename . '"',
            ]);
        } catch (\Throwable $e) {
            return $this->error('AI_PDF_GENERATION_FAILED', 'Could not generate PDF: ' . $e->getMessage(), 500);
        }
    }

    public function downloadProposalPdf(Request $request, string $id): \Illuminate\Http\Response|JsonResponse
    {
        $principal = $this->principal($request);
        if ($denial = $this->accessDenial($principal)) {
            return $denial;
        }

        $proposal = DB::table('ai_action_proposals')
            ->where('id', $id)
            ->where('company_id', $principal->companyId)
            ->first();

        if (!$proposal) {
            return $this->error('AI_PROPOSAL_NOT_FOUND', 'Proposal not found.', 404);
        }

        // If proposal was already approved and executed, serve the authoritative document PDF directly!
        $execution = DB::table('ai_action_executions')
            ->where('proposal_id', $id)
            ->where('company_id', $principal->companyId)
            ->where('status', 'completed')
            ->first();

        if ($execution) {
            $result = json_decode((string) $execution->result_json, true) ?? [];
            $resourceId = (int) ($result['resource_id'] ?? $result['details']['purchase_id'] ?? $result['details']['sale_id'] ?? 0);
            if ($resourceId > 0) {
                $type = str_contains($proposal->action_key, 'purchase') ? 'purchase'
                    : (str_contains($proposal->action_key, 'quotation') ? 'quotation' : 'sale');
                return $this->downloadDocumentPdf($request, $type, $resourceId);
            }
        }

        $context = new CompanyContext(
            companyId: $principal->companyId,
            branchId: (int) $proposal->branch_id,
            financialYearId: (int) $proposal->financial_year_id
        );

        try {
            $preview = json_decode((string) $proposal->preview_json, true) ?? [];
            $company = \App\Models\Company::findOrFail($context->companyId);
            $renderer = app(\App\Services\Documents\DocumentRenderingService::class);
            $print = $renderer->printSettings($context);

            $lines = [];
            foreach ($preview['items'] ?? [] as $item) {
                $taxBreakdown = $item['tax_breakdown'] ?? [];
                $lines[] = [
                    'name' => $item['product_name'] ?? 'Product',
                    'code' => $item['product_code'] ?? '',
                    'unit' => $item['unit'] ?? 'units',
                    'discount' => (float) ($item['discount'] ?? 0),
                    'qty' => (float) ($item['qty'] ?? 1),
                    'price' => (float) ($item['net_unit_cost'] ?? $item['net_unit_price'] ?? $item['cost'] ?? 0),
                    'taxable_value' => (float) ($item['line_total'] ?? 0) - (float) ($item['tax_amount'] ?? 0),
                    'tax_rate' => (float) ($item['tax_rate'] ?? 5),
                    'cess_rate' => 0,
                    'tax' => (float) ($item['tax_amount'] ?? 0),
                    'total' => (float) ($item['line_total'] ?? 0),
                    'hsn_sac' => $item['hsn_code'] ?? '5208',
                    'cgst' => (float) ($taxBreakdown['cgst'] ?? 0),
                    'sgst' => (float) ($taxBreakdown['sgst'] ?? 0),
                    'igst' => (float) ($taxBreakdown['igst'] ?? 0),
                    'cess' => 0,
                ];
            }

            $party = $preview['supplier'] ?? $preview['customer'] ?? [];
            $isPurchase = str_contains($proposal->action_key, 'purchase');
            $totals = $preview['totals'] ?? $preview['summary'] ?? [];

            $docDto = [
                'kind' => $isPurchase ? 'purchase' : 'sale',
                'order' => true,
                'title' => ($preview['document_type'] ?? 'ERP Action') . ' (Draft Proposal)',
                'number' => 'DRAFT-' . substr($proposal->id, 0, 8),
                'date' => $preview['date'] ?? $preview['order_date'] ?? now()->toDateString(),
                'company_name' => $company->legal_name ?? $company->name,
                'company_trade_name' => $company->trade_name,
                'company_address' => app(\App\Services\Platform\CompanyProfileService::class)->fullAddress($company),
                'company_gstin' => $company->vat_number ?? '',
                'company_state' => $company->state_code ?? '',
                'party_name' => $party['name'] ?? 'Party',
                'party_address' => $party['address'] ?? '',
                'party_gstin' => $party['gst_number'] ?? $party['tax_no'] ?? '',
                'party_state' => '',
                'party_contact' => ['phone' => $party['phone'] ?? null, 'email' => $party['email'] ?? null],
                'currency' => $preview['currency'] ?? 'INR',
                'lines' => $lines,
                'total_tax' => (float) ($totals['tax_total'] ?? $totals['total_tax'] ?? 0),
                'discount' => (float) ($totals['discount_total'] ?? $totals['order_discount'] ?? 0),
                'shipping' => (float) ($totals['shipping_cost'] ?? 0),
                'grand_total' => (float) ($totals['grand_total'] ?? 0),
                'round_off' => (float) ($totals['round_off'] ?? 0),
                'print' => $print,
                'note' => 'DRAFT PROPOSAL — Requires human approval before booking into the ERP register.',
                'reversed_at' => null,
                'transport' => [],
                'material_documents' => [],
                'references' => [],
                'ship_to' => null,
                'source_number' => null,
            ];

            $profile = ['format' => 'a4', 'width' => 210, 'lines' => 68, 'columns' => 80, 'copies' => ['Draft Copy']];
            $html = view('backend.compliance.tax-invoice', ['document' => $docDto, 'profile' => $profile])->render();
            $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadHTML($html)->setPaper('a4', 'portrait');
            $disposition = ($request->has('download') || $request->boolean('download')) ? 'attachment' : 'inline';

            return response($pdf->output(), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => $disposition . '; filename="Proposal_' . substr($proposal->id, 0, 8) . '.pdf"',
            ]);
        } catch (\Throwable $e) {
            return $this->error('AI_PDF_GENERATION_FAILED', 'Could not generate proposal PDF: ' . $e->getMessage(), 500);
        }
    }

    public function createThread(Request $request): JsonResponse
    {
        $principal = $this->principal($request);
        if ($denial = $this->accessDenial($principal)) {
            return $denial;
        }

        $validated = $request->validate(['title' => 'nullable|string|max:100']);
        $id = (string) Str::uuid();
        $title = $validated['title'] ?? 'New AI Session';
        $this->insertThread($principal, $id, $title);

        return response()->json(['id' => $id, 'title' => $title, 'created_at' => now()->toIso8601String()], 201);
    }

    public function showThread(string $id, Request $request): JsonResponse
    {
        $principal = $this->principal($request);
        if ($denial = $this->accessDenial($principal)) {
            return $denial;
        }

        $thread = $this->ownedThreads($principal)->where('id', $id)->first();
        if (!$thread) {
            return $this->threadNotFound();
        }

        $messages = $this->messages($thread->id)
            ->get(['id', 'role', 'content', 'created_at', 'meta'])
            ->map(function (stdClass $message) use ($principal): array {
                $metadata = json_decode($message->meta, true) ?? [];
                unset($message->meta);

                if (!$this->canReplay($principal, $metadata)) {
                    $message->content = 'This result is unavailable with your current ERP access.';
                    $metadata = [];
                }

                $facts = $metadata['facts'] ?? [];
                $uniqueFacts = array_values(array_unique($facts, SORT_REGULAR));
                if (count($uniqueFacts) !== count($facts)) {
                    $summary = app(VerifiedSummaryBuilder::class);
                    $warnings = $metadata['warnings'] ?? [];
                    if ($message->content === $summary->build($facts, $warnings)) {
                        $message->content = $summary->build($uniqueFacts, $warnings);
                    }
                }
                foreach ($uniqueFacts as &$fact) {
                    if (($fact['tool'] ?? null) === 'setup.supplier.create.v1' && isset($fact['data']['proposal_id'])) {
                        try {
                            $proposal = app(\App\Ai\Services\ActionProposalService::class)->getOwned($principal, $fact['data']['proposal_id']);
                        } catch (\Illuminate\Auth\Access\AuthorizationException) {
                            $fact['data'] = ['proposal_id' => $fact['data']['proposal_id'], 'proposal_status' => 'unavailable'];
                            continue;
                        }
                        $fact['data']['proposal_status'] = match (true) {
                            (int) $proposal['version'] !== ($fact['data']['version'] ?? null) => 'superseded',
                            $proposal['status'] === 'pending' && $proposal['expires_at'] <= now('UTC')->toDateTimeString() => 'expired',
                            default => $proposal['status'],
                        };
                    }
                }
                unset($fact);

                $runId = $message->role === 'assistant' ? ($metadata['turn_metrics']['run_id'] ?? null) : null;

                return [
                    ...(array) $message,
                    'run_id' => $runId,
                    'trace_id' => $runId,
                    'facts' => $uniqueFacts,
                    'sources' => $metadata['sources'] ?? [],
                    'warnings' => $metadata['warnings'] ?? [],
                ];
            });

        $runIds = $messages->pluck('run_id')->filter(static fn ($v): bool => is_string($v) && $v !== '')->values()->all();
        if ($runIds !== [] && \Illuminate\Support\Facades\Schema::hasTable('ai_response_feedback')) {
            $feedbackByRun = DB::table('ai_response_feedback')
                ->where('company_id', $principal->companyId)
                ->where('actor_id', $principal->actorId)
                ->whereIn('run_id', $runIds)
                ->get(['run_id', 'rating', 'category'])
                ->keyBy('run_id');
            $messages = $messages->map(static function (array $msg) use ($feedbackByRun): array {
                $fb = $msg['run_id'] !== null ? $feedbackByRun->get($msg['run_id']) : null;
                $msg['feedback'] = $fb ? ['rating' => $fb->rating, 'category' => $fb->category] : null;
                return $msg;
            });
        }

        return response()->json(['thread' => $thread, 'messages' => $messages]);
    }

    public function chat(Request $request): JsonResponse
    {
        return $this->runChat($request);
    }

    public function stream(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $request->validate([
            'message' => 'required|string|max:' . (int) config('erp_ai.max_input_chars', 4000),
            'thread_id' => 'nullable|uuid',
            'image' => 'nullable|string',
            'media_ids' => 'nullable|array|max:3',
            'media_ids.*' => 'uuid',
        ]);
        // Capture server-resolved principal before returning StreamedResponse so
        // ResolveCompanyContext's finally cleanup cannot drop multi-branch context.
        $capturedPrincipal = $this->principal($request);
        if ($denial = $this->accessDenial($capturedPrincipal)) {
            return $denial;
        }
        return response()->stream(function () use ($request, $capturedPrincipal): void {
            $emit = static function (string $event, array $data): void {
                echo 'event: ' . $event . "\n" . 'data: ' . json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n\n";
                if (!app()->runningUnitTests()) {
                    if (ob_get_level() > 0)
                        @ob_flush();
                    flush();
                }
            };
            $emit('start', ['status' => 'running']);
            try {
                $result = $this->runChat($request, static fn(string $delta) => $emit('delta', ['text' => $delta]), $capturedPrincipal);
                if ($result->isSuccessful() && isset($result->getData(true)['workflow'])) {
                    $emit('workflow_state', $result->getData(true)['workflow']);
                }
                $emit($result->isSuccessful() ? 'complete' : 'error', $result->getData(true) + ['http_status' => $result->getStatusCode()]);
            } catch (\Throwable $error) {
                // Do not expose provider exception messages or invoice data to the client.
                $incidentId = (string) Str::uuid();
                [$code, $message, $httpStatus] = match (true) {
                    $error instanceof \Illuminate\Validation\ValidationException => [
                        'AI_TURN_VALIDATION_FAILED',
                        'The conversation needs updated workflow details. Reload it before continuing.',
                        422,
                    ],
                    $error instanceof \Symfony\Component\HttpKernel\Exception\ConflictHttpException => [
                        'AI_TASK_REVISION_CONFLICT',
                        'The workflow changed. Reload the latest details before continuing.',
                        409,
                    ],
                    $error instanceof \Illuminate\Auth\Access\AuthorizationException => [
                        'AI_FORBIDDEN',
                        'You are not authorized to continue this AI workflow.',
                        403,
                    ],
                    $error instanceof TooManyRequestsHttpException => [
                        'AI_QUOTA_EXCEEDED',
                        'AI request limits have been reached. Please try again later.',
                        429,
                    ],
                    $error instanceof ServiceUnavailableHttpException => [
                        'AI_DISABLED',
                        'AI is unavailable for the current company.',
                        503,
                    ],
                    default => [
                        'AI_STREAM_FAILED',
                        'The AI request could not finish. Check the incident reference with your administrator.',
                        500,
                    ],
                };
                Log::warning('AI chat stream terminated unexpectedly.', [
                    'incident_id' => $incidentId,
                    'exception_type' => $error::class,
                    'exception_location' => $error->getFile() . ':' . $error->getLine(),
                    'error_code' => $code,
                    'http_status' => $httpStatus,
                ]);
                $emit('error', [
                    'error_code' => $code,
                    'error_message' => $message,
                    'http_status' => $httpStatus,
                    'incident_id' => $incidentId,
                ]);
            }
        }, 200, ['Content-Type' => 'text/event-stream', 'Cache-Control' => 'no-cache, no-store, no-transform', 'X-Accel-Buffering' => 'no']);
    }

    private function runChat(Request $request, ?Closure $onDelta = null, ?AiPrincipal $preResolvedPrincipal = null): JsonResponse
    {
        $request->attributes->set('ai_turn_start', hrtime(true));
        $request->attributes->set('ai_turn_channel', $onDelta === null ? 'rest' : 'sse');
        $validated = $request->validate([
            'message' => 'required|string|max:' . (int) config('erp_ai.max_input_chars', 4000),
            'thread_id' => 'nullable|uuid',
            'image' => 'nullable|string',
            'media_ids' => 'nullable|array|max:3',
            'media_ids.*' => 'uuid',
            'active_task_id' => 'nullable|uuid',
            'expected_task_revision' => 'nullable|integer|min:1',
            'client_turn_id' => 'nullable|uuid',
            'choice_set_id' => 'nullable|uuid',
            'choice_id' => 'nullable|uuid',
            'voice_extraction_revision' => 'nullable|integer|min:1',
            'supplier_photo_revision' => 'nullable|integer|min:1',
        ]);
        $principal = $preResolvedPrincipal ?? $this->principal($request);
        if ($denial = $this->accessDenial($principal)) {
            return $denial;
        }

        $receiptId = null;
        $claimedThreadId = null;
        $receiptService = null;
        if ((config('erp_ai.atomic_turn_receipts_enabled', false) || \App\Ai\Planning\BatchIntake::enabled($principal->companyId))
            && !empty($validated['client_turn_id'])) {
            $receiptService = app(AiTurnReceiptService::class);
            $existingId = $validated['thread_id'] ?? null;
            $proposedId = $existingId ?: (string) Str::uuid();
            $claim = $receiptService->claim(
                $principal,
                $existingId,
                (string) $validated['client_turn_id'],
                $receiptService->canonicalHash($validated),
                $proposedId,
            );
            if ($claim['outcome'] === 'payload_mismatch') {
                return $this->error('AI_TURN_PAYLOAD_CONFLICT', 'This turn ID was already used with different request input.', 409);
            }
            if ($claim['outcome'] === 'reconciliation_required') {
                return $this->error('AI_TURN_RECONCILIATION_REQUIRED', 'This turn started but its final result is unavailable. Check the conversation before submitting another request.', 409);
            }
            if ($claim['outcome'] === 'in_progress') {
                return $this->error('AI_TURN_IN_PROGRESS', 'This turn is already being processed.', 409);
            }
            if ($claim['outcome'] === 'replay') {
                $replayed = $claim['response'] ?? [];
                if (!$this->ownedThreads($principal)->where('id', $claim['thread_id'])->exists()) {
                    return $this->threadNotFound();
                }
                if (!$this->canReplay($principal, $replayed)) {
                    return $this->error('AI_REPLAY_DENIED', 'Access to this response has changed.', 403);
                }
                if ($onDelta !== null && !empty($replayed['message']) && is_string($replayed['message'])) {
                    foreach (mb_str_split($replayed['message'], 256) as $chunk) {
                        $onDelta($chunk);
                    }
                }
                return response()->json($replayed, (int) ($claim['http_status'] ?? 200));
            }
            $receiptId = (string) $claim['receipt_id'];
            $claimedThreadId = (string) $claim['thread_id'];
        }

        try {
            $response = $this->executeChatTurn($validated, $principal, $onDelta, $claimedThreadId);
            if ($receiptService !== null && $receiptId !== null) {
                $status = $response->getStatusCode();
                if ($status >= 200 && $status < 300) {
                    $decoded = $response->getData(true);
                    $receiptService->complete($principal, $receiptId, $status, is_array($decoded) ? $decoded : [], $decoded['run_id'] ?? $principal->requestId);
                } else {
                    $receiptService->fail($principal, $receiptId, $status, $principal->requestId);
                }
            }
            return $response;
        } catch (Throwable $error) {
            if ($receiptService !== null && $receiptId !== null) {
                $receiptService->fail($principal, $receiptId, 500, $principal->requestId);
            }
            throw $error;
        }
    }

    /** @param array<string, mixed> $validated */
    private function executeChatTurn(array $validated, AiPrincipal $principal, ?Closure $onDelta = null, ?string $claimedThreadId = null): JsonResponse
    {
        $mediaIds = array_values(array_unique((array) ($validated['media_ids'] ?? [])));

        if (filled($validated['image'] ?? null)) {
            $imageVal = trim((string) $validated['image']);
            if (str_starts_with($imageVal, 'http://') || str_starts_with($imageVal, 'https://') || str_starts_with($imageVal, 'data:')) {
                return $this->error('REMOTE_URL_FORBIDDEN', 'Raw image URLs and unverified image payloads are forbidden in chat. Upload files through the authenticated media pipeline.', 422);
            }
            if (!Str::isUuid($imageVal)) {
                return $this->error('REMOTE_URL_FORBIDDEN', 'Raw image payloads are forbidden. Provide a valid media UUID or upload via the authenticated media pipeline.', 422);
            }
            if (!in_array($imageVal, $mediaIds, true)) {
                $mediaIds[] = $imageVal;
            }
        }

        $normalizedMediaContext = [];
        if ($mediaIds !== []) {
            if (!$this->featureGate->isMultimodalEnabledForCompany($principal->companyId)) {
                return $this->error('MULTIMODAL_DISABLED', 'Multimodal perception is disabled for this company.', 503);
            }

            $assets = AiMediaAsset::with('latestExtraction')
                ->where('company_id', $principal->companyId)
                ->where('actor_id', $principal->actorId)
                ->whereIn('id', $mediaIds)
                ->whereNull('deleted_at_policy')
                ->get();

            if ($assets->count() !== count($mediaIds)) {
                return $this->error('MEDIA_NOT_FOUND', 'One or more attached media assets are unavailable in this workspace.', 404);
            }

            $extractionsByAssetId = [];
            foreach ($assets as $asset) {
                if ($asset->isExpired()) {
                    return $this->error('MEDIA_EXPIRED', 'Attached media asset has expired.', 410);
                }
                $latest = $asset->latestExtraction;
                if ($latest === null || !$latest->isPreparedOrConfirmed()) {
                    return $this->error('EXTRACTION_CONFIRMATION_REQUIRED', 'Attached media extraction must be reviewed or prepared before use in chat context.', 422);
                }
                $extractionsByAssetId[$asset->id] = $latest;
            }

            $builder = app(NormalizedInputBuilder::class);
            foreach ($assets as $asset) {
                $latest = $extractionsByAssetId[$asset->id];
                if (isset($validated['supplier_photo_revision'])) {
                    $task = app(\App\Ai\Conversation\VoiceWorkflowReply::class)->assertTask(
                        $principal,
                        (string) ($validated['thread_id'] ?? ''),
                        (string) ($validated['active_task_id'] ?? '')
                    );
                    if (
                        $task['action_key'] !== \App\Ai\Conversation\SupplierSetupConversation::KEY
                        || count($assets) !== 1 || $asset->source_kind === 'audio'
                        || $asset->thread_id !== $task['thread_id'] || $asset->workflow_task_id !== $task['id']
                        || !app(\App\Policies\AiMediaAssetPolicy::class)->canStageWriteAction($principal, $asset)
                    ) {
                        return $this->error('SUPPLIER_PHOTO_SCOPE', 'This photo does not belong to the supplier draft.', 403);
                    }
                    if (
                        !$latest->isConfirmed() || (int) $latest->confirmed_by !== $principal->actorId
                        || $latest->revision !== $validated['supplier_photo_revision']
                    ) {
                        return $this->error('SUPPLIER_PHOTO_CHANGED', 'Review and confirm the latest photo extraction before applying it.', 409);
                    }
                    $extracted = $latest->extracted_json;
                    $validated['supplier_photo'] = array_filter([
                        'name' => $extracted['supplier_name'] ?? null,
                        'phone_number' => $extracted['supplier_phone'] ?? null,
                        'vat_number' => $extracted['supplier_gstin'] ?? null,
                    ], fn($value): bool => is_string($value) && trim($value) !== '');
                    if (!$validated['supplier_photo']) {
                        return $this->error('SUPPLIER_PHOTO_EMPTY', 'No supplier name, phone, or GSTIN was found. Try another photo or reply with the details.', 422);
                    }
                    continue;
                }
                if (config('erp_ai.conversation_enabled', false) && $asset->source_kind === 'audio') {
                    if (count($mediaIds) !== 1 || empty($validated['thread_id'])) {
                        return $this->error('VOICE_CONTEXT_REQUIRED', 'Send one confirmed voice instruction in its original conversation thread.', 422);
                    }
                    $voice = app(\App\Ai\Conversation\VoiceWorkflowReply::class);
                    // A first instruction must be verified just as strictly as
                    // a follow-up, but it cannot have an active task ID yet.
                    $validated['voice_source'] = !empty($validated['active_task_id'])
                        ? $voice->consume($principal, $asset, $latest, $validated)
                        : $voice->consumeInitial($principal, $asset, $latest, $validated);
                    continue;
                }
                $companionExtracted = null;
                foreach ($assets as $otherAsset) {
                    if ($otherAsset->id !== $asset->id) {
                        $otherLatest = $extractionsByAssetId[$otherAsset->id] ?? null;
                        if ($otherLatest !== null) {
                            $companionExtracted = (array) $otherLatest->extracted_json;
                            break;
                        }
                    }
                }

                $normalized = $builder->build(
                    principal: $principal,
                    asset: $asset,
                    extracted: (array) $latest->extracted_json,
                    extractionId: $latest->id,
                    extractionRevision: (int) $latest->revision,
                    modelKey: (string) $latest->model_key,
                    companionText: $validated['message'],
                    companionExtracted: $companionExtracted,
                );

                if (!empty($normalized->conflicts)) {
                    return response()->json([
                        'error_code' => 'NORMALIZED_INPUT_CONFLICT',
                        'error_message' => 'Attached media contains unresolved conflicting data. Please resolve conflicts before proceeding.',
                        'conflicts' => $normalized->conflicts,
                    ], 422);
                }

                $normalizedMediaContext[] = [
                    'media_id' => $asset->id,
                    'source_kind' => $asset->source_kind,
                    'confirmation_status' => $latest->confirmation_status,
                    'workflow_task_id' => $asset->workflow_task_id,
                    'normalized_input' => $normalized->toArray(),
                ];
            }
        }

        $existingThreadId = $validated['thread_id'] ?? null;
        $threadId = $existingThreadId ?? $claimedThreadId ?? (string) Str::uuid();
        $question = $validated['message'];
        $conversationEnabled = (bool) config('erp_ai.conversation_enabled', false);

        if (!$existingThreadId && $mediaIds === [] && blank($validated['image'] ?? null)
            && \App\Ai\Planning\BatchIntake::enabled($principal->companyId)
            && preg_match('/^(?:requirements for|what (?:do i need|is required) (?:for|to)) /i', trim($question))) {
            $guide = $this->runWorkflowTurn($principal, $threadId, $question, $validated, true);
            if ($guide !== null) return $guide;
            $existingThreadId = $threadId;
        }

        // Start the same guided workflow on an initial text turn. The server owns
        // the skill marker and never accepts an operation or slots from the client.
        if ($conversationEnabled && config('erp_ai.runtime_skills_enabled') && config('erp_ai.preparation_handoff_enabled')
            && !$mediaIds && empty($validated['choice_set_id']) && empty($validated['choice_id'])
            && empty($validated['active_task_id'])
            && app(\App\Ai\Services\PurchasePreparationHandoffService::class)->isExplicitPreparationRequest($question)) {
            $selection = app(RuntimeSkillSelector::class)->select($principal, $question);
            if ($selection->skillId === 'po-prepare' && ($selection->isClarification || $this->featureGate->isReadOnly($principal->companyId))) {
                return $this->error('AI_PREPARATION_FORBIDDEN', 'Purchase preparation is unavailable for this account.', 403);
            }
            if ($selection->skillId === 'po-prepare') {
                $validated['client_turn_id'] ??= (string) Str::uuid();
                $validated['handoff_skill'] = $selection->toAuditMetadata();
                return $this->runWorkflowTurn($principal, $threadId, $question, $validated, $existingThreadId === null)
                    ?? $this->error('AI_WORKFLOW_UNAVAILABLE', 'Purchase order workflow is unavailable.', 422);
            }
        }

        if (config('erp_ai.turn_orchestrator_enabled', false)) {
            $turnContext = new ChatTurnContext(
                principal: $principal,
                validated: $validated,
                question: $question,
                threadId: $threadId,
                existingThreadId: $existingThreadId,
                mediaIds: $mediaIds,
                normalizedMediaContext: $normalizedMediaContext,
                hasVoiceSource: isset($validated['voice_source']),
                hasSupplierPhoto: isset($validated['supplier_photo']),
                hasChoice: !empty($validated['choice_set_id']) || !empty($validated['choice_id']),
                conversationEnabled: $conversationEnabled,
                onDelta: $onDelta,
            );

            return app(ChatTurnOrchestrator::class)->handle(
                $turnContext,
                fn(array $plan): JsonResponse => $this->runDeterministicTurn($principal, $threadId, $existingThreadId, $question, $plan),
                fn(): ?JsonResponse => $this->runWorkflowTurn($principal, $threadId, $question, $validated),
                fn(): JsonResponse => $this->runCopilotTurn($principal, $threadId, $existingThreadId, $question, $validated, $mediaIds, $normalizedMediaContext, $onDelta),
            );
        }

        $deterministic = $mediaIds === [] && blank($validated['image'] ?? null)
            && empty($validated['choice_set_id']) && empty($validated['choice_id'])
            ? app(\App\Ai\Deterministic\DeterministicReadRouter::class)->plan($question)
            : null;
        $isStandaloneDeterministicRead = $deterministic !== null
            && !isset($validated['voice_source'])
            && !isset($validated['supplier_photo']);
        if (
            $conversationEnabled && ($mediaIds === [] || isset($validated['voice_source']) || isset($validated['supplier_photo']))
            && $existingThreadId !== null && (isset($validated['voice_source']) || !$isStandaloneDeterministicRead)
        ) {
            $workflowResponse = $this->runWorkflowTurn($principal, $threadId, $question, $validated);
            if ($workflowResponse !== null) {
                return $workflowResponse;
            }
        }
        // Strict, read-only and rules-only turns should not spend model RPM,
        // tokens or credits. All ERP reads still pass ErpToolExecutor policies.
        if ($deterministic !== null) {
            return $this->runDeterministicTurn(
                $principal,
                $threadId,
                $existingThreadId,
                $question,
                $deterministic
            );
        }

        return $this->runCopilotTurn($principal, $threadId, $existingThreadId, $question, $validated, $mediaIds, $normalizedMediaContext, $onDelta);
    }

    /** @param array<string, mixed> $validated */
    private function runWorkflowTurn(AiPrincipal $principal, string $threadId, string $question, array $validated, bool $newThread = false): ?JsonResponse
    {
        try {
            if (!$newThread && !$this->ownedThreads($principal)->where('id', $threadId)->exists()) {
                return $this->threadNotFound();
            }
            $router = app(\App\Ai\Conversation\ConversationTurnRouter::class);
            $interpretation = isset($validated['handoff_skill']) ? null : $router->interpretTurn($principal, $threadId, $validated);
            $conversation = DB::transaction(function () use ($principal, $threadId, $validated, $question, $router, $interpretation, $newThread): ?array {
                if ($newThread) {
                    $this->insertThread($principal, $threadId, Str::limit($question, 60));
                }
                if (!$this->ownedThreads($principal)->where('id', $threadId)->lockForUpdate()->first()) {
                    abort(404, 'Conversation is unavailable.');
                }
                if (isset($validated['handoff_skill'])
                    && app(\App\Ai\Conversation\ActiveWorkflowTaskResolver::class)->hasActiveTask($principal, $threadId)
                    && !DB::table('ai_workflow_task_events')->whereIn('task_id',
                        app(\App\Ai\Conversation\ActiveWorkflowTaskResolver::class)->tasks($principal, $threadId)->select('id'))
                        ->where('metadata_json->client_turn_id', $validated['client_turn_id'])->exists()) {
                    throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException('Resolve the current draft before starting another purchase order.');
                }
                $result = $router->route($principal, $threadId, $validated, $interpretation);
                if ($result === null) {
                    return null;
                }
                if (empty($result['replayed'])) {
                    // Deterministic workflow replies do not reserve model credits.
                    // A semantic interpretation, when required, was metered before this transaction.
                    $evidence = [
                        'facts' => $this->conversationFacts($result),
                        'sources' => [],
                        'warnings' => [],
                        'answer_status' => 'needs_input',
                        'workflow' => $result,
                        'interaction_type' => 'workflow_continuation'
                    ];
                    $response = new AgentResponse(
                        $principal->requestId,
                        $result['message'],
                        new \Laravel\Ai\Responses\Data\TextUsage,
                        new \Laravel\Ai\Responses\Data\Meta
                    );
                    $this->storeTurn($principal, $threadId, $question, $result['message'], $response, $evidence);
                    $this->ownedThreads($principal)->where('id', $threadId)->update(['updated_at' => now()]);
                }
                return $result;
            }, 3);
            if ($conversation !== null) {
                return response()->json([
                    'thread_id' => $threadId,
                    'status' => 'completed',
                    'interaction_type' => 'workflow_continuation',
                    'workflow' => $conversation,
                    ...isset($conversation['skill']) ? ['skill' => $conversation['skill']] : [],
                    'message' => $conversation['message'],
                    'answer_status' => 'needs_input',
                    'facts' => $this->conversationFacts($conversation),
                    'sources' => [],
                    'warnings' => [],
                    'scope' => $this->scope($principal)
                ]);
            }

            return null;
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $error) {
            return $this->error('TASK_REVISION_CONFLICT', $error->getMessage(), 409);
        }
    }

    /**
     * @param array<string, mixed> $validated
     * @param list<string> $mediaIds
     * @param list<array<string, mixed>> $normalizedMediaContext
     */
    private function runCopilotTurn(
        AiPrincipal $principal,
        string $threadId,
        ?string $existingThreadId,
        string $question,
        array $validated,
        array $mediaIds,
        array $normalizedMediaContext,
        ?Closure $onDelta = null,
    ): JsonResponse {
        $skillSelection = null;
        if (config('erp_ai.runtime_skills_enabled', false)) {
            $hasActiveTaskForSkill = config('erp_ai.conversation_enabled', false)
                && $existingThreadId !== null
                && app(\App\Ai\Conversation\ActiveThreadContextResolver::class)->hasActiveWork($principal, $threadId);
            $isOpticalCompany = false;
            try {
                $companyCtx = new CompanyContext($principal->companyId, $principal->branchId, $principal->financialYearId);
                $isOpticalCompany = app(\App\Ai\Knowledge\IndustryContextResolver::class)->isOptical($companyCtx);
            } catch (Throwable) {
                $isOpticalCompany = false;
            }
            $previousSkill = null;
            if ($existingThreadId !== null && !$hasActiveTaskForSkill && $mediaIds === []) {
                if (!$this->ownedThreads($principal)->where('id', $threadId)->exists()) {
                    return $this->threadNotFound();
                }
                $previous = json_decode($this->messages($threadId, newestFirst: true)->where('role', 'assistant')
                    ->value('meta') ?? '{}', true);
                if (is_array($previous) && $this->canReplay($principal, $previous)) {
                    $previousSkill = $previous['skill']['id'] ?? null;
                }
            }
            $skillSelection = app(RuntimeSkillSelector::class)->select($principal, $question, [
                'previous_skill' => $previousSkill,
                'channel' => 'sdk',
                'media_ids' => $mediaIds,
                'normalized_media_context' => $normalizedMediaContext,
                'has_active_task' => $hasActiveTaskForSkill,
                'has_choice' => !empty($validated['choice_set_id']) || !empty($validated['choice_id']),
                'has_voice_source' => isset($validated['voice_source']),
                'is_optical' => $isOpticalCompany,
            ]);
            if (config('erp_ai.skill_classifier_enabled') && !$hasActiveTaskForSkill
                && !$mediaIds && !$normalizedMediaContext && !isset($validated['image'])
                && empty($validated['choice_set_id']) && empty($validated['choice_id']) && !isset($validated['voice_source'])) {
                $reader = new AiPrincipal(...array_replace(get_object_vars($principal), ['threadId' => $threadId]));
                try {
                    $skillSelection = app(RuntimeSkillSelector::class)->classifyRead(
                        $reader, $question, $skillSelection, function (array $eligible) use ($reader, $threadId, $question) {
                            $model = $this->modelGateway->resolveApprovedModel();
                            // The gateway deduplicates admission by request ID across both model steps.
                            DB::transaction(fn () => $this->modelGateway->admitRequest($reader, now('UTC')->toDateString(), $threadId));
                            return (new \App\Ai\Skills\SkillClassificationAgent($reader, $this->modelGateway, $eligible))
                                ->prompt(json_encode(['question' => $question], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                                    provider: $model['provider'], model: $model['model'], timeout: (int) config('erp_ai.timeout', 45))->toArray();
                        },
                    );
                } catch (TooManyRequestsHttpException $error) {
                    return $this->error('AI_QUOTA_EXCEEDED', $error->getMessage(), 429);
                } catch (Throwable $error) {
                    Log::warning('Skill classification unavailable.', ['exception_type' => $error::class]);
                }
            }
            if ($skillSelection->isClarification && $skillSelection->clarificationMessage !== null) {
                return $this->runDeterministicTurn($principal, $threadId, $existingThreadId, $question, [
                    'type' => 'clarify',
                    'message' => $skillSelection->clarificationMessage,
                    'interaction_type' => 'skill_clarification',
                    'skill' => $skillSelection->toAuditMetadata(),
                ]);
            }
            if (config('erp_ai.agent_planner_enabled', false)
                && !$hasActiveTaskForSkill
                && $skillSelection->skillId === 'inventory-review'
                && AiAgentOrchestrator::matchesLowStockAndOpenOrders($question)) {
                return $this->runDeterministicTurn($principal, $threadId, $existingThreadId, $question, [
                    'type' => 'agent_plan',
                    'interaction_type' => 'agent_plan',
                    'skill' => $skillSelection->toAuditMetadata(),
                    'allowed_tools' => $skillSelection->authorizedToolKeys,
                ]);
            }
        }

        $principal = new AiPrincipal(...array_replace(get_object_vars($principal), ['threadId' => $threadId]));
        $imageInput = $validated['image'] ?? null;
        $quotaDate = now('UTC')->toDateString();
        try {
            $model = $this->modelGateway->resolveApprovedModel();
            $admitted = DB::transaction(function () use ($principal, $existingThreadId, $threadId, $question, $quotaDate, $model): bool {
                if ($existingThreadId && !$this->ownedThreads($principal)->where('id', $threadId)->lockForUpdate()->first()) {
                    return false;
                }

                $this->modelGateway->admitRequest($principal, $quotaDate, $threadId);
                if ($existingThreadId === null) {
                    $this->insertThread($principal, $threadId, Str::limit($question, 60));
                }

                DB::table('ai_runs')->insert([
                    'id' => $principal->requestId,
                    'trace_id' => $principal->requestId,
                    'thread_id' => $threadId,
                    'actor_id' => $principal->actorId,
                    ...$this->scope($principal),
                    'agent_key' => 'erp_copilot',
                    'model_provider' => $model['provider'],
                    'model_key' => $model['model'],
                    'prompt_version' => 'v1',
                    'status' => 'running',
                    'request_hash' => hash('sha256', $question),
                    'started_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                return true;
            }, 3);
        } catch (TooManyRequestsHttpException $error) {
            return $this->error('AI_QUOTA_EXCEEDED', $error->getMessage(), 429);
        } catch (ServiceUnavailableHttpException $error) {
            return $this->error('AI_DISABLED', $error->getMessage(), 503);
        } catch (Throwable $error) {
            Log::warning('AI chat admission failed.', ['exception_type' => $error::class]);
            return $this->error('AI_INTERNAL_ERROR', 'The ERP could not start this request.', 500);
        }

        if (!$admitted) {
            return $this->threadNotFound();
        }

        $run = DB::table('ai_runs')->where('company_id', $principal->companyId)->where('id', $principal->requestId);
        $tracer = app(\App\Ai\Observability\AiTraceRecorder::class);
        $turnSpanId = $tracer->startSpan($principal, 'turn', 'chat.copilot', $principal->requestId);
        $feedbackLoop = app(\App\Ai\Observability\AiFeedbackLoopService::class);
        $activeSkillId = $skillSelection?->skillId;
        $copilotGuidance = $feedbackLoop->activeGuidanceForCopilot($principal, $activeSkillId);
        $memorySummary = app(\App\Ai\Services\AnswerMemoryService::class)->activeSummaryForCopilot($principal);
        if ($memorySummary !== []) {
            $copilotGuidance = array_values(array_merge($copilotGuidance, $memorySummary));
        }
        $forceVerifiedTemplate = $feedbackLoop->shouldForceVerifiedTemplate($principal->companyId, $activeSkillId);
        if ($skillSelection !== null) {
            $tracer->recordSpan($principal, 'skill', $skillSelection->skillId, 0, 'ok', [
                'skill_id' => $skillSelection->skillId,
                'skill_version' => $skillSelection->skillVersion,
                'owner' => $skillSelection->owner,
            ], runId: $principal->requestId);
        }

        try {
            $history = $this->messages($threadId, newestFirst: true)->limit(8)
                ->get(['role', 'content', 'meta'])->reverse()
                ->filter(fn(stdClass $message) => $this->canReplay($principal, json_decode($message->meta, true) ?? []))
                ->map(fn(stdClass $message) => new Message($message->role, mb_substr($message->content, 0, 2000)))
                ->values()->all();

            $attachments = [];

            $activeEntities = DB::table('ai_thread_entities')
                ->where('thread_id', $threadId)
                ->where('company_id', $principal->companyId)
                ->where('branch_id', $principal->branchId)
                ->where('financial_year_id', $principal->financialYearId)
                ->whereIn('entity_type', array_keys(array_filter([
                    'customer' => $principal->hasTool('receivables.invoices.v1'),
                    'invoice' => $principal->hasTool('receivables.invoice_allocations.v1'),
                    'supplier' => $principal->hasTool('payables.summary.v1'),
                ])))
                ->latest('updated_at')
                ->limit(5)
                ->get(['entity_type', 'entity_id', 'as_of'])
                ->map(fn(stdClass $r): array => (array) $r)
                ->all();

            $readToolsOnly = config('erp_ai.conversation_enabled', false)
                && app(\App\Ai\Conversation\ActiveThreadContextResolver::class)->hasActiveWork($principal, $threadId);
            $scopedPrincipal = $principal->withTurnScope(\App\Ai\DTOs\AiTurnScope::sdkDefault(
                readOnly: $readToolsOnly,
                taskState: $readToolsOnly ? 'active_workflow_task' : 'none',
            ));

            $copilot = new ErpCopilot(
                $scopedPrincipal,
                $history,
                fn(PendingStep $step, Closure $next) => $this->modelGateway->budgetStep($scopedPrincipal, $quotaDate, $step, $next),
                $activeEntities,
                $normalizedMediaContext,
                readToolsOnly: $readToolsOnly,
                skillSelection: $skillSelection,
                feedbackGuidance: $copilotGuidance,
            );
            $responseRisk = app(ResponseRiskClassifier::class)->classify($question, $activeEntities, $normalizedMediaContext);
            // Even greetings can produce financial claims before the first tool event.

            if ($onDelta === null) {
                $response = $copilot->prompt($question, attachments: $attachments, provider: $model['provider'], model: $model['model'], timeout: (int) config('erp_ai.timeout', 90));
            } else {
                $response = null;
                $stream = $copilot->stream($question, attachments: $attachments, provider: $model['provider'], model: $model['model'], timeout: (int) config('erp_ai.timeout', 90));
                $stream->then(function (\Laravel\Ai\Responses\StreamedAgentResponse $completed) use (&$response): void {
                    $response = $completed;
                });
                foreach ($stream as $event) {
                    // Drain the SDK stream. Only verified text may reach the client.
                }
                if (!$response instanceof AgentResponse)
                    throw new \RuntimeException('The model stream did not complete.');
            }

            Log::info('ERP Copilot response diagnostics', [
                'run_id' => $principal->requestId,
                'model' => $model['model'],
                'text_length' => mb_strlen($response->text ?? ''),
                'tool_results' => $response->toolResults->count(),
                'input_tokens' => $response->usage->inputTokens ?? 0,
                'output_tokens' => $response->usage->outputTokens ?? 0,
                'response_risk' => $responseRisk,
                'buffered_stream' => $onDelta !== null,
            ]);

            $evidence = $this->evidence($response);
            $rawText = trim((string) ($response->text ?? ''));
            $answerStatus = $evidence['answer_status'];
            $verifiedFacts = app(VerifiedFactExtractor::class)->extract($evidence['facts'], $this->scope($principal));
            $verifierStart = hrtime(true);
            $verification = app(FinancialResponseVerifier::class)->verify($rawText, $evidence, $verifiedFacts, $question, $forceVerifiedTemplate);
            $tracer->recordSpan(
                principal: $principal,
                spanKind: 'verifier',
                name: 'financial_response_verifier',
                durationMs: (int) round((hrtime(true) - $verifierStart) / 1_000_000),
                status: $verification['verified'] ? 'ok' : 'warning',
                attributes: [
                    'verified' => $verification['verified'],
                    'fallback_applied' => $verification['fallback_applied'],
                    'reason_code' => $verification['reason_code'],
                    'response_risk' => $responseRisk,
                ],
                errorCode: $verification['fallback_applied'] ? ($verification['reason_code'] ?? null) : null,
                runId: $principal->requestId,
            );
            $answer = $verification['answer'];

            // Emit only the same verified text returned by REST.
            if ($onDelta !== null && $answer !== '') {
                foreach (mb_str_split($answer, 256) as $chunk) {
                    $onDelta($chunk);
                }
            }

            $storedEvidence = $evidence + [
                'verified_facts' => array_map(static fn($f): array => $f->toArray(), $verifiedFacts),
                'verification' => [
                    'verified' => $verification['verified'],
                    'fallback_applied' => $verification['fallback_applied'],
                    'reason_code' => $verification['reason_code'],
                    'fact_ids' => $verification['fact_ids'],
                ],
            ] + ($skillSelection !== null ? ['skill' => $skillSelection->toAuditMetadata()] : []);

            DB::transaction(function () use ($principal, $threadId, $question, $answer, $response, $storedEvidence, $run): void {
                $this->storeTurn($principal, $threadId, $question, $answer, $response, $storedEvidence);
                $this->ownedThreads($principal)->where('id', $threadId)->update(['updated_at' => now()]);
                $run->update(['status' => 'completed', 'completed_at' => now(), 'updated_at' => now()]);
            }, 3);

            $tracer->finishSpan($turnSpanId, 'ok', [
                'route' => 'copilot',
                'skill_id' => $activeSkillId,
                'tool_count' => $response->toolResults->count(),
                'answer_status' => $answerStatus,
            ], inputTokens: (int) ($response->usage->inputTokens ?? 0), outputTokens: (int) ($response->usage->outputTokens ?? 0));
            $turnStarted = request()->attributes->get('ai_turn_start');
            if (is_int($turnStarted)) {
                app(\App\Ai\Telemetry\TelemetryDispatcher::class)->recordLatency(
                    'chat.copilot',
                    (int) ((hrtime(true) - $turnStarted) / 1_000_000),
                    $principal,
                    ['skill_id' => $activeSkillId, 'status' => 'completed'],
                );
            }

            return response()->json([
                'run_id' => $principal->requestId,
                'trace_id' => $principal->requestId,
                'thread_id' => $threadId,
                'status' => 'completed',
                'answer_status' => $answerStatus,
                'message' => $answer,
                ...$evidence,
                'scope' => $this->scope($principal),
                'usage' => [
                    ...$response->usage->toArray(),
                    'tool_count' => $response->toolResults->count(),
                ],
            ] + ($skillSelection !== null ? ['skill' => $skillSelection->toAuditMetadata()] : []));
        } catch (Throwable $error) {
            [$code, $message, $status] = match (true) {
                $error instanceof TooManyRequestsHttpException => ['AI_QUOTA_EXCEEDED', $error->getMessage(), 429],
                $error instanceof ServiceUnavailableHttpException => ['AI_DISABLED', $error->getMessage(), 503],
                $error instanceof AiException || $error instanceof RequestException || $error instanceof ConnectionException
                => ['AI_PROVIDER_UNAVAILABLE', 'The AI provider could not complete this request.', 502],
                default => ['AI_INTERNAL_ERROR', 'The ERP could not complete this request.', 500],
            };
            $run->update(['status' => 'failed', 'error_code' => $code, 'completed_at' => now(), 'updated_at' => now()]);
            $tracer->finishSpan($turnSpanId, 'error', ['route' => 'copilot', 'skill_id' => $activeSkillId], errorCode: $code);
            Log::warning('AI chat run failed.', [
                'run_id' => $principal->requestId,
                'company_id' => $principal->companyId,
                'error_code' => $code,
                'exception_type' => $error::class,
                'file' => $error->getFile() . ':' . $error->getLine(),
            ]);

            return response()->json([
                'error_code' => $code,
                'error_message' => $message,
                'answer_status' => $code === 'AI_PROVIDER_UNAVAILABLE' ? 'provider_error' : 'tool_error',
            ], $status);
        }
    }

    /**
     * Run trusted PHP/SQL operations before the LLM path. No gateway admission,
     * provider dispatch, token reservation or credit-meter call is made.
     *
     * These are still normal audited ERP runs and authorized tool invocations.
     *
     * @param array{type:string,tool?:string,input?:array,message?:string} $plan
     */
    private function conversationFacts(array $state): array
    {
        $facts = [['tool' => 'workflow.clarification.v1', 'data' => $state]];
        $partyKeys = [
            \App\Ai\Conversation\SupplierSetupConversation::KEY,
            \App\Ai\Conversation\CustomerSetupConversation::KEY,
            \App\Ai\Conversation\CustomerUpdateConversation::KEY,
        ];
        if (in_array($state['action_key'] ?? null, $partyKeys, true) && isset($state['proposal_id'])) {
            $facts[] = [
                'tool' => $state['action_key'],
                'data' => $state['preview'] + array_intersect_key(
                    $state,
                    array_flip(['proposal_id', 'version', 'action_key', 'task_id', 'task_revision'])
                )
            ];
        }
        return $facts;
    }

    private function runDeterministicTurn(
        AiPrincipal $principal,
        string $threadId,
        ?string $existingThreadId,
        string $question,
        array $plan
    ): JsonResponse {
        try {
            $available = DB::transaction(function () use ($principal, $threadId, $existingThreadId, $question): bool {
                if ($existingThreadId !== null) {
                    if (!$this->ownedThreads($principal)->where('id', $threadId)->lockForUpdate()->first()) {
                        return false;
                    }
                } else {
                    $this->insertThread($principal, $threadId, Str::limit($question, 60));
                }

                DB::table('ai_runs')->insert([
                    'id' => $principal->requestId,
                    'trace_id' => $principal->requestId,
                    'thread_id' => $threadId,
                    'actor_id' => $principal->actorId,
                    ...$this->scope($principal),
                    'agent_key' => 'erp_copilot',
                    'model_provider' => 'deterministic',
                    'model_key' => 'php_sql.v1',
                    'prompt_version' => 'rules-v1',
                    'status' => 'running',
                    'request_hash' => hash('sha256', $question),
                    'started_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                return true;
            }, 3);
            if (!$available) {
                return $this->threadNotFound();
            }
        } catch (Throwable $error) {
            Log::warning('Deterministic ERP run could not be admitted.', [
                'company_id' => $principal->companyId,
                'exception_type' => $error::class,
            ]);
            return $this->error('ERP_READ_UNAVAILABLE', 'The ERP could not start this authorized check.', 503);
        }

        $tracer = app(\App\Ai\Observability\AiTraceRecorder::class);
        $detSpanId = $tracer->startSpan($principal, 'turn', 'chat.deterministic', $principal->requestId);
        $tracer->recordSpan($principal, 'route', (string) ($plan['type'] ?? 'deterministic'), 0, 'ok', [
            'route' => 'deterministic',
            'plan_type' => (string) ($plan['type'] ?? 'deterministic'),
            'skill_id' => $plan['skill']['id'] ?? 'exact-read',
        ], runId: $principal->requestId);

        try {
            $facts = $sources = $warnings = [];
            $answerStatus = 'verified';
            $toolCount = 0;
            $answer = (string) ($plan['message'] ?? '');
            $extra = isset($plan['skill']) ? ['skill' => $plan['skill']] : [];
            if ($plan['type'] === 'agent_plan') {
                $result = app(AiAgentOrchestrator::class)->execute(
                    $principal,
                    AiAgentOrchestrator::buildLowStockAndOpenOrdersPlan(),
                    skillAllowedTools: $plan['allowed_tools'],
                );
                $answer = $result->summary;
                $answerStatus = $result->answerStatus;
                $facts = $result->facts;
                $warnings = $result->limitations;
                $toolCount = count($result->trace);
                $extra['stop_reason'] = $result->stopReason;
                if ($result->stopReason === 'DEADLINE_EXCEEDED' && count($facts) === 1
                    && $facts[0]['tool'] === 'inventory.stock_summary.v1'
                    && app(\App\Ai\Planning\InventoryPlanRecovery::class)->enabled()) {
                    $extra['paused_run_id'] = $principal->requestId;
                    $answer .= "\n\nThe open purchase order check will resume in this conversation.";
                }
                $extra['verified_facts'] = array_map(static fn($fact): array => $fact->toArray(), $result->verifiedFacts);
            } elseif ($plan['type'] === 'tool') {
                $toolCount = 1;
                $tool = app(\App\Ai\Services\ErpToolExecutor::class)->execute(
                    $principal->requestId,
                    $principal,
                    (string) $plan['tool'],
                    (array) ($plan['input'] ?? []),
                );

                if ($tool->status !== 'ok') {
                    $answerStatus = 'tool_error';
                    $answer = $tool->status === 'denied'
                        ? 'This ERP report is unavailable under your current permissions or scope.'
                        : 'The ERP could not complete the requested report. Check the selected company, branch and financial year.';
                    $warnings[] = $tool->errorCode ?? 'ERP_READ_FAILED';
                } elseif (isset($tool->data['product_lookup_status'])) {
                    $answerStatus = $tool->data['product_lookup_status'] === 'ambiguous' ? 'needs_input' : 'no_data';
                    $answer = $tool->warnings[0];
                } else {
                    $facts[] = [
                        'tool' => $tool->toolKey,
                        'as_of' => $tool->asOf,
                        'data' => $tool->data,
                        'reconciled' => $tool->reconciled,
                    ];
                    $warnings = $tool->warnings;
                    $answerStatus = $tool->reconciled ? 'verified' : 'unreconciled';
                    $answer = app(VerifiedSummaryBuilder::class)->build($facts, $warnings);
                    foreach ($tool->sourceRefs as $href) {
                        if (count($sources) >= 20)
                            break;
                        if (is_string($href) && preg_match('~^/[a-z0-9][^\\\\\x00-\x20]*$~iD', $href)) {
                            $sources[$href] = ['title' => 'Authoritative ERP report', 'href' => $href];
                        }
                    }
                }
            } elseif ($plan['type'] === 'answer_memory') {
                $memoryResult = app(\App\Ai\Skills\AnswerMemorySkill::class)->handle($principal, (array) ($plan['memory_intent'] ?? ['action' => 'list']));
                $answer = $memoryResult['message'];
                $answerStatus = $memoryResult['answer_status'];
                $facts = $memoryResult['facts'];
                $sources = $memoryResult['sources'];
            } elseif ($plan['type'] === 'master_help') {
                $help = \App\Ai\Deterministic\MasterReferenceHelp::answer($principal, (string) ($plan['topic'] ?? 'customer_fields'));
                $answer = $help['message'];
                $answerStatus = $help['answer_status'];
                $facts = $help['facts'];
                $sources = $help['sources'];
            } elseif ($plan['type'] === 'clarify') {
                $answerStatus = 'needs_input';
            }

            $evidence = [
                'facts' => $facts,
                'sources' => array_values($sources),
                'warnings' => $warnings,
                'answer_status' => $answerStatus,
                'interaction_type' => $plan['interaction_type'] ?? 'deterministic_erp',
                ...$extra,
            ];
            $response = new AgentResponse(
                $principal->requestId,
                $answer,
                new \Laravel\Ai\Responses\Data\TextUsage,
                new \Laravel\Ai\Responses\Data\Meta,
            );
            DB::transaction(function () use ($principal, $threadId, $question, $answer, $response, $evidence): void {
                if (isset($evidence['paused_run_id'])) {
                    app(\App\Ai\Planning\InventoryPlanRecovery::class)->pause($principal, $threadId);
                }
                $this->storeTurn($principal, $threadId, $question, $answer, $response, $evidence);
                $this->ownedThreads($principal)->where('id', $threadId)->update(['updated_at' => now()]);
                DB::table('ai_runs')->where('id', $principal->requestId)->where('company_id', $principal->companyId)
                    ->update(['status' => 'completed', 'completed_at' => now(), 'updated_at' => now()]);
            }, 3);

            $tracer->finishSpan($detSpanId, 'ok', [
                'route' => 'deterministic',
                'plan_type' => (string) ($plan['type'] ?? 'deterministic'),
                'tool_count' => $toolCount,
                'answer_status' => $answerStatus,
            ]);
            $turnStarted = request()->attributes->get('ai_turn_start');
            if (is_int($turnStarted)) {
                app(\App\Ai\Telemetry\TelemetryDispatcher::class)->recordLatency(
                    'chat.deterministic',
                    (int) ((hrtime(true) - $turnStarted) / 1_000_000),
                    $principal,
                    ['skill_id' => $plan['skill']['id'] ?? 'exact-read', 'status' => 'completed'],
                );
            }

            return response()->json([
                'run_id' => $principal->requestId,
                'trace_id' => $principal->requestId,
                'thread_id' => $threadId,
                'status' => 'completed',
                'message' => $answer,
                ...$evidence,
                'scope' => $this->scope($principal),
                'usage' => [
                    'input_tokens' => 0,
                    'output_tokens' => 0,
                    'tool_count' => $toolCount,
                    'credits_debited' => 0,
                    'model_calls' => 0
                ],
            ]);
        } catch (Throwable $error) {
            DB::table('ai_runs')->where('id', $principal->requestId)->where('company_id', $principal->companyId)
                ->update(['status' => 'failed', 'error_code' => 'ERP_READ_UNAVAILABLE', 'completed_at' => now(), 'updated_at' => now()]);
            $tracer->finishSpan($detSpanId, 'error', ['route' => 'deterministic'], errorCode: 'ERP_READ_UNAVAILABLE');
            Log::warning('Deterministic ERP run failed.', [
                'run_id' => $principal->requestId,
                'company_id' => $principal->companyId,
                'exception_type' => $error::class,
            ]);
            return $this->error('ERP_READ_UNAVAILABLE', 'The ERP could not complete this verified check.', 503);
        }
    }

    private function principal(Request $request): AiPrincipal
    {
        abort_if($request->query->has('branch_scope'), 422, 'Copilot uses the selected branch.');
        $actor = $request->user()->id;
        $context = $this->contextResolver->forActor($request->attributes->get(CompanyContext::class), $actor);
        $workspaceScope = $request->header('X-AI-Scope');
        abort_if($workspaceScope !== null && $workspaceScope !== implode('/', [
            $context->companyId,
            $context->branchId,
            $context->financialYearId,
        ]), 409, 'The active ERP context changed. Reload the copilot workspace.');

        return $this->principalFactory->createForUser($actor, $context->companyId, $context->branchId, $context->financialYearId);
    }

    private function accessDenial(AiPrincipal $principal): ?JsonResponse
    {
        if (!$this->featureGate->isEnabledForCompany($principal->companyId)) {
            return $this->error('AI_DISABLED', 'AI capabilities are disabled for this company.', 503);
        }
        if (!$principal->isActive || $principal->permittedToolNames === []) {
            return $this->error('AI_TOOL_FORBIDDEN', 'You do not have permission to use AI tools for this company.', 403);
        }

        return null;
    }

    private function scope(AiPrincipal $principal): array
    {
        return [
            'company_id' => $principal->companyId,
            'branch_id' => $principal->branchId,
            'financial_year_id' => $principal->financialYearId,
        ];
    }

    private function ownedThreads(AiPrincipal $principal): Builder
    {
        return DB::table('ai_thread_scopes')->where($this->scope($principal))
            ->where('user_id', $principal->actorId)->where('status', 'active')
            ->where(fn(Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    private function insertThread(AiPrincipal $principal, string $id, string $title): void
    {
        DB::table('ai_thread_scopes')->insert([
            'id' => $id,
            'sdk_conversation_id' => $id,
            'user_id' => $principal->actorId,
            ...$this->scope($principal),
            'title' => $title,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function messages(string $authorizedThreadId, bool $newestFirst = false): Builder
    {
        $direction = $newestFirst ? 'desc' : 'asc';

        return DB::table('agent_conversation_messages')->where('conversation_id', $authorizedThreadId)
            ->where('agent', 'erp_copilot')->where('status', 'completed')->whereIn('role', ['user', 'assistant'])
            ->orderBy('created_at', $direction)
            // Old UUIDv4 turns could share one timestamp. Put the user before the assistant on ties.
            ->orderByRaw("CASE WHEN SUBSTRING(id, 15, 1) = '7' THEN 2 WHEN role = 'user' THEN 0 ELSE 1 END {$direction}")
            ->orderBy('id', $direction);
    }

    private function canReplay(AiPrincipal $principal, array $metadata): bool
    {
        $context = new CompanyContext($principal->companyId, $principal->branchId, $principal->financialYearId);
        $required = [];
        foreach ($metadata['verified_facts'] ?? [] as $verifiedFact) {
            $sourceTool = (string) ($verifiedFact['source_tool'] ?? '');
            if ($sourceTool === '' || str_starts_with($sourceTool, 'workflow.') || str_starts_with($sourceTool, 'setup.')) {
                continue;
            }
            $registry = app(\App\Ai\Registries\ActionCapabilityRegistry::class);
            if ($registry->has($sourceTool)) {
                $required = array_merge($required, $registry->get($sourceTool)->requiredPermissions);
                continue;
            }
            if (!$principal->hasTool($sourceTool)) {
                return false;
            }
        }
        foreach ($metadata['facts'] ?? [] as $fact) {
            $tool = $fact['tool'] ?? '';
            $data = $fact['data'] ?? [];
            $registeredAction = $data['action_key'] ?? $tool;
            $registry = app(\App\Ai\Registries\ActionCapabilityRegistry::class);
            if ($registry->has($registeredAction)) {
                $required = array_merge($required, $registry->get($registeredAction)->requiredPermissions);
                continue;
            }

            if (
                in_array($tool, [
                    'workflow.clarification.v1',
                    'purchase_order.create.v1',
                    'sales_order.create.v1',
                    'grn.create.v1',
                    'purchase_bill.create.v1',
                    'action.purchase_order.v1',
                    'action.sales_order.v1',
                ], true) || str_starts_with($tool, 'setup.')
            ) {
                $actionKey = $data['action_key'] ?? $tool;
                if (str_contains($actionKey, 'sales') || str_contains($tool, 'sales') || str_contains($tool, 'customer')) {
                    $required[] = 'sales-add';
                } else {
                    $required[] = 'purchases-add';
                }
                continue;
            }

            if (!$principal->hasTool($tool)) {
                return false;
            }

            if (
                !isset($metadata['answer_status']) && in_array($tool, [
                    'documents.preview.v1',
                    'orders.open.v1',
                    'inventory.stock_summary.v1',
                    'knowledge.query.v1',
                    'receivables.invoice_allocations.v1',
                    'sales.summary.v1',
                ], true)
            ) {
                return false;
            }

            if ($tool === 'documents.preview.v1') {
                $required[] = ($data['document_type'] ?? null) === 'purchase_order' ? 'purchases-index' : 'sales-index';
            }
            if ($tool === 'orders.open.v1') {
                foreach ($data['included_types'] ?? [] as $type) {
                    $required[] = $type === 'purchase' ? 'purchases-index' : 'sales-index';
                }
            }
            if ($tool === 'inventory.stock_summary.v1' && ($data['valuation_visible'] ?? true)) {
                $required[] = 'purchases-index';
            }
        }

        $required = array_unique($required);
        return $required === [] || array_diff($required, app(CommercialPermission::class)->allowed($required, $context, $principal->actorId)) === [];
    }

    private function evidence(AgentResponse $response): array
    {
        $facts = $sources = $warnings = [];
        $failed = $unreconciled = $noData = false;
        foreach ($response->toolResults as $result) {
            $payload = $result->successful() ? json_decode($result->text(), true) : null;
            if (($payload['status'] ?? null) === 'needs_input') {
                $warnings[] = $payload['message'] ?? 'Additional details are required to complete this proposal.';
                if (!empty($payload['required_inputs']) || !empty($payload['task_id'])) {
                    $facts[] = [
                        'tool' => 'workflow.clarification.v1',
                        'as_of' => now()->toDateString(),
                        'data' => $payload,
                        'reconciled' => false,
                    ];
                }
                continue;
            }

            if (($payload['status'] ?? null) !== 'ok') {
                $failed = true;
                $errorCode = $payload['error_code'] ?? null;
                $specificWarning = match ($errorCode) {
                    'INVALID_FINANCIAL_YEAR_DATE' => $payload['error_message'] ?? 'Choose a date inside the active financial year.',
                    'ENTITY_NOT_FOUND' => 'Target customer, invoice, or entity was not found in this company/branch.',
                    'AI_INPUT_VALIDATION_FAILED' => 'Query parameters were outside allowable limits.',
                    'AI_TOOL_LIMIT_EXCEEDED' => 'The tool limit for this request was reached.',
                    'AI_TOOL_FORBIDDEN' => 'Access denied: insufficient permissions to query this report or warehouse.',
                    'AI_PRINCIPAL_INACTIVE' => 'Authentication expired: user or company session is inactive.',
                    'AI_DOMAIN_EXECUTION_FAILURE' => 'Financial reporting service could not complete calculation for the requested date or parameters.',
                    default => 'An ERP tool could not complete its check.',
                };
                if (!empty($payload['warnings'])) {
                    array_push($warnings, ...$payload['warnings']);
                } else {
                    $warnings[] = $specificWarning;
                }
                continue;
            }

            $reconciled = $payload['reconciled'] ?? $payload['reconciliation']['is_reconciled'] ?? true;
            $unreconciled = $unreconciled || !$reconciled;
            if (($payload['row_count'] ?? null) === 0) {
                $noData = true;
                array_push($warnings, ...($payload['warnings'] ?? []));
                continue;
            }

            $facts[] = [
                'tool' => $payload['tool'],
                'as_of' => $payload['as_of'],
                'data' => $payload['data'],
                'reconciled' => $reconciled,
            ];
            $toolTitle = match ($payload['tool'] ?? '') {
                'inventory.stock_summary.v1' => 'Warehouse stock report',
                'receivables.outstanding.v1' => 'Customer receivables ageing',
                'receivables.invoices.v1' => 'Customer invoice breakdown',
                'receivables.invoice_allocations.v1' => 'Invoice payment allocations',
                'sales.summary.v1' => 'Sales & POS analytics',
                'payables.summary.v1' => 'Accounts payable ageing',
                'accounting.statements.v1' => 'Financial statements',
                'tax.gst_summary.v1' => 'GST tax breakdown',
                'copilot.help.v1' => 'Copilot capabilities catalog',
                'manufacturing.boms.v1' => 'Manufacturing Bill of Materials',
                'jobwork.status.v1' => 'Job work processing report',
                'orders.open.v1' => 'Open orders & fulfilment report',
                'documents.preview.v1' => 'Document preview',
                'knowledge.query.v1' => 'Company policy & terms',
                'purchase_order.create.v1' => 'Purchase order proposal',
                'workflow.clarification.v1' => 'Details required for proposal',
                default => 'Authoritative ERP report',
            };
            foreach ($payload['source_refs'] ?? [] as $href) {
                if (count($sources) < 20 && is_string($href) && preg_match('~^/[a-z0-9][^\\\\\x00-\x20]*$~iD', $href)) {
                    $sources[$href] = ['title' => $toolTitle, 'href' => $href];
                }
            }
            if (!empty($payload['warnings'])) {
                array_push($warnings, ...$payload['warnings']);
            }
        }

        $status = match (true) {
            $facts !== [] && $failed => 'partial',
            $facts !== [] && $unreconciled => 'unreconciled',
            $facts !== [] => 'verified',
            $failed => 'tool_error',
            $noData => 'no_data',
            default => 'unsupported',
        };

        return [
            'answer_status' => $status,
            'facts' => array_values(array_unique($facts, SORT_REGULAR)),
            'sources' => array_values($sources),
            'warnings' => array_values(array_unique($warnings))
        ];
    }

    private function storeTurn(AiPrincipal $principal, string $threadId, string $question, string $answer, AgentResponse $response, array $evidence): void
    {
        $started = request()->attributes->get('ai_turn_start');
        if (is_int($started)) {
            $skill = $evidence['skill'] ?? $evidence['workflow']['skill'] ?? [];
            $evidence['turn_metrics'] = [
                'run_id' => $principal->requestId,
                'release' => (string) config('erp_ai.release_tag'),
                'channel' => request()->attributes->get('ai_turn_channel'),
                'skill' => $skill['id'] ?? match ($evidence['interaction_type'] ?? null) {
                    'deterministic_erp' => 'exact-read',
                    'workflow_continuation' => 'workflow',
                    default => 'copilot',
                },
                'version' => $skill['version'] ?? 1,
                'latency_ms' => (int) ((hrtime(true) - $started) / 1000000),
                'verification_reason' => $evidence['verification']['reason_code'] ?? null,
            ];
        }
        $common = [
            'conversation_id' => $threadId,
            'agent' => 'erp_copilot',
            'attachments' => '[]',
            'steps' => '[]',
            'status' => 'completed',
            'created_at' => now(),
            'updated_at' => now(),
        ];
        DB::table('agent_conversation_messages')->insert([
            [
                ...$common,
                'id' => (string) Str::uuid7(),
                'participant_type' => 'user',
                'participant_id' => $principal->actorId,
                'role' => 'user',
                'content' => $question,
                'usage' => '[]',
                'meta' => '[]',
            ],
            [
                ...$common,
                'id' => (string) Str::uuid7(),
                'participant_type' => 'agent',
                'participant_id' => null,
                'role' => 'assistant',
                'content' => $answer,
                'usage' => json_encode($response->usage, JSON_THROW_ON_ERROR),
                'meta' => json_encode($evidence, JSON_THROW_ON_ERROR),
            ],
        ]);

        // Persist verified entities into ai_thread_entities for multi-turn grounding (AI-005)
        foreach ($evidence['facts'] ?? [] as $fact) {
            $tool = $fact['tool'] ?? '';
            $data = $fact['data'] ?? [];
            $asOf = $fact['as_of'] ?? null;

            if ($tool === 'receivables.outstanding.v1') {
                foreach ($data['top_customers'] ?? [] as $cust) {
                    if (!empty($cust['customer_id'])) {
                        DB::table('ai_thread_entities')->updateOrInsert(
                            [
                                'thread_id' => $threadId,
                                'company_id' => $principal->companyId,
                                'entity_type' => 'customer',
                                'entity_id' => $cust['customer_id'],
                            ],
                            [
                                'branch_id' => $principal->branchId,
                                'financial_year_id' => $principal->financialYearId,
                                'entity_name' => $cust['customer_name'] ?? null,
                                'as_of' => $asOf,
                                'metadata' => json_encode($cust, JSON_THROW_ON_ERROR),
                                'updated_at' => now(),
                                'created_at' => now(),
                            ]
                        );
                    }
                }
            } elseif ($tool === 'receivables.invoices.v1') {
                if (!empty($data['customer']['id'])) {
                    DB::table('ai_thread_entities')->updateOrInsert(
                        [
                            'thread_id' => $threadId,
                            'company_id' => $principal->companyId,
                            'entity_type' => 'customer',
                            'entity_id' => $data['customer']['id'],
                        ],
                        [
                            'branch_id' => $principal->branchId,
                            'financial_year_id' => $principal->financialYearId,
                            'entity_name' => $data['customer']['name'] ?? null,
                            'as_of' => $asOf,
                            'metadata' => json_encode($data['customer'], JSON_THROW_ON_ERROR),
                            'updated_at' => now(),
                            'created_at' => now(),
                        ]
                    );
                }
                foreach ($data['invoices'] ?? [] as $inv) {
                    if (!empty($inv['open_item_id'])) {
                        DB::table('ai_thread_entities')->updateOrInsert(
                            [
                                'thread_id' => $threadId,
                                'company_id' => $principal->companyId,
                                'entity_type' => 'invoice',
                                'entity_id' => $inv['open_item_id'],
                            ],
                            [
                                'branch_id' => $principal->branchId,
                                'financial_year_id' => $principal->financialYearId,
                                'entity_name' => $inv['invoice_number'] ?? null,
                                'as_of' => $asOf,
                                'metadata' => json_encode($inv, JSON_THROW_ON_ERROR),
                                'updated_at' => now(),
                                'created_at' => now(),
                            ]
                        );
                    }
                }
            } elseif ($tool === 'payables.summary.v1') {
                foreach ($data['top_suppliers'] ?? [] as $sup) {
                    if (!empty($sup['supplier_id'])) {
                        DB::table('ai_thread_entities')->updateOrInsert(
                            [
                                'thread_id' => $threadId,
                                'company_id' => $principal->companyId,
                                'entity_type' => 'supplier',
                                'entity_id' => $sup['supplier_id'],
                            ],
                            [
                                'branch_id' => $principal->branchId,
                                'financial_year_id' => $principal->financialYearId,
                                'entity_name' => $sup['name'] ?? null,
                                'as_of' => $asOf,
                                'metadata' => json_encode($sup, JSON_THROW_ON_ERROR),
                                'updated_at' => now(),
                                'created_at' => now(),
                            ]
                        );
                    }
                }
            }
        }
    }

    private function threadNotFound(): JsonResponse
    {
        return $this->error('AI_THREAD_NOT_FOUND', 'Thread not found in the active ERP context.', 404);
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['error_code' => $code, 'error_message' => $message], $status);
    }
}
