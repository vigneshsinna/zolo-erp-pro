<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Services\AiFeatureGate;
use App\Ai\Services\AiPrincipalFactory;
use App\Ai\Services\AnswerMemoryService;
use App\Http\Controllers\Controller;
use App\Services\Platform\CompanyContextResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Tenant-, branch-, and actor-scoped endpoint for viewing and forgetting
 * remembered AI answers across chats.
 */
final class AiMemoryController extends Controller
{
    public function __construct(
        private readonly CompanyContextResolver $contextResolver,
        private readonly AiPrincipalFactory $principalFactory,
        private readonly AiFeatureGate $featureGate,
        private readonly AnswerMemoryService $memory,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $principal = $this->principal($request);
        $scopeType = $request->query('scope_type');
        $items = $this->memory->allActive(
            $principal,
            is_string($scopeType) && $scopeType !== '' ? $scopeType : null,
            100,
        );

        return response()->json([
            'memories' => $items,
            'total' => count($items),
        ]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $principal = $this->principal($request);
        $forgotten = $this->memory->forget($principal, $id);

        if (!$forgotten) {
            return response()->json([
                'message' => 'Saved answer not found in the active company and branch.',
            ], 404);
        }

        return response()->json([
            'forgotten' => true,
            'id' => $id,
        ]);
    }

    private function principal(Request $request): AiPrincipal
    {
        $user = $request->user();
        abort_unless($user, 401);
        $context = $this->contextResolver->forActor(userId: (int) $user->id);
        abort_unless(
            app(\App\Services\Commercial\CommercialPermission::class)->allows('ai.use', $context, (int) $user->id),
            403,
            'Missing AI Copilot permission.'
        );
        abort_unless($this->featureGate->isEnabledForCompany($context->companyId), 403, 'AI Copilot is disabled.');

        return $this->principalFactory->createForUser(
            userId: (int) $user->id,
            companyId: $context->companyId,
            branchId: $context->branchId,
            financialYearId: $context->financialYearId,
        );
    }
}
