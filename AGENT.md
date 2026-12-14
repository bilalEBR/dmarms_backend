# DMARMS Backend Cheat-Sheet for AI Agents

## 1. Stack & Environment
- **Runtime & Framework**: PHP 8.2+, Laravel 11/12 (Modular Monolith)
- **Database & Cache**: MySQL / PostgreSQL, Redis, Eloquent ORM
- **Auth & Security**: Laravel Sanctum (24h token expiration), Spatie Laravel-Permission (RBAC)
- **Mailing**: Symfony Mailer (Gmail SMTP configured via `.env`, TLS:587)

## 2. Directory Map
- `app/Modules/{Module}/`: Feature modules (`Auth`, `Organization`, `Asset`, `Maintenance`, `Inventory`, `Analytics`)
  - `Controllers/`: HTTP request handlers
  - `Models/`: Eloquent models with relations and scopes
  - `Services/`: Business workflows and logic engines
  - `Routes/api.php`: Module endpoints auto-prefixed with `/api/v1/{module}` via `ModuleServiceProvider`
  - `Database/Migrations/`: Module-specific migrations
  - `Notifications/`: System & email notifications (e.g. OTPs)
- `app/Foundation/Tenancy/`: Multi-tenant isolation (`TenantScoped` trait, `ResolveDataScope` middleware)
- `config/access.php`: Single source of truth for permissions, roles, and data scopes

## 3. Core Conventions & Patterns
- **Multi-Tenancy**: All models handling plant data MUST use `TenantScoped`. Auto-derive `tenant_id` and `plant_id` from asset/user.
- **Workflow Services**: Controllers must stay lean. Offload complex transitions (work order creation, status flows) to dedicated Services (e.g., `WorkOrderWorkflowService`).
- **Standard API Envelope**:
  - Success: `response()->json(['status' => 'success', 'message' => '...', 'data' => ...], 200|201)`
  - Error: Standard Laravel validation JSON or `abort(4xx/5xx, 'Message')`
- **RBAC**: Guard routes using `middleware(['permission:<perm>', 'role:<Role>'])`. Sync catalog changes via `config/access.php` and `PermissionsSeeder`.

## 4. Strict "Do Not Do" Rules
- **NEVER** bypass multi-tenant isolation (`TenantScoped`) or query cross-tenant data.
- **NEVER** define routes in root `routes/api.php` — place them in `app/Modules/{Module}/Routes/api.php`.
- **NEVER** hardcode credentials or mail settings; use `.env` and `config/`.
- **NEVER** commit `.env` or migration duplicates (e.g. Sanctum personal access tokens).
- **NEVER** return raw database exceptions; validate inputs with `FormRequest` or `$request->validate()`.

## 5. Reference Files (Gold Standards)
- `app/Modules/Maintenance/Controllers/PreventiveScheduleController.php`: Model CRUD, eager loading, tenant scoping, and workflow action.
- `app/Modules/Maintenance/Services/WorkOrderWorkflowService.php`: Core state machine, work order number generator, and downtime triggers.
- `config/access.php`: The RBAC permission and role mapping catalog.

