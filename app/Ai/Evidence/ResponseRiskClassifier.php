<?php

declare(strict_types=1);

namespace App\Ai\Evidence;

/**
 * Classifies whether a chat turn may stream raw text deltas directly or must be
 * buffered until deterministic evidence verification finishes.
 * Unknown risk ALWAYS defaults to 'sensitive'.
 */
final class ResponseRiskClassifier
{
    private const SENSITIVE_PATTERN = '/\b(?:outstanding|receivables?|payables?|ageing|aging|balances?|dues?|invoices?|bills?|sales?|purchases?|stocks?|inventory|gst|cgst|sgst|igst|cess|tax(?:es|able)?|profit|loss|p&l|trial\s+balance|balance\s+sheet|revenues?|margins?|expenses?|ledgers?|payments?|receipts?|amounts?|totals?|prices?|costs?|rates?|qty|quantity|orders?|customers?|suppliers?|vendors?|inr|usd|eur|gbp|rupees?|paise|crores?|lakhs?|reconcil\w*|variance|overdue|credit|debit)\b|₹|rs\.?|[\$€£%]|\d/i';

    /**
     * @param list<array<string, mixed>> $activeEntities
     * @param list<array<string, mixed>> $normalizedMediaContext
     */
    public function classify(string $question, array $activeEntities = [], array $normalizedMediaContext = []): string
    {
        if ($activeEntities !== [] || $normalizedMediaContext !== []) {
            return 'sensitive';
        }

        $trimmed = trim($question);
        if ($trimmed === '') {
            return 'sensitive';
        }

        if (preg_match(self::SENSITIVE_PATTERN, $trimmed) === 1) {
            return 'sensitive';
        }

        // Explicitly safe meta/conversational prompts only
        if (preg_match('/^(?:explain\s+available\s+reports|stream\s+a\s+response|hello|hi|help|what\s+can\s+you\s+do\??|list\s+your\s+capabilities)$/i', $trimmed) === 1) {
            return 'non_sensitive';
        }

        // Unknown risk defaults to buffered rendering
        return 'sensitive';
    }
}
