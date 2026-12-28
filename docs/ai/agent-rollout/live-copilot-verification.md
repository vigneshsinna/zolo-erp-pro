# Live Copilot verification

The local chat endpoint used NVIDIA nvidia/nemotron-3.5-lightning-30b-a3b for both classification and Copilot. The test created a synthetic company in disposable MySQL and used real ERP tool handlers. No fakes or production records were used in live mode. Each question started a separate conversation. The application verifies the draft and renders a financial summary from tool facts before returning the API response.

## Sample and expected values

The initial six questions were new variants in English, Tamil and Tanglish, one October net sales question and one branch inventory question per language. Two sales of 31 and 12 units at INR 47 produce INR 2,021. The fixture includes a separate September invoice for 50 units at INR 47, or INR 2,350. The expected on-hand quantity is 73 PCS. A missing ledger movement intentionally exercises the variance warning and suppression of stock valuation.

After fixing the first six cases, three new questions tested September turnover in English and Tanglish and branch stock in Tamil. The first pass on these three selected the expected skills and returned all three correct numbers. The Tamil case required a second read after an invalid parameter. These are small development samples. Reruns measure regression behavior, not accuracy on further unseen questions.

## Reproduction

Use the existing disposable test database and approved NVIDIA credentials. The live command incurs provider usage. The test logs synthetic arguments, user-visible answers and a preview of the Copilot draft. Keep fixtures synthetic.

```powershell
$env:ZOLO_LIVE_E2E = '1'
try {
    php vendor/bin/phpunit -c phpunit.ai.xml --filter multilingual_live tests/Feature/Ai/Skills/RuntimeSkillSelectionTest.php
} finally {
    Remove-Item Env:ZOLO_LIVE_E2E
}
```

Set ZOLO_CASES to comma-separated case IDs for a targeted rerun. The test checks the skill, metered model steps, tool audit key, one read, reporting period or stock scope, draft figure and verified answer. The numbers are checked against the seeded quantities and prices. This does not validate every sentence in an unrestricted model draft.

## Findings and targeted reruns

- The first six cases all failed the strict single-read check. Four repeated ERP reads because sanitized SDK messages lost the tool result. Two quantity questions stopped at clarification. Preserve the structured result and redact a copy. Route Tamil and Tanglish quantity expressions through the eligible read classifier.
- In the nine-question run, all nine returned the right number and selected the right skill. Eight used one read. Stock retries included malformed empty filters. The revised branch stock instructions specify the default example limit. All four stock cases subsequently passed together with one inventory.stock_summary.v1 read each and a variance warning.
- All five sales cases used sales.summary.v1 once with correct inclusive dates. A draft used a narrow space as a thousands separator and incorrectly described payments. The verifier excluded that commentary. After correcting number parsing and sales guidance, targeted English, Tamil and Tanglish sales cases passed together, including the affected question.
- Final checks were targeted reruns, not a single nine-case pass at the final revision. Numeric templates were in English. Live coverage was limited to sales and stock through REST.
