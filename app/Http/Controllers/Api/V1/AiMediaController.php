<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Multimodal\Exceptions\MultimodalException;
use App\Ai\Multimodal\Services\ExtractionRevisionService;
use App\Ai\Multimodal\Services\MediaExtractionService;
use App\Ai\Multimodal\Services\MediaIngestionService;
use App\Ai\Multimodal\Services\MediaProcessingTaskService;
use App\Ai\Multimodal\Services\NormalizedInputWorkflowBridge;
use App\Ai\Services\AiFeatureGate;
use App\Ai\Services\AiPrincipalFactory;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ai\UploadAiMediaRequest;
use App\Jobs\Ai\ExtractMediaJob;
use App\Models\AiMediaAsset;
use App\Models\AiMediaExtraction;
use App\Policies\AiMediaAssetPolicy;
use App\Services\Commercial\CommercialPermission;
use App\Services\Platform\CompanyContext;
use App\Services\Platform\CompanyContextResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Company- and actor-scoped controller for Phase 2.3 multimodal uploads,
 * private previews, perception extraction, revision edits, confirmation, and handoff.
 */
class AiMediaController extends Controller
{
    public function __construct(
        protected CompanyContextResolver $contextResolver,
        protected AiPrincipalFactory $principalFactory,
        protected AiFeatureGate $featureGate,
        protected CommercialPermission $permissions,
        protected AiMediaAssetPolicy $policy,
        protected MediaIngestionService $ingestionService,
        protected MediaExtractionService $extractionService,
        protected ExtractionRevisionService $revisionService,
        protected NormalizedInputWorkflowBridge $workflowBridge,
        protected MediaProcessingTaskService $taskService,
    ) {}

