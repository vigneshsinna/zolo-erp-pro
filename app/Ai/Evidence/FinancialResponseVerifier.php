<?php

declare(strict_types=1);

namespace App\Ai\Evidence;

use App\Ai\Services\VerifiedSummaryBuilder;

/**
 * Deterministic verifier that validates model output against authoritative ERP facts
 * before any response reaches REST, SSE, history persistence, or replay.
 * An unrestricted narrative or a second model can never certify a financial claim.
 */
final class FinancialResponseVerifier
{
    private const NUMBER_WORD_PATTERN = '/\b(?:zero|one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|thirteen|fourteen|fifteen|sixteen|seventeen|eighteen|nineteen|twenty|thirty|forty|fifty|sixty|seventy|eighty|ninety|hundred|thousand|lakh|lakhs|crore|crores|million|billion)\b/i';
    private const CURRENCY_PATTERN = '/(?:₹|\bINR\b|\bRs\.?\b|\bUSD\b|\$|€|£)/iu';
    private const FINANCIAL_CLAIM_PATTERN = '/\b(?:owes?|outstanding|receivables?|payables?|balance|total\s+sales|net\s+sales|gross\s+sales|revenue|profit|loss|tax|gst|liability|stock\s+value|dues|invoices?|settled|paid)\b/i';
    private const RECONCILED_CLAIM_PATTERN = '/\b(?:fully\s+reconciled|no\s+variance|zero\s+variance|is\s+reconciled|completely\s+balanced|reconciled\s+successfully)\b/i';
    private const VARIANCE_TERM_PATTERN = '/\b(?:variance|unreconciled|difference|discrepancy|mismatch|out\s+of\s+balance)\b/i';
    private const DATE_PATTERN = '/\b\d{4}-\d{2}-\d{2}\b|\b\d{1,2}[\/-]\d{1,2}[\/-]\d{2,4}\b/';

    public function __construct(
        private readonly ?VerifiedSummaryBuilder $summaryBuilder = null,
    ) {}

