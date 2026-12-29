<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Global AI Enablement & Emergency Killswitch
    |--------------------------------------------------------------------------
    |
    | When disabled, all AI endpoints fail closed and reject incoming requests
    | immediately without querying any external model provider.
    |
    */

    'enabled' => env('AI_ENABLED', false),

    'conversation_enabled' => env('AI_CONVERSATION_ENABLED', false),
    'quick_customer_companies' => array_filter(array_map('trim', explode(',', (string) env('AI_QUICK_CUSTOMER_COMPANIES', '')))),
    'composed_purchase_bills' => (bool) env('AI_COMPOSED_PURCHASE_BILLS', false),
    'purchase_order_required_companies' => array_filter(array_map('trim', explode(',', (string) env('AI_PURCHASE_ORDER_REQUIRED_COMPANIES', '')))),
    'composition_step_limit' => (int) env('AI_COMPOSITION_STEP_LIMIT', 1000),
    'guided_workflows' => (bool) env('AI_GUIDED_WORKFLOWS', false),
    'guided_companies' => array_filter(array_map('trim', explode(',', (string) env('AI_GUIDED_COMPANIES', '')))),

    // JSON transport is the default until SDK/model streaming is verified
    // for this installation. The SSE endpoint remains available for opt-in use.
    'streaming_enabled' => (bool) env('AI_CHAT_STREAMING_ENABLED', false),

    // Phase 02 rollback switch: when true, every financial response renders
    // exclusively from deterministic verified templates.
    'force_verified_financial_templates' => (bool) env('AI_FORCE_VERIFIED_FINANCIAL_TEMPLATES', false),

    // Phase 04 switch (default off): enables atomic DB turn admission & replay
    // receipts scoped by actor, company, branch, fiscal year, thread, and client_turn_id.
    'atomic_turn_receipts_enabled' => (bool) env('AI_ATOMIC_TURN_RECEIPTS_ENABLED', false),

    // Phase 05 switch (default off): routes chat turns through extracted
    // ChatIntentRouter + ChatTurnOrchestrator with identical behavior.
    'turn_orchestrator_enabled' => (bool) env('AI_TURN_ORCHESTRATOR_ENABLED', false),

    // Phase 06 switch (default off): enables validated runtime skill selection
    // and strict per-skill capability allowlisting.
    'skill_classifier_enabled' => (bool) env('AI_SKILL_CLASSIFIER_ENABLED', false),
    'runtime_skills_enabled' => (bool) env('AI_RUNTIME_SKILLS_ENABLED', false),

    // Phase 07 switch (default off): bounded read-only multi-step planner.
    'release_tag' => env('AI_RELEASE_TAG', 'local'),
    'agent_planner_enabled' => (bool) env('AI_AGENT_PLANNER_ENABLED', false),
    'agent_max_plan_steps' => (int) env('AI_AGENT_MAX_PLAN_STEPS', 4),
    'agent_max_tool_calls' => (int) env('AI_AGENT_MAX_TOOL_CALLS', 4),
    'agent_wall_time_seconds' => (int) env('AI_AGENT_WALL_TIME_SECONDS', 20),

    // Phase 08 switch (default off): controlled purchase-order draft handoff.
    'preparation_handoff_enabled' => (bool) env('AI_PREPARATION_HANDOFF_ENABLED', false),

    // Phase 09 switch (default off): durable lease-based checkpoints for paused plans.
    'plan_checkpoints_enabled' => (bool) env('AI_PLAN_CHECKPOINTS_ENABLED', false),

    // Phase 11 switch (default off): read-only scheduled summary runner.
    'scheduled_read_summaries_enabled' => (bool) env('AI_SCHEDULED_READ_SUMMARIES_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Global Read-Only Enforcement
    |--------------------------------------------------------------------------
    |
    | Copilot is read-only. The executor applies this policy independently
    | of legacy company read_only settings.
    |
    */

    'read_only' => true,

    /*
    |--------------------------------------------------------------------------
    | Approved Model Gateway Defaults
    |--------------------------------------------------------------------------
    |
    | Default approved provider and model key. Client requests cannot specify
    | or override these server-selected providers.
    | Approved providers: openai, nvidia, deepseek, gemini, anthropic.
    | Default models include gpt-4o-mini and deepseek-ai/deepseek-v4.1-flash.
    |
    */

    'provider' => env('AI_PROVIDER', 'openai'),
    'model' => env('AI_MODEL', 'gpt-4o-mini'),
    'multimodal_config' => 'ai_multimodal',

    /*
    |--------------------------------------------------------------------------
    | Operational Guardrails & Quotas
    |--------------------------------------------------------------------------
    |
    | Resource limits and safety boundaries per request and tenant.
    |
    */

    'max_tools_per_run' => (int) env('AI_MAX_TOOLS_PER_RUN', 3),
    'max_steps' => (int) env('AI_MAX_STEPS', 5),
    'max_input_chars' => (int) env('AI_MAX_INPUT_CHARS', 4000),
    'max_output_rows' => (int) env('AI_MAX_OUTPUT_ROWS', 20),
    'daily_user_requests' => (int) env('AI_DAILY_USER_REQUESTS', 50),
    'daily_company_tokens' => (int) env('AI_DAILY_COMPANY_TOKENS', 500000),
    'max_output_tokens' => (int) env('AI_MAX_OUTPUT_TOKENS', 4096),
    'timeout' => (int) env('AI_TIMEOUT', 45),
    'nvidia_rpm_limit' => (int) env('NVIDIA_RPM_LIMIT', 35),
    'web_rate_limit_per_minute' => (int) env('AI_WEB_RATE_LIMIT_PER_MINUTE', 120),

    /*
    |--------------------------------------------------------------------------
    | New Company Provisioning Policy
    |--------------------------------------------------------------------------
    |
    | Governs how AI features are provisioned for newly created companies
    | (e.g. via Guided Initial Setup or CompanyDirectoryService).
    | If the installation has AI enabled, initializes the company with AI enabled,
    | restricted to authorized roles, with execution disabled (read_only = true)
    | until explicitly configured by an administrator.
    |
    */

    'provisioning_policy' => [
        'inherit_installation_enabled' => (bool) env('AI_PROVISION_NEW_COMPANIES_ENABLED', true),
        'default_read_only' => (bool) env('AI_PROVISION_DEFAULT_READ_ONLY', true),
        'default_agents' => ['erp_copilot'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Observability & Tracing
    |--------------------------------------------------------------------------
    |
    | When enabled, anonymized telemetry traces are recorded.
    |
    */

    'trace_enabled' => env('AI_TRACE_ENABLED', false),

];

