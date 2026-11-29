# DMARMS Real-Time WebSocket Guide

## 1. Architecture Overview

DMARMS uses **Laravel Reverb** (backend WebSocket server) and **Laravel Echo + `pusher-js`** (frontend client), integrated with **TanStack React Query** for automatic UI synchronization across **Operators**, **Technicians**, and **Technical Managers**.

```mermaid
sequenceDiagram
    participant Op as Operator / Actor Browser
    participant API as Laravel API (Service Layer)
    participant Reverb as Laravel Reverb (:8080)
    participant TM as Technical Manager / Technician Browser

    Op->>API: HTTP Action (e.g. Report Fault / Assign / Submit Repair)
    API->>API: DB::transaction(...) commits
    API-->>Reverb: WorkOrderUpdatedBroadcast::dispatchSafely() (afterCommit)
    Reverb-->>TM: Event ".maintenance.work-order.updated" on private-plant.{plantId}.maintenance
    TM->>TM: useMaintenanceRealtime() invalidates ['maintenance'] queries
    TM->>API: React Query auto-refetches active screen data
```

### Key Design Principles
1. **No Queue Table Dependency (`ShouldBroadcastNow`):** Events broadcast synchronously right after the database transaction commits via `DB::afterCommit()`, avoiding `jobs` table failures or extra queue worker latency.
2. **Failure-Safe (`dispatchSafely`):** Broadcast calls are wrapped in `try/catch` + `report($e)` inside `DB::afterCommit()`, so a WebSocket outage never breaks fault reporting or work order transitions.
3. **Thin Payload + React Query Invalidation:** Events carry only metadata (`work_order_id`, `work_order_number`, `status`, `action`, `plant_id`, `assigned_tech_id`, `reported_by`, `actor_id`, `actor_name`, `asset_name`). The frontend calls `queryClient.invalidateQueries({ queryKey: ['maintenance'] })` so React Query refetches authoritative, permission-filtered data.
4. **Actor Self-Filtering:** `useMaintenanceRealtime` ignores events where `payload.actor_id === user.id`, avoiding redundant refetches on the browser that triggered the action.

---

## 2. Step-by-Step Packages, Commands & Environment Setup

### Step 1: Backend Packages (`dmarms-backend`)
Install Laravel Reverb (which also pulls in `pusher/pusher-php-server` and the WebSocket server runtime):
```powershell
cd e:\DMARMS\dmarms-backend
composer require laravel/reverb
php artisan reverb:install
```
*(In `composer.json`, `laravel/reverb` is required.)*

### Step 2: Backend `.env` Configuration (`dmarms-backend/.env`)
```ini
BROADCAST_CONNECTION=reverb
QUEUE_CONNECTION=sync

REVERB_APP_ID=dmarms
REVERB_APP_KEY=dmarms-reverb-key
REVERB_APP_SECRET=dmarms-reverb-secret
REVERB_HOST=127.0.0.1
REVERB_PORT=8080
REVERB_SCHEME=http
```
Then clear Laravel config cache:
```powershell
php artisan config:clear
```

### Step 3: Frontend Packages (`dmarms-frontend`)
Install `laravel-echo` (`^2.6.3`) and `pusher-js` (`^8.6.0`):
```powershell
cd e:\DMARMS\dmarms-frontend
npm install laravel-echo pusher-js
```

### Step 4: Frontend `.env.local` Configuration (`dmarms-frontend/.env.local`)
```ini
NEXT_PUBLIC_REVERB_APP_KEY=dmarms-reverb-key
NEXT_PUBLIC_REVERB_HOST=127.0.0.1
NEXT_PUBLIC_REVERB_PORT=8080
NEXT_PUBLIC_REVERB_SCHEME=http
```
*(Because `NEXT_PUBLIC_*` variables are read by Next.js at startup/build, restart `npm run dev` whenever you edit `.env.local`.)*

### Step 5: Running Locally (3 Terminals)
```powershell
# Terminal 1 — WebSocket server
cd e:\DMARMS\dmarms-backend
php artisan reverb:start

# Terminal 2 — Laravel API server
cd e:\DMARMS\dmarms-backend
php artisan serve

# Terminal 3 — Next.js frontend
cd e:\DMARMS\dmarms-frontend
npm run dev
```

---

## 3. Channels & Security

Private channels are authorized via Laravel Sanctum (`['api', 'auth:sanctum']` on `/broadcasting/auth`) in `routes/channels.php`:

| Channel | Who Can Subscribe | Purpose |
| :--- | :--- | :--- |
| `private-plant.{plantId}.maintenance` | Users whose `plant_id === plantId`, or `Super Admin` / `Tenant Admin` / `Admin` | Plant-wide maintenance updates for Operators, Technicians, and Technical Managers |
| `private-user.{userId}` | Only the authenticated user (`id === userId`) | Direct updates targeted to an assigned Technician |