    public function store(UploadAiMediaRequest $request): JsonResponse
    {
        try {
            $principal = $this->resolveAuthorizedPrincipal($request);
            $idempotencyKey = $this->resolveIdempotencyKey($request);

            $alreadyExisted = $idempotencyKey !== null && AiMediaAsset::query()
                ->where('company_id', $principal->companyId)
                ->where('actor_id', $principal->actorId)
                ->where('idempotency_key', $idempotencyKey)
                ->whereNull('deleted_at_policy')
                ->where('expires_at', '>', now('UTC'))
                ->exists();

            $asset = $this->ingestionService->ingest(
                principal: $principal,
                file: $request->file('file'),
                declaredMime: $request->file('file')?->getClientMimeType(),
                originalName: $request->file('file')?->getClientOriginalName(),
                idempotencyKey: $idempotencyKey,
                threadId: $request->input('thread_id'),
                workflowTaskId: $request->input('workflow_task_id'),
            );

            $extraction = null;
            $async = filter_var($request->input('async', false), FILTER_VALIDATE_BOOLEAN);
            $extractNow = filter_var($request->input('extract_now', true), FILTER_VALIDATE_BOOLEAN);
            $prepareNow = filter_var($request->input('prepare_now', false), FILTER_VALIDATE_BOOLEAN);
            $companionText = $request->input('companion_text');
            $actionKey = $request->input('action_key');

            if ($async) {
                ExtractMediaJob::dispatch(
                    $principal->companyId,
                    $principal->actorId,
                    $principal->branchId,
                    $principal->financialYearId,
                    $asset->id,
                    $idempotencyKey,
                    $companionText,
                );
            } elseif ($prepareNow) {
                try {
                    $extraction = $this->extractionService->extract(
                        principal: $principal,
                        asset: $asset->fresh(),
                        idempotencyKey: $idempotencyKey,
                        companionText: $companionText,
                    );
                } catch (MultimodalException $me) {
                    $details = $me->details;
                    $details['media_id'] = $asset->id;
                    if (! isset($details['is_retryable'])) {
                        $details['is_retryable'] = true;
                    }
                    throw new MultimodalException($me->errorCode, $me->getMessage(), $me->httpStatus, $details);
                }

                if (config('erp_ai.conversation_enabled', false) && $asset->source_kind === 'audio') {
                    return $this->initialVoiceReview($principal, $asset, $extraction, $request->input('thread_id'), $alreadyExisted ? 200 : 201);
                }

                $result = $this->workflowBridge->handoff(
                    principal: $principal,
                    asset: $asset->fresh(),
                    extraction: $extraction->fresh(),
                    companionText: $companionText,
                    overrideActionKey: $actionKey,
                    threadId: $request->input('thread_id'),
                    allowTrustedPreparation: true,
                    resolutionMode: $request->input('resolution_mode'),
                );

                return response()->json([
                    'status' => $result['status'] ?? 'ok',
                    'idempotent_replay' => $alreadyExisted,
                    'media' => $this->presentAsset($asset->fresh()),
                    'extraction' => $this->presentExtraction($extraction->fresh()),
                    'action_key' => $result['action_key'] ?? null,
                    'decision' => $result['decision'] ?? null,
                    'task_id' => $result['task_id'] ?? ($result['task']['id'] ?? null),
                    'proposal' => $result['proposal'] ?? null,
                    'task' => $result['task'] ?? null,
                    'clarification' => $result['clarification'] ?? null,
                    'normalized_input' => $result['normalized_input'] ?? null,
                    'message' => $result['message'] ?? null,
                ], $alreadyExisted ? 200 : 201);
            } elseif ($extractNow) {
                try {
                    $extraction = $this->extractionService->extract(
                        principal: $principal,
                        asset: $asset->fresh(),
                        idempotencyKey: $idempotencyKey,
                        companionText: $companionText,
                    );
                } catch (MultimodalException $me) {
                    $details = $me->details;
                    $details['media_id'] = $asset->id;
                    if (! isset($details['is_retryable'])) {
                        $details['is_retryable'] = true;
                    }
                    throw new MultimodalException($me->errorCode, $me->getMessage(), $me->httpStatus, $details);
                }
            } else {
                $extraction = $asset->latestExtraction;
            }

            return response()->json([
                'status' => 'ok',
                'idempotent_replay' => $alreadyExisted,
                'media' => $this->presentAsset($asset->fresh()),
                'extraction' => $extraction ? $this->presentExtraction($extraction) : null,
            ], $alreadyExisted ? 200 : 201);
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    public function show(Request $request, string $id): JsonResponse
    {
        try {
            $principal = $this->resolveAuthorizedPrincipal($request);
            $asset = $this->loadOwnedAsset($principal, $id);
            $extraction = $asset->latestExtraction;

            return response()->json([
                'status' => 'ok',
                'media' => $this->presentAsset($asset),
                'extraction' => $extraction ? $this->presentExtraction($extraction) : null,
            ]);
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    public function preview(Request $request, string $id): StreamedResponse|JsonResponse
    {
        try {
            $principal = $this->resolveAuthorizedPrincipal($request);
            $asset = $this->loadOwnedAsset($principal, $id);
            if ($asset->isExpired()) {
                throw MultimodalException::mediaExpired();
            }

            $page = max(1, (int) $request->query('page', 1));
            $disk = Storage::disk($asset->private_disk);
            $targetKey = $asset->private_key;
            $mime = $asset->canonical_mime;

            foreach ((array) $asset->derivatives_json as $deriv) {
                if ((int) ($deriv['page'] ?? 1) === $page && ! empty($deriv['key'])) {
                    $targetKey = (string) $deriv['key'];
                    $mime = (string) ($deriv['mime'] ?? $mime);
                    break;
                }
            }

            if ($targetKey === '' || ! $disk->exists($targetKey)) {
                throw MultimodalException::mediaNotFound('Preview derivative was not found.');
            }

            return response()->stream(
                function () use ($disk, $targetKey): void {
                    $stream = $disk->readStream($targetKey);
                    if (is_resource($stream)) {
                        fpassthru($stream);
                        fclose($stream);
                    }
                },
                200,
                [
                    'Content-Type' => $mime,
                    'Cache-Control' => 'private, no-store, max-age=0',
                    'X-Content-Type-Options' => 'nosniff',
                    'Content-Disposition' => 'inline; filename="' . ($asset->original_file_name_sanitized ?: 'media') . '"',
                ]
            );
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    public function extract(Request $request, string $id): JsonResponse
    {
        try {
            $principal = $this->resolveAuthorizedPrincipal($request);
            $asset = $this->loadOwnedAsset($principal, $id);

            $validated = $request->validate([
                'force' => ['nullable', 'boolean'],
                'companion_text' => ['nullable', 'string', 'max:2000'],
            ]);

            $extraction = $this->extractionService->extract(
                principal: $principal,
                asset: $asset,
                idempotencyKey: $this->resolveIdempotencyKey($request),
                forceReextract: (bool) ($validated['force'] ?? false),
                companionText: $validated['companion_text'] ?? null,
            );

            return response()->json([
                'status' => 'ok',
                'media' => $this->presentAsset($asset->fresh()),
                'extraction' => $this->presentExtraction($extraction),
            ]);
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    public function extraction(Request $request, string $id): JsonResponse
    {
        try {
            $principal = $this->resolveAuthorizedPrincipal($request);
            $asset = $this->loadOwnedAsset($principal, $id);
            $extraction = $asset->latestExtraction;

            if ($extraction === null) {
                throw MultimodalException::mediaNotFound('No extraction exists yet for this media upload.');
            }

            return response()->json([
                'status' => 'ok',
                'media' => $this->presentAsset($asset),
                'extraction' => $this->presentExtraction($extraction),
            ]);
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    public function updateExtraction(Request $request, string $id): JsonResponse
    {
        try {
            $principal = $this->resolveAuthorizedPrincipal($request);
            $asset = $this->loadOwnedAsset($principal, $id);

            $validated = $request->validate([
                'expected_revision' => ['required', 'integer', 'min:1'],
                'document_type' => ['nullable', 'string', 'max:40'],
                'document_kind' => ['nullable', 'string', 'max:40'],
                'supplier_name' => ['nullable', 'string', 'max:180'],
                'supplier_gstin' => ['nullable', 'string', 'max:20'],
                'supplier_phone' => ['nullable', 'string', 'max:32'],
                'buyer_name' => ['nullable', 'string', 'max:180'],
                'buyer_gstin' => ['nullable', 'string', 'max:20'],
                'invoice_number' => ['nullable', 'string', 'max:80'],
                'invoice_date' => ['nullable', 'string', 'max:32'],
                'currency' => ['nullable', 'string', 'max:10'],
                'place_of_supply' => ['nullable', 'string', 'max:80'],
                'subtotal' => ['nullable'],
                'tax_amount' => ['nullable'],
                'discount_amount' => ['nullable'],
                'total_amount' => ['nullable'],
                'transcript_text' => ['nullable', 'string', 'max:4000'],
                'intent_guess' => ['nullable', 'string', 'max:60'],
                'party_name' => ['nullable', 'string', 'max:180'],
                'warehouse_name' => ['nullable', 'string', 'max:120'],
                'expected_date' => ['nullable', 'string', 'max:32'],
                'notes' => ['nullable', 'string', 'max:500'],
                'companion_text' => ['nullable', 'string', 'max:2000'],
                'lines_patch' => ['nullable', 'array', 'max:100'],
                'items_patch' => ['nullable', 'array', 'max:100'],
                'remove_client_line_ids' => ['nullable', 'array', 'max:100'],
                'add_lines' => ['nullable', 'array', 'max:50'],
            ]);

            $expectedRevision = (int) $validated['expected_revision'];
            unset($validated['expected_revision']);

            $updated = $this->revisionService->patchExtraction(
                principal: $principal,
                asset: $asset,
                expectedRevision: $expectedRevision,
                patch: $validated,
                markConfirmed: false,
            );

            return response()->json([
                'status' => 'ok',
                'media' => $this->presentAsset($asset->fresh()),
                'extraction' => $this->presentExtraction($updated),
            ]);
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    public function confirm(Request $request, string $id): JsonResponse
    {
        try {
            $principal = $this->resolveAuthorizedPrincipal($request);
            $asset = $this->loadOwnedAsset($principal, $id);

            $validated = $request->validate([
                'expected_revision' => ['nullable', 'integer', 'min:1'],
                'companion_text' => ['nullable', 'string', 'max:2000'],
                'document_type' => ['nullable', 'string', 'max:40'],
                'document_kind' => ['nullable', 'string', 'max:40'],
                'supplier_name' => ['nullable', 'string', 'max:180'],
                'supplier_gstin' => ['nullable', 'string', 'max:20'],
                'buyer_name' => ['nullable', 'string', 'max:180'],
                'buyer_gstin' => ['nullable', 'string', 'max:20'],
                'invoice_number' => ['nullable', 'string', 'max:80'],
                'invoice_date' => ['nullable', 'string', 'max:32'],
                'transcript_text' => ['nullable', 'string', 'max:4000'],
                'intent_guess' => ['nullable', 'string', 'max:60'],
                'party_name' => ['nullable', 'string', 'max:180'],
                'warehouse_name' => ['nullable', 'string', 'max:120'],
                'lines_patch' => ['nullable', 'array', 'max:100'],
                'items_patch' => ['nullable', 'array', 'max:100'],
                'remove_client_line_ids' => ['nullable', 'array', 'max:100'],
                'add_lines' => ['nullable', 'array', 'max:50'],
            ]);

            $latest = $asset->latestExtraction;
            if ($latest === null) {
                throw MultimodalException::mediaNotFound('No extraction exists to confirm.');
            }

            $expected = isset($validated['expected_revision']) ? (int) $validated['expected_revision'] : (int) $latest->revision;
            unset($validated['expected_revision']);

            $confirmed = $this->revisionService->patchExtraction(
                principal: $principal,
                asset: $asset,
                expectedRevision: $expected,
                patch: $validated,
                markConfirmed: true,
            );

            return response()->json([
                'status' => 'ok',
                'media' => $this->presentAsset($asset->fresh()),
                'extraction' => $this->presentExtraction($confirmed),
            ]);
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    public function handoff(Request $request, string $id): JsonResponse
    {
        try {
            $principal = $this->resolveAuthorizedPrincipal($request);
            $asset = $this->loadOwnedAsset($principal, $id);
            $extraction = $asset->latestExtraction;
            if ($extraction === null) {
                throw MultimodalException::mediaNotFound('Extract media before handing off to an ERP workflow.');
            }

            $validated = $request->validate([
                'companion_text' => ['nullable', 'string', 'max:2000'],
                'action_key' => ['nullable', 'string', 'max:80'],
                'thread_id' => ['nullable', 'uuid'],
                'companion_media_id' => ['nullable', 'uuid'],
                'resolution_mode' => ['nullable', 'string', 'in:record_purchase_instead,record_sales_instead,use_as_resale_reference,review_source,start_new_task,resume_active_task,confirm_intent'],
            ]);

            $companionAsset = null;
            $companionExtraction = null;
            if (! empty($validated['companion_media_id'])) {
                $companionAsset = $this->loadOwnedAsset($principal, (string) $validated['companion_media_id']);
                $companionExtraction = $companionAsset->latestExtraction;
                if ($companionExtraction === null || ! $companionExtraction->isConfirmed()) {
                    throw MultimodalException::extractionFailed(
                        'EXTRACTION_CONFIRMATION_REQUIRED',
                        'Companion media extraction must be confirmed before cross-modal handoff.'
                    );
                }
            }

            $result = $this->workflowBridge->handoff(
                principal: $principal,
                asset: $asset,
                extraction: $extraction,
                companionText: $validated['companion_text'] ?? null,
                overrideActionKey: $validated['action_key'] ?? null,
                threadId: $validated['thread_id'] ?? null,
                companionAsset: $companionAsset,
                companionExtraction: $companionExtraction,
                resolutionMode: $validated['resolution_mode'] ?? null,
            );

            return response()->json($result);
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    public function prepare(Request $request): JsonResponse
    {
        if ((bool) config('ai_multimodal.async.enabled', false)) {
            return $this->createProcessingTask($request);
        }

        try {
            $principal = $this->resolveAuthorizedPrincipal($request);
            $idempotencyKey = $this->resolveIdempotencyKey($request);
            $companionText = $request->input('companion_text');
            $actionKey = $request->input('action_key');
            $threadId = $request->input('thread_id');

            $voiceReplyTask = null;
            if (config('erp_ai.conversation_enabled', false) && $request->filled('workflow_task_id')) {
                $voiceInput = $request->validate(['thread_id' => 'required|uuid', 'workflow_task_id' => 'required|uuid', 'expected_task_revision' => 'required|integer|min:1']);
                $voiceReplyTask = app(\App\Ai\Conversation\VoiceWorkflowReply::class)->assertTask($principal, $voiceInput['thread_id'], $voiceInput['workflow_task_id']);
                if ((int) $voiceReplyTask['revision'] !== (int) $voiceInput['expected_task_revision']) {
                    throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException('Draft changed. Review the current draft before recording a reply.');
                }
            }

            $asset = null;
            if ($request->hasFile('file')) {
                $asset = $this->ingestionService->ingest(
                    principal: $principal,
                    file: $request->file('file'),
                    declaredMime: $request->file('file')?->getClientMimeType(),
                    originalName: $request->file('file')?->getClientOriginalName(),
                    idempotencyKey: $idempotencyKey,
                    threadId: $threadId,
                    workflowTaskId: $request->input('workflow_task_id'),
                );
            } elseif ($request->filled('media_id')) {
                $asset = $this->loadOwnedAsset($principal, (string) $request->input('media_id'));
            } else {
                throw MultimodalException::mediaNotFound('Provide either an uploaded file or a valid media_id to prepare.');
            }

            $extraction = $asset->latestExtraction;
            if ($extraction === null || filter_var($request->input('force', false), FILTER_VALIDATE_BOOLEAN)) {
                $extraction = $this->extractionService->extract(
                    principal: $principal,
                    asset: $asset->fresh(),
                    idempotencyKey: $idempotencyKey,
                    companionText: $companionText,
                );
            }

            if ($voiceReplyTask !== null) {
                if ($voiceReplyTask['action_key'] === \App\Ai\Conversation\SupplierSetupConversation::KEY && $asset->source_kind !== 'audio') {
                    if ($asset->thread_id !== $threadId || $asset->workflow_task_id !== $voiceReplyTask['id']
                        || !app(\App\Policies\AiMediaAssetPolicy::class)->canStageWriteAction($principal, $asset)) {
                        throw new \Illuminate\Auth\Access\AuthorizationException('Photo does not belong to the supplier draft.');
                    }
                    return response()->json(['status' => 'supplier_photo_review_ready', 'task_id' => $voiceReplyTask['id'],
                        'task_revision' => (int) $voiceReplyTask['revision'], 'thread_id' => $threadId,
                        'media' => $this->presentAsset($asset->fresh()), 'extraction' => $this->presentExtraction($extraction->fresh())]);
                }
                app(\App\Ai\Conversation\VoiceWorkflowReply::class)->assertAsset($principal, $asset, (string) $threadId, $voiceReplyTask['id']);
                return response()->json(['status' => 'voice_reply_ready', 'task_id' => $voiceReplyTask['id'], 'task_revision' => (int) $voiceReplyTask['revision'],
                    'thread_id' => $threadId, 'media' => $this->presentAsset($asset->fresh()), 'extraction' => $this->presentExtraction($extraction->fresh()),
                    'message' => 'Review and confirm the transcript, then send it as an answer to this draft.']);
            }

            if (config('erp_ai.conversation_enabled', false) && $asset->source_kind === 'audio') {
                return $this->initialVoiceReview($principal, $asset, $extraction, $threadId);
            }

            // Orchestrate automatic preparation into workflow proposal
            $result = $this->workflowBridge->handoff(
                principal: $principal,
                asset: $asset->fresh(),
                extraction: $extraction->fresh(),
                companionText: $companionText,
                overrideActionKey: $actionKey,
                threadId: $threadId,
                allowTrustedPreparation: true,
                resolutionMode: $request->input('resolution_mode'),
            );

            return response()->json(array_merge($result, [
                'status' => $result['status'] ?? 'ok',
                'media' => $result['media'] ?? $this->presentAsset($asset->fresh()),
                'extraction' => $result['extraction'] ?? $this->presentExtraction($extraction->fresh()),
                'action_key' => $result['action_key'] ?? null,
                'decision' => $result['decision'] ?? null,
                'task_id' => $result['task_id'] ?? ($result['task']['id'] ?? null),
                'proposal' => $result['proposal'] ?? null,
                'task' => $result['task'] ?? null,
                'clarification' => $result['clarification'] ?? null,
                'normalized_input' => $result['normalized_input'] ?? null,
                'message' => $result['message'] ?? null,
            ]), 200);
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    /**
     * First-turn audio is reviewed as a conversation, never staged as a bill,
     * PO or other ERP action just because a model supplied an intent guess.
     */
    private function initialVoiceReview(
        AiPrincipal $principal,
        AiMediaAsset $asset,
        AiMediaExtraction $extraction,
        mixed $threadId,
        int $status = 200,
    ): JsonResponse {
        if (! is_string($threadId) || ! \Illuminate\Support\Str::isUuid($threadId)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'thread_id' => 'An owned conversation thread is required for a voice instruction.',
            ]);
        }
        app(\App\Ai\Conversation\VoiceWorkflowReply::class)
            ->assertInitialAsset($principal, $asset, $threadId);

        $transcript = (string) ($extraction->extracted_json['transcript_text'] ?? '');
        $intent = app(\App\Ai\Conversation\VoiceIntentResolver::class)->resolve($transcript);

        return response()->json([
            'status' => 'voice_intent_review_ready',
            'thread_id' => $threadId,
            'media' => $this->presentAsset($asset->fresh()),
            'extraction' => $this->presentExtraction($extraction->fresh()),
            'intent_key' => $intent,
            'message' => $intent === 'purchase_order.create.v1'
                ? 'Review and confirm the transcription to start a Purchase Order conversation.'
                : 'Review the transcription and specify the intended transaction. Nothing was staged.',
        ], $status);
    }

    public function prepareExisting(Request $request, string $id): JsonResponse
    {
        $request->merge(['media_id' => $id]);

        return $this->prepare($request);
    }

    public function createProcessingTask(Request $request): JsonResponse
    {
        try {
            foreach (['url', 'media_url', 'remote_url', 'file_url', 'source_url'] as $forbiddenKey) {
                if ($request->filled($forbiddenKey)) {
                    throw MultimodalException::remoteUrlForbidden();
                }
            }

            $principal = $this->resolveAuthorizedPrincipal($request);

            $maxKb = max(
                (int) ceil(((int) config('ai_multimodal.max_pdf_bytes', 20_971_520)) / 1024),
                (int) ceil(((int) config('ai_multimodal.max_audio_bytes', 20_971_520)) / 1024),
            );

            $validated = $request->validate([
                'file' => ['nullable', 'required_without:media_id', 'file', "max:{$maxKb}"],
                'media_id' => ['nullable', 'required_without:file', 'uuid'],
                'thread_id' => ['nullable', 'uuid'],
                'workflow_task_id' => ['nullable', 'uuid'],
                'expected_task_revision' => ['nullable', 'integer', 'min:1'],
                'companion_text' => ['nullable', 'string', 'max:2000'],
                'action_key' => ['nullable', 'string', 'max:80'],
                'resolution_mode' => ['nullable', 'string', 'in:record_purchase_instead,record_sales_instead,use_as_resale_reference,review_source,start_new_task,resume_active_task,confirm_intent'],
                'client_request_id' => ['nullable', 'string', 'max:120'],
                'idempotency_key' => ['nullable', 'string', 'max:120'],
                'force' => ['nullable', 'boolean'],
            ]);

            $clientRequestId = $validated['client_request_id']
                ?? $this->resolveIdempotencyKey($request);

            $admitted = $this->taskService->admit(
                principal: $principal,
                file: $request->file('file'),
                mediaId: $validated['media_id'] ?? null,
                params: array_merge($validated, ['client_request_id' => $clientRequestId]),
            );

            $task = $admitted['task'];
            $replayed = $admitted['replayed'];
            $snapshot = $this->taskService->presentSnapshot($principal, $task);
            $snapshot['idempotent_replay'] = $replayed;

            $status = ($replayed && $task->isTerminal()) ? 200 : 202;

            return response()->json($snapshot, $status);
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    /** Explicit catalogue UI only. This operation is never exposed as a model tool. */
    public function stockFamilyRules(Request $request): JsonResponse
    {
        try {
            $actor = $this->resolveAuthorizedPrincipal($request);
            $ctx = $this->contextResolver->forActor(userId: $actor->actorId);
            $this->permissions->assert('products-edit', $ctx, $actor->actorId);
            abort_unless(config('ai_business_knowledge.opticals_enabled')
                && app(\App\Ai\Knowledge\IndustryContextResolver::class)->isOptical($ctx)
                && !$this->featureGate->isReadOnly($ctx->companyId), 403, 'Optical catalogue editing is disabled.');
            $this->contextResolver->assertWriteAllowed($ctx, $actor->actorId);
            $correction = in_array($request->input('action'), ['correction_preview', 'correction_confirm'], true);
            $input = $request->validate($correction ? [
                'action' => 'required|in:correction_preview,correction_confirm',
                'pattern' => 'required|string|max:40',
                'skip' => 'sometimes|prohibited_unless:action,correction_confirm|array|max:10000',
                'family' => 'prohibited', 'scope' => 'prohibited', 'choices' => 'prohibited', 'rows' => 'prohibited',
                'digest' => 'required_if:action,correction_confirm|prohibited_unless:action,correction_confirm|string|size:64',
                'confirmed' => 'required_if:action,correction_confirm|prohibited_unless:action,correction_confirm|accepted_if:action,correction_confirm',
            ] : [
                'action' => 'required|in:list,preview,confirm',
                'family' => 'required_unless:action,list|prohibited_if:action,list|string|size:64',
                'scope' => 'required_unless:action,list|prohibited_if:action,list|string|size:64',
                'choices' => 'required_unless:action,list|prohibited_if:action,list|array|max:4',
                'choices.*' => 'required|string|max:2',
                'digest' => 'required_if:action,confirm|prohibited_unless:action,confirm|string|size:64',
                'confirmed' => 'required_if:action,confirm|prohibited_unless:action,confirm|accepted_if:action,confirm',
            ]);
            $skill = app(config('ai_runtime_skills.industry_modules.optical.product_skill'));
            return response()->json($skill->review($ctx, $actor->actorId, $input));
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    public function batchTurn(Request $request, string $taskId): JsonResponse
    {
        try {
            $actor = $this->resolveAuthorizedPrincipal($request);
            $input = $request->validate([
                'answer' => 'nullable|string|max:500',
                'revision' => 'required_with:answer,command,customer_answers,instruction|integer|min:1',
                'instruction' => 'sometimes|required|string|max:1000|prohibits:answer,command,customer_answers,voice_confirmation,value',
                'customer_key' => 'sometimes|string|max:160',
                'customer_answers' => 'sometimes|array|list|min:1|max:50|prohibits:answer,command,voice_confirmation',
                'customer_answers.*' => 'array:key,fields,defer',
                'customer_answers.*.key' => 'required|string|distinct:strict|max:160',
                'customer_answers.*.defer' => 'required|boolean',
                'customer_answers.*.fields' => 'sometimes|array',
                'command' => 'sometimes|in:cancel,resume,correct,update_master,revise,forget_memory|prohibits:answer',
                'memory_id' => 'required_if:command,forget_memory|uuid',
                'history_index' => 'required_if:command,revise|integer|min:0',
                'row_key' => 'required_if:command,correct|string|max:32',
                'field' => 'required_if:command,correct|string|max:64',
                'value' => 'nullable|string|max:250',
                'dependency_key' => 'required_if:command,update_master|string|max:120',
                'fields' => 'required_if:command,update_master|array',
                'fields.name' => 'sometimes|nullable|string|max:255',
                'fields.company_name' => 'sometimes|nullable|string|max:255',
                'fields.type' => 'sometimes|nullable|string|max:50',
                'fields.phone_number' => 'sometimes|nullable|string|max:50',
                'fields.wa_number' => 'sometimes|nullable|string|max:50',
                'fields.email' => 'sometimes|nullable|email|max:100',
                'fields.tax_no' => 'sometimes|nullable|string|max:50',
                'fields.gst_registration_type' => 'sometimes|nullable|in:registered,unregistered',
                'fields.customer_group_id' => 'sometimes|nullable|integer|min:1',
                'fields.address' => 'sometimes|nullable|string|max:255',
                'fields.city' => 'sometimes|nullable|string|max:100',
                'fields.state' => 'sometimes|nullable|string|max:100',
                'fields.postal_code' => 'sometimes|nullable|string|max:30',
                'fields.country' => 'sometimes|nullable|string|max:100',
                'fields.credit_limit' => 'sometimes|nullable|numeric|min:0',
                'fields.credit_days' => 'sometimes|nullable|integer|min:0|max:3650',
                'fields.search_alias' => 'sometimes|nullable|string|max:100',
                'question_id' => 'required_with:answer,customer_answers,instruction|string|size:64',
                'voice_confirmation' => 'sometimes|array',
                'voice_confirmation.media_id' => 'required_with:voice_confirmation|uuid',
                'voice_confirmation.extraction_id' => 'required_with:voice_confirmation|uuid',
            ]);
            if ($request->has('voice_confirmation')) {
                $request->validate([
                    'voice_confirmation.transcript_confirmed' => 'required|accepted',
                ]);
            }
            return response()->json(app(\App\Ai\Conversation\BatchConversation::class)->turn($actor, $taskId, $input));
        } catch (MultimodalException $e) {
            return $this->handleException($e);
        }
    }

    public function revokeRegisterAlias(Request $request, int $matchId): JsonResponse
    {
        try {
            $actor = $this->resolveAuthorizedPrincipal($request);
            $context = app(\App\Ai\Services\ActionSecurity::class)->context($actor);
            $perm = app(\App\Services\Commercial\CommercialPermission::class);
            if (! $perm->allows('ai.action.approve', $context, $actor->actorId)
                && ! $perm->allows('customers-edit', $context, $actor->actorId)) {
                return response()->json(['message' => 'Permission required to revoke a learned register alias.'], 403);
            }
            $input = $request->validate([
                'reason' => 'required|string|max:200',
            ]);
            $revoked = app(\App\Services\Optical\OpticalRegisterRules::class)
                ->revokeAlias($context, $matchId, $actor->actorId, trim($input['reason']));
            if (! $revoked) {
                return response()->json(['message' => 'Alias record not found or already revoked.'], 404);
            }

            return response()->json(['revoked' => true, 'match_id' => $matchId]);
        } catch (MultimodalException $e) {
            return $this->handleException($e);
        }
    }

    public function opticalOrder(Request $request, string $taskId, int $index): JsonResponse
    {
        try {
            $principal = $this->resolveAuthorizedPrincipal($request);
            return response()->json(app(\App\Ai\Multimodal\Services\OpticalRegisterSales::class)
                ->review($principal, $taskId, $index, $request->all()));
        } catch (MultimodalException $e) {
            return $this->handleException($e);
        }
    }

    public function showProcessingTask(Request $request, string $taskId): JsonResponse
    {
        try {
            $principal = $this->resolveAuthorizedPrincipal($request);
            $task = $this->taskService->findOwnedTask($principal, $taskId);
            $etag = $this->taskService->computeSnapshotEtag($principal, $task);

            if ($request->header('If-None-Match') === $etag) {
                return response()->json(null, 304, ['ETag' => $etag]);
            }

            return response()
                ->json($this->taskService->presentSnapshot($principal, $task))
                ->header('ETag', $etag);
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    public function listProcessingTasks(Request $request): JsonResponse
    {
        try {
            $principal = $this->resolveAuthorizedPrincipal($request);
            $validated = $request->validate([
                'thread_id' => ['nullable', 'uuid'],
                'client_request_id' => ['nullable', 'string', 'max:120'],
                'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            ]);

            $tasks = $this->taskService->listForScope(
                principal: $principal,
                threadId: $validated['thread_id'] ?? null,
                clientRequestId: $validated['client_request_id'] ?? null,
                limit: (int) ($validated['limit'] ?? 20),
            );

            return response()->json([
                'tasks' => $tasks->map(fn ($task) => $this->taskService->presentSnapshot($principal, $task))->values(),
            ]);
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    public function retryProcessingTask(Request $request, string $taskId): JsonResponse
    {
        try {
            $principal = $this->resolveAuthorizedPrincipal($request);
            $validated = $request->validate([
                'expected_state_version' => ['required', 'integer', 'min:1'],
                'operation_key' => ['nullable', 'string', 'max:120'],
                'force_reextract' => ['nullable', 'boolean'],
            ]);

            $operationKey = $validated['operation_key']
                ?? $this->resolveIdempotencyKey($request)
                ?? (string) \Illuminate\Support\Str::uuid();

            $task = $this->taskService->retryTask(
                principal: $principal,
                taskId: $taskId,
                expectedVersion: (int) $validated['expected_state_version'],
                operationKey: $operationKey,
                forceReextract: (bool) ($validated['force_reextract'] ?? false),
            );

            return response()->json($this->taskService->presentSnapshot($principal, $task), 202);
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    public function cancelProcessingTask(Request $request, string $taskId): JsonResponse
    {
        try {
            $principal = $this->resolveAuthorizedPrincipal($request);
            $validated = $request->validate([
                'expected_state_version' => ['required', 'integer', 'min:1'],
            ]);

            $task = $this->taskService->requestCancel(
                principal: $principal,
                taskId: $taskId,
                expectedVersion: (int) $validated['expected_state_version'],
            );

            return response()->json($this->taskService->presentSnapshot($principal, $task));
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        try {
            $principal = $this->resolveAuthorizedPrincipal($request);
            $asset = $this->loadOwnedAsset($principal, $id);

            $disk = Storage::disk($asset->private_disk);
            if ($asset->private_key !== '' && $disk->exists($asset->private_key)) {
                $disk->delete($asset->private_key);
            }
            foreach ((array) $asset->derivatives_json as $deriv) {
                $key = $deriv['key'] ?? null;
                if (is_string($key) && $key !== '' && $disk->exists($key)) {
                    $disk->delete($key);
                }
            }

            $asset->update([
                'state' => 'purged',
                'deleted_at_policy' => now('UTC'),
            ]);

            return response()->json([
                'status' => 'purged',
                'media_id' => $asset->id,
            ]);
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    private function resolveAuthorizedPrincipal(Request $request): AiPrincipal
    {
        $user = $request->user();
        $context = $this->contextResolver->forActor(userId: $user->id);

        if (! $this->permissions->allows('ai.use', $context, $user->id)) {
            throw MultimodalException::permissionDenied();
        }

        if (! $this->featureGate->isMultimodalEnabledForCompany($context->companyId)) {
            throw MultimodalException::featureDisabled();
        }

        return $this->principalFactory->createForUser(
            userId: $user->id,
            companyId: $context->companyId,
            branchId: $context->branchId,
            financialYearId: $context->financialYearId,
        );
    }

    private function loadOwnedAsset(AiPrincipal $principal, string $id): AiMediaAsset
    {
        /** @var AiMediaAsset|null $asset */
        $asset = AiMediaAsset::query()
            ->where('id', $id)
            ->first();

        if ($asset === null) {
            throw MultimodalException::mediaNotFound();
        }

        if (! $this->policy->canAccessPrincipal($principal, $asset)) {
            throw MultimodalException::crossTenantForbidden();
        }

        if ($asset->isPurged()) {
            throw MultimodalException::mediaNotFound();
        }

        return $asset;
    }

    private function resolveIdempotencyKey(Request $request): ?string
    {
        $key = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        if (! is_string($key) || trim($key) === '') {
            return null;
        }

        return substr(trim($key), 0, 120);
    }

    /**
     * @return array<string, mixed>
     */
    private function presentAsset(AiMediaAsset $asset): array
    {
        $pages = [];
        foreach ((array) $asset->derivatives_json as $idx => $deriv) {
            $pageNum = (int) ($deriv['page'] ?? ($idx + 1));
            $pages[] = [
                'page' => $pageNum,
                'mime' => $deriv['mime'] ?? $asset->canonical_mime,
                'width' => $deriv['width'] ?? null,
                'height' => $deriv['height'] ?? null,
                'preview_url' => route('ai.media.preview', ['id' => $asset->id, 'page' => $pageNum], false),
            ];
        }

        return [
            'id' => $asset->id,
            'source_kind' => $asset->source_kind,
            'file_name' => $asset->original_file_name_sanitized,
            'canonical_mime' => $asset->canonical_mime,
            'size_bytes' => (int) $asset->size_bytes,
            'sha256' => $asset->sha256,
            'page_count' => $asset->page_count,
            'duration_seconds' => $asset->duration_seconds,
            'state' => $asset->state,
            'last_error_code' => $asset->last_error_code,
            'expires_at' => $asset->expires_at?->toIso8601String(),
            'workflow_task_id' => $asset->workflow_task_id,
            'preview_url' => route('ai.media.preview', ['id' => $asset->id], false),
            'pages' => $pages,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentExtraction(AiMediaExtraction $extraction): array
    {
        return [
            'id' => $extraction->id,
            'media_id' => $extraction->media_id,
            'revision' => (int) $extraction->revision,
            'model_provider' => $extraction->model_provider,
            'model_key' => $extraction->model_key,
            'prompt_version' => $extraction->prompt_version,
            'schema_version' => $extraction->extraction_schema_version,
            'confirmation_status' => $extraction->confirmation_status,
            'confirmed_at' => $extraction->confirmed_at?->toIso8601String(),
            'extracted' => $extraction->extracted_json,
            'normalized_input' => $extraction->normalized_input_json,
            'source_evidence' => $extraction->source_evidence_json,
        ];
    }

    private function handleException(Throwable $e): JsonResponse
    {
        $correlationId = (string) \Illuminate\Support\Str::uuid();

        if ($e instanceof MultimodalException) {
            return response()->json([
                'error_code' => $e->errorCode,
                'error_message' => $e->getMessage(),
                'correlation_id' => $correlationId,
                'details' => $e->details,
            ], $e->httpStatus);
        }

        if ($e instanceof HttpExceptionInterface) {
            return response()->json([
                'error_code' => $e->getStatusCode() === 429 ? 'AI_QUOTA_EXCEEDED' : ($e->getStatusCode() === 409 ? 'CONFLICT' : 'MULTIMODAL_HTTP_ERROR'),
                'error_message' => $e->getMessage() ?: 'Request could not be completed.',
                'correlation_id' => $correlationId,
            ], $e->getStatusCode());
        }

        if ($e instanceof \Illuminate\Validation\ValidationException) {
            return response()->json([
                'error_code' => 'VALIDATION_ERROR',
                'error_message' => $e->getMessage(),
                'correlation_id' => $correlationId,
                'errors' => $e->errors(),
            ], 422);
        }

        if ($e instanceof \Illuminate\Auth\Access\AuthorizationException) {
            return response()->json([
                'error_code' => 'PERMISSION_DENIED',
                'error_message' => $e->getMessage() ?: 'Not authorized.',
                'correlation_id' => $correlationId,
            ], 403);
        }

        \Illuminate\Support\Facades\Log::warning('Multimodal request failed safely', [
            'correlation_id' => $correlationId,
            'exception_type' => $e::class,
        ]);

        return response()->json([
            'error_code' => 'MULTIMODAL_INTERNAL_ERROR',
            'error_message' => 'Media processing could not be completed safely.',
            'correlation_id' => $correlationId,
        ], 500);
    }
}

