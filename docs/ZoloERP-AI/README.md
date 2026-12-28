# ZoloERP AI implementation pack

1. Extract this folder alongside the ERP project. Keep the hidden .agents directory.
2. Open the ERP project in Codex. Use ZoloERP_Codex_Master_Prompt.md and verify the PACK location.
3. Begin with phases 00–02. The implementation plan defines the checks and rollback for each phase. Continue using the range prompts after each gate passes.
4. Use skill-map.md to load developer guidance. runtime-skills.json is a proposed business skill specification to implement and validate in phase 06. It grants no permissions and is not executable configuration.
5. Copy acceptance.csv into your test evidence directory for each run. Preserve the blank original. No ERP code or production data is included.