    /**
     * @param array{answer_status: string, facts: list<array<string, mixed>>, sources: array, warnings: list<string>} $evidence
     * @param list<VerifiedFact> $verifiedFacts
     * @return array{answer: string, verified: bool, fallback_applied: bool, reason_code: ?string, fact_ids: list<string>}
     */
    public function verify(string $rawText, array $evidence, array $verifiedFacts, string $question = '', bool $forceVerifiedTemplate = false): array
    {
        $builder = $this->summaryBuilder ?? app(VerifiedSummaryBuilder::class);
        $status = (string) ($evidence['answer_status'] ?? 'unsupported');
        $facts = (array) ($evidence['facts'] ?? []);
        $warnings = (array) ($evidence['warnings'] ?? []);
        $factIds = array_map(static fn (VerifiedFact $f): string => $f->factId, $verifiedFacts);
        $trimmed = trim($rawText);

        // 1. no_data and tool_error never allow confident narrative claims or invented zeros
        if (in_array($status, ['no_data', 'tool_error'], true)) {
            return [
                'answer' => $builder->buildForStatus($status, $facts, $warnings, $verifiedFacts),
                'verified' => true,
                'fallback_applied' => true,
                'reason_code' => 'STATUS_' . strtoupper($status),
                'fact_ids' => $factIds,
            ];
        }

        // 2. Partial runs always use the verified template so unsupported combined totals are omitted
        if ($status === 'partial') {
            return [
                'answer' => $builder->buildForStatus('partial', $facts, $warnings, $verifiedFacts),
                'verified' => true,
                'fallback_applied' => true,
                'reason_code' => 'PARTIAL_EVIDENCE_TEMPLATE',
                'fact_ids' => $factIds,
            ];
        }

        // 3. No tool facts returned (unsupported): block ungrounded financial figures
        if ($facts === []) {
            if ($this->hasUngroundedFinancialClaim($trimmed)) {
                return [
                    'answer' => 'No verified ERP financial records were retrieved for this request, so financial figures cannot be stated.',
                    'verified' => true,
                    'fallback_applied' => true,
                    'reason_code' => 'UNGROUNDED_FINANCIAL_CLAIM',
                    'fact_ids' => [],
                ];
            }

            $answer = $trimmed !== ''
                ? $trimmed
                : 'The copilot could not produce a verified answer. Review any available ERP results below.';

            return [
                'answer' => $answer,
                'verified' => true,
                'fallback_applied' => false,
                'reason_code' => null,
                'fact_ids' => [],
            ];
        }

        // 4. Verified or unreconciled facts exist
        if ($forceVerifiedTemplate) {
            return [
                'answer' => $builder->buildForStatus($status, $facts, $warnings, $verifiedFacts),
                'verified' => true,
                'fallback_applied' => true,
                'reason_code' => 'FEEDBACK_GUARD_TEMPLATE',
                'fact_ids' => $factIds,
            ];
        }

        if ($trimmed === '' || (bool) config('erp_ai.force_verified_financial_templates', false)) {
            return [
                'answer' => $builder->buildForStatus($status, $facts, $warnings, $verifiedFacts),
                'verified' => true,
                'fallback_applied' => true,
                'reason_code' => $trimmed === '' ? 'EMPTY_MODEL_TEXT' : 'FORCED_TEMPLATE_ROLLBACK',
                'fact_ids' => $factIds,
            ];
        }

        // Policy durations are business facts even when no monetary facts were extracted.
        foreach ($facts as $fact) {
            if (($fact['tool'] ?? '') === 'knowledge.query.v1'
                && (isset($fact['data']['knowledge']['return_policy'])
                    || in_array($fact['data']['topic'] ?? '', ['return_policy', 'payment_terms', 'credit_policy'], true))) {
                return [
                    'answer' => $builder->buildForStatus($status, $facts, $warnings, $verifiedFacts),
                    'verified' => true,
                    'fallback_applied' => true,
                    'reason_code' => 'COMPANY_POLICY_TEMPLATE',
                    'fact_ids' => $factIds,
                ];
            }
        }

        if ($verifiedFacts !== []) {
            if ($status === 'unreconciled') {
                if (preg_match(self::RECONCILED_CLAIM_PATTERN, $trimmed) === 1
                    || preg_match(self::VARIANCE_TERM_PATTERN, $trimmed) !== 1) {
                    return [
                        'answer' => $builder->buildForStatus($status, $facts, $warnings, $verifiedFacts),
                        'verified' => true,
                        'fallback_applied' => true,
                        'reason_code' => 'UNRECONCILED_STATUS_MISMATCH',
                        'fact_ids' => $factIds,
                    ];
                }
            }

            // Any numeric, currency, percentage, written-number, or date claim on financial facts
            // must render strictly from deterministic verified templates referencing fact IDs.
            $reason = $this->detectUnverifiedClaimReason($trimmed);
            if ($reason !== null) {
                return [
                    'answer' => $builder->buildForStatus($status, $facts, $warnings, $verifiedFacts),
                    'verified' => true,
                    'fallback_applied' => true,
                    'reason_code' => $reason,
                    'fact_ids' => $factIds,
                ];
            }
        }

        return [
            'answer' => $trimmed,
            'verified' => true,
            'fallback_applied' => false,
            'reason_code' => null,
            'fact_ids' => $factIds,
        ];
    }

    private function hasUngroundedFinancialClaim(string $text): bool
    {
        if ($text === '') {
            return false;
        }
        $hasCurrency = preg_match(self::CURRENCY_PATTERN, $text) === 1;
        $hasDigit = preg_match('/\d/', $text) === 1;
        $hasWordNumber = preg_match(self::NUMBER_WORD_PATTERN, $text) === 1;
        $hasFinTerm = preg_match(self::FINANCIAL_CLAIM_PATTERN, $text) === 1;

        return $hasCurrency || ($hasFinTerm && ($hasDigit || $hasWordNumber));
    }

    private function detectUnverifiedClaimReason(string $text): ?string
    {
        if (preg_match(self::CURRENCY_PATTERN, $text) === 1 || preg_match('/\d/', $text) === 1) {
            return 'TEMPLATE_ENFORCED_NUMERIC_CLAIM';
        }
        if (preg_match(self::NUMBER_WORD_PATTERN, $text) === 1) {
            return 'WORD_NUMBER_UNVERIFIED';
        }
        if (preg_match(self::DATE_PATTERN, $text) === 1) {
            return 'DATE_UNVERIFIED';
        }

        return null;
    }
}
