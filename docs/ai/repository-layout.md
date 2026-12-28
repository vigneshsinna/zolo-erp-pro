## 3. Repository Folder Structure

```
zolo-erp-pro/
├── AGENTS.md                                    # Root Master Index & Architecture Plan (repository root)
├── SESSION_MEMORY.md                            # Persistent session memory protocol across IDE turns
├── composer.json                                # PHP dependencies & platform configurations
├── artisan                                      # Laravel 13 CLI entrypoint
├── app/
│   ├── Console/Commands/                        # Custom Artisan commands (e.g. erp:generate-example-pdfs)
│   ├── Contracts/                               # Abstract domain interfaces & repository contracts
│   ├── Enums/                                   # Domain enums (DocumentStatus, PaymentType, etc.)
│   ├── Helpers/                                 # Global helpers (helpers.php)
│   ├── Http/
│   │   ├── Controllers/                         # Web controllers (Sales, Purchases, Inventory, Reports)
│   │   │   └── Api/V1/                          # Versioned REST APIs (BaseApiController, Auth, Fleet, Mobile)
│   │   └── Middleware/                          # Tenancy, CapabilityGate, PreventRequestForgery (CSRF)
│   ├── Jobs/                                    # Background queue jobs (DispatchDocument, etc.)
│   ├── Models/                                  # Eloquent domain models (Product, Sale, Purchase, Company)
│   │   └── Accounting/                          # Ledger & accounting models (Account, JournalEntry, FiscalYear)
│   ├── Providers/                               # Core providers (AppServiceProvider, CapabilityServiceProvider)
│   └── Services/                                # AUTHORITATIVE DOMAIN SERVICES (Core ERP Engine)
│       ├── Accounting/                          # FinancialReportService, JournalEntryService, GeneralLedgerService
│       ├── Commercial/                          # CommercialApplicationService, VoucherDeskService
│       ├── Documents/                           # DocumentRenderingService, DocumentSeriesService
│       ├── Inventory/                           # InventoryAvailabilityService, InventoryMovementService
│       ├── JobWork/                             # JobWorkService (Job work receipts, service bills, DCs)
│       ├── Manufacturing/                       # Production runs, BOM costing, scrap calculations
│       ├── Platform/                            # CompanyContextResolver, CompanyContext, CompanyWriteGuard
│       └── Tax/                                 # GstSetupService, GstCalculationService
│   └── Ai/                                      # [UPCOMING TARGET - PH0] AI Operating Layer
│       ├── Agents/                              # AI SDK Agents (ErpCopilot, ReceivablesCopilot)
│       ├── Contracts/                           # AiToolInterface, PrincipalAuthorizerInterface
│       ├── DTOs/                                # AiPrincipal, ToolExecutionResult, ActionProposalDTO
│       ├── Gateway/                             # ApprovedModelGateway (Rate limits, token budgets, fail-safe)
│       ├── Services/                            # ErpToolExecutor, AiAuditRecorder, ActionProposalService
│       └── Tools/                               # Typed AI SDK Tools (CustomerOutstandingTool, StockAvailabilityTool)
├── Modules/
│   └── Manufacturing/                           # Dedicated Manufacturing module (Routes, Models, Migrations)
├── database/
│   ├── factories/                               # Test factories
│   ├── migrations/                              # Database schema migrations (2014-2026 chronological sequence)
│   └── seeders/                                 # Base, Demo, and Industry-specific seeders (TextileMasterSeeder)
├── docs/
│   ├── upgrades/                                # Laravel 13 & PHP 8.5 upgrade verification records
│   └── zoloerp-ai-agent-implementation/         # Complete 24-document AI Agent Implementation Blueprint
│       └── docs/ai/                             # Technical blueprints, backlog, recipes & audit gates
├── public/
│   ├── css/                                     # Custom stylesheets (erp-print.css, zolo-desk.css)
│   └── js/                                      # Client scripts (command-center-form.js, material-document.js)
├── resources/
│   └── views/
│       ├── backend/                             # Core ERP Blade views (sale/, purchase/, report/, accounting/)
│       │   └── compliance/                      # A4 Tax invoices, service bills, party ledgers
│       ├── layout/                              # App shells, navigation bars, headers, footers
│       └── ai/                                  # [UPCOMING TARGET - PH1] Blade AI Workspace & Chat UI
├── routes/
│   ├── web.php                                  # Authenticated ERP web routes
│   ├── api.php                                  # Sanctum-authenticated /api/v1 routes
│   └── console.php                              # Scheduled artisan task definitions
├── tests/
│   ├── Feature/                                 # End-to-end integration suites (IndustryFlow, DocumentEntry, etc.)
│   ├── Unit/                                    # Isolated domain logic unit tests
│   ├── Browser/                                 # Playwright & headless browser test fixtures
│   └── Support/                                 # Test traits (UsesDisposableMysql, TenancyFixtures)
└── deploy/                                      # VPS automated deployment scripts & Nginx / PHP-FPM pool configs
```
