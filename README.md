# Digital Manufacturing Asset Reliability Management System (DMARMS)
### Backend RESTful API Engine — Modular Monolith Architecture

[![Laravel Version](https://img.shields.io/badge/Laravel-11.x%20%2F%2012.x-FF2D20?style=for-the-badge&logo=laravel&logoColor=white)](https://laravel.com)
[![PHP Version](https://img.shields.io/badge/PHP-8.3%20%7C%208.4-777BB4?style=for-the-badge&logo=php&logoColor=white)](https://php.net)
[![Architecture](https://img.shields.io/badge/Architecture-Modular%20Monolith-blue?style=for-the-badge)](https://laravel.com)
[![License](https://img.shields.io/badge/License-MIT-green.svg?style=for-the-badge)](LICENSE)

---

## 📌 Executive Summary

The **Digital Manufacturing Asset Reliability Management System (DMARMS)** is a high-availability, multi-tenant industrial reliability engineering platform designed for Medium to Large Enterprise factories within the Ethiopian manufacturing sector (e.g., Beverage & Bottling, Flour Mills, Textile, and Plastics).

DMARMS transitions traditional paper-based factory logbooks into a centralized, data-driven digital ecosystem. This backend API powers both a **Next.js Web Management Dashboard** and an **Offline-First Flutter Mobile Field Application**.

---

## 🏗️ System Architecture

The backend is engineered as a **Domain-Driven Modular Monolith**. Instead of tangled monolithic files or prematurely complex microservices, business domain logic is strictly isolated into **6 bounded context modules** inside `app/Modules/`.

```text
dmarms-backend/
├── app/
│   └── Modules/
│       ├── Organization/     # Cities, Tenants, Plants, Departments
│       ├── Auth/             # IAM, Sanctum Tokens, Spatie RBAC, Shift Roster
│       ├── Asset/            # Machinery Registry, Subsystems, QR Code Resolution
│       ├── Inventory/        # Spare Parts, Stock Movements, Forex Lead-Time Buffers
│       ├── Maintenance/      # Work Orders, Fix-Reports, Dual-Gate Verification
│       └── Analytics/        # MTBF, MTTR, Maintenance Cost ("Repair vs Replace")
│
└── database/                 # Central Master Seeder & Local DB Infrastructure
```

## Local development

Use PHP 8.2 or newer with the `pdo_sqlite` extension enabled, plus Node.js and npm. Check the active PHP configuration with `php --ini` and verify the extension with `php -m`. If it is disabled, enable `extension=pdo_sqlite` in the active `php.ini` and restart the terminal.

From `dmarms_frontend`, run:

```powershell
npm install
npm run dev
```

The development command prepares the ignored backend `.env`, generates an application key when needed, creates the SQLite database, and applies pending migrations. It then starts the Laravel API at `http://127.0.0.1:8000` and the Next.js frontend at `http://localhost:3000` together. Use `npm run dev:frontend` to start only the frontend.