# Multilingual skill selection verification

The final local run used NVIDIA nvidia/nemotron-3.5-lightning-30b-a3b through the chat endpoint and a disposable MySQL fixture. Only the classifier went live. Copilot answers used a fake. No action proposals were created. Each case recorded one intent.parse invocation with one HTTP attempt and positive input usage.

| Expected and observed skill | English | Tamil | Tanglish | Candidate keys before policy checks |
|---|---|---|---|---|
| sales-analysis | 1/1 | 1/1 | 1/1 | sales.summary.v1 |
| inventory-review | 1/1 | 1/1 | 1/1 | inventory.stock_summary.v1, orders.open.v1 |
| finance-review | 1/1 | 1/1 | 1/1 | receivables.outstanding.v1 |
| gst-review | 1/1 | 1/1 | 1/1 | tax.gst_summary.v1 |
| clarification | 1/1 | 1/1 | 1/1 | None |

An initial run encountered connection timeouts. The first complete run matched 6/10. Preserving Tamil Unicode and describing eligible labels improved the expanded set to 13/15. The two remaining Tamil questions about revenue and collections returned clarification. Clarifying topic definitions and reducing sampling temperature produced 15/15 on the same set. This sample guided prompt changes and does not estimate accuracy on unseen input.

Run the following PowerShell command from the repository with the disposable AI test database and approved NVIDIA credentials. Live mode incurs provider usage. Omit the environment switch for simulated classification.

```powershell
$env:ZOLO_LIVE_ROUTING = '1'
try {
    php vendor/bin/phpunit -c phpunit.ai.xml --filter multilingual_live tests/Feature/Ai/Skills/RuntimeSkillSelectionTest.php
} finally {
    Remove-Item Env:ZOLO_LIVE_ROUTING
}
```

Fresh read-only Codex CLI sessions discovered all eight repository skills at startup. A task about runtime selection and permissions opened zolo-skills, zolo-capabilities and zolo-regression. Moving the directory tree to docs/ai/repository-layout.md reduced AGENTS.md to 28,646 bytes and eliminated the 32,768-byte truncation warning on a fresh launch.