---

## 4. Covered Workflows & Real-Time Matrix

All 11 lifecycle transitions in the **Maintenance** module broadcast `maintenance.work-order.updated`:

| Action | Triggered By | Backend Method | Who Updates Automatically |
| :--- | :--- | :--- | :--- |
| `created` | Operator / Manager | `WorkOrderWorkflowService::create` | **Technical Manager** (`WorkOrdersScreen` -> Awaiting Assignment), **DowntimeScreen** |
| `assigned` | Technical Manager | `WorkOrderWorkflowService::assign` | **Assigned Technician** (`TechnicianMaintenanceScreen`), **Operator** (`OperatorMaintenanceScreen`) |
| `accepted` | Technician | `WorkOrderWorkflowService::accept` | **Technical Manager** (`WorkOrdersScreen`), **Operator** |
| `started` | Technician | `WorkOrderWorkflowService::start` | **Technical Manager** (`WorkOrdersScreen`), **Operator**, **DowntimeScreen** |
| `repair_submitted` | Technician | `RepairLogService::submit` | **Operator** (`OperatorMaintenanceScreen` -> Release Queue), **Technical Manager** (`WorkOrdersScreen` -> Technical Review) |
| `technical_approved` | Technical Manager | `RepairLogService::approveTechnical` | **Operator**, **Technician** (`TechnicianWorkspace`), **Technical Manager** |
| `revision_requested` | Technical Manager | `RepairLogService::requestRevision` | **Technician** (`TechnicianMaintenanceScreen` / `TechnicianWorkspace`), **Operator** |
| `rejected` | Technical Manager | `RepairLogService::reject` | **Technician**, **Operator**, **Technical Manager** |
| `production_approved` | Operator | `WorkOrderWorkflowService::productionApprove` | **Technician**, **Technical Manager** (`WorkOrdersScreen`), **DowntimeScreen** (downtime ended) |
| `production_rejected` | Operator | `WorkOrderWorkflowService::productionReject` | **Technician** (work order reopened), **Technical Manager**, **DowntimeScreen** |
| `reopened` | Technical Manager | `WorkOrderWorkflowService::reopen` | **Technician**, **Operator**, **DowntimeScreen** |

### Frontend Screens Covered
Because `useMaintenanceRealtime()` invalidates the root `['maintenance']` query key, all hooks under `src/features/maintenance/api/` refresh automatically when mounted:
* `WorkOrdersScreen` (Awaiting Assignment, Active, Technical Review, Closed tabs)
* `OperatorMaintenanceScreen` (Fault Reports & Release Queue tab)
* `TechnicianMaintenanceScreen` & `TechnicianWorkspace`
* `DowntimeScreen`

---

## 5. Files Touched

### Backend (`dmarms-backend`)
* `app/Modules/Maintenance/Events/WorkOrderUpdatedBroadcast.php` — `ShouldBroadcastNow` event, `dispatchSafely()` helper, channel & payload definitions.
* `app/Modules/Maintenance/Services/WorkOrderWorkflowService.php` — Dispatches `created`, `assigned`, `accepted`, `started`, `production_approved`, `production_rejected`, `reopened`.
* `app/Modules/Maintenance/Services/RepairLogService.php` — Dispatches `repair_submitted`, `technical_approved`, `revision_requested`, `rejected`.
* `routes/channels.php` — Private channel authorization callbacks.
* `bootstrap/app.php` — Registers `withBroadcasting(..., ['middleware' => ['api', 'auth:sanctum']])`.
* `config/cors.php` — Adds `broadcasting/auth` to `paths`.
* `config/broadcasting.php` & `config/reverb.php` — Reverb driver & server configuration.
* `composer.json` & `composer.lock` — Added `laravel/reverb`.
* `tests/Unit/WorkOrderUpdatedBroadcastTest.php` — Verifies channel scoping, event name, and payload.

### Frontend (`dmarms-frontend`)
* `src/shared/lib/echo.ts` — `getEcho(token)` and `disconnectEcho()` singleton using `laravel-echo` + `pusher-js` with Sanctum Bearer auth.
* `src/features/maintenance/api/useMaintenanceRealtime.ts` — Subscribes to `private-user.{id}` and `private-plant.{plantId}.maintenance` and invalidates `['maintenance']` queries.
* `src/features/maintenance/index.ts` — Re-exports `useMaintenanceRealtime`.
* `src/app/(portal)/layout.tsx` — Mounts `useMaintenanceRealtime()` once for all authenticated portal pages.
* `package.json` & `package-lock.json` — Added `laravel-echo` and `pusher-js`.

