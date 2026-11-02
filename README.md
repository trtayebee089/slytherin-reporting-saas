# ZONALYTICS

Multi-client Amazon business reporting for agency teams: sales, advertising, products, inventory,
forecasting, profit, launches, weekly/monthly reviews, alerts, Ask the Data and a team workspace.

This repository is a monorepo with two independent applications:

| App                      | Stack                                           | Default port |
| ------------------------ | ----------------------------------------------- | ------------ |
| [`frontend/`](frontend/) | Nuxt 4, TypeScript, Nuxt UI, Pinia, ECharts     | 3000         |
| [`backend/`](backend/)   | Laravel 12 (PHP 8.2), Sanctum, MySQL or MariaDB | 8001         |

The front end always uses the Laravel API at `NUXT_PUBLIC_API_BASE_URL` (real authentication,
role and tenant enforcement, data persisted in MySQL). There is no mock or demo data: reports show
what has been imported through the Data Feeder.

## Repository structure

```
saas/
├── frontend/              Nuxt 4 app (its own package.json, pnpm lockfile and README)
│   ├── app/               pages, components, composables, stores, config, utils
│   │   └── types/api.ts   THE API CONTRACT implemented by the Laravel API
│   ├── shared/utils/      period maths (ported 1:1 to backend/app/Support/Reporting/Period.php)
│   └── public/
├── backend/               Laravel API
│   ├── app/
│   │   ├── Actions/       EvaluateAlerts (rule engine)
│   │   ├── Enums/         Role, Permission, Marketplace, UserStatus
│   │   ├── Http/          Controllers/Api, Requests (validation), Resources, Middleware
│   │   ├── Models/
│   │   ├── Policies/      UserPolicy
│   │   ├── Services/      Reporting/*, Collaboration/*, DataFeeder/*, Settings, Meta
│   │   └── Support/       Reporting (Period, Facts, MetricsRepository, ReportQuery…), Import, Tenancy, HtmlSanitizer, CsvWriter
│   ├── database/          migrations, seeders (reference data only)
│   ├── routes/api.php     all endpoints
│   └── tests/             PHPUnit (unit + feature)
├── docs/
│   ├── architecture.md    architecture, authentication, tenant isolation, data flow, decisions
│   ├── api-contract.md    every endpoint with its implementation status
│   └── setup.md           Windows setup, environment, database, tests
└── README.md
```

## Quick start (Windows)

Requirements: Node 22+ with Corepack, PHP 8.2+ (with `pdo_mysql`, `mbstring`, `openssl`, `bcmath`),
Composer 2, and MySQL 8 or MariaDB 10.4+. The full walkthrough is in [docs/setup.md](docs/setup.md).

**API:**

```bash
cd saas/backend
composer install
copy .env.example .env
php artisan key:generate
php artisan migrate --seed
php artisan app:create-admin you@company.com --name="Your Name"   # emails a set-password link
php artisan serve --host=127.0.0.1 --port=8001
```

**Front end** (second terminal; `.env.example` points at the API above):

```bash
cd saas/frontend
corepack pnpm install
copy .env.example .env
corepack pnpm dev
```

Sign in, add clients and their Amazon seller IDs in Settings › Clients, then import their
exports in Data Feeder.

## Tests

```bash
cd saas/backend && php artisan test                    # PHPUnit (needs the zonalytics_test database)
cd saas/frontend && corepack pnpm lint && corepack pnpm typecheck && corepack pnpm test && corepack pnpm build
```

## Status

All 42 endpoints of the front end's contract exist in Laravel: 38 are implemented, 3 partly
implemented and 1 is blocked on integration credentials (details in
[docs/api-contract.md](docs/api-contract.md)). There are no live Amazon, ClickUp, Google Sheets
or AI integrations yet. Marketplace-level reports (Overview, Sales, Advertising totals, Profit,
Forecast) read the imported Scale Insights daily totals; per-ASIN views, inventory, campaigns and
reviews stay empty until a source for them is imported or integrated. See "Integration workstreams" in
[docs/architecture.md](docs/architecture.md).

**Data Feeder** (sidebar → Data): upload Scale Insights, Sellerboard or other CSV/XLSX
exports with a preview-then-confirm workflow, maintain effective-dated product COGS (used by
Profit) and record Amazon fees an export leaves out, with full import history and audit trail.
Exported-file ingestion and manual entry only; no live Sellerboard or Scale Insights connection.
See [docs/data-feeder.md](docs/data-feeder.md). Security and reporting audit findings:
[docs/audit-2026-10-29.md](docs/audit-2026-10-29.md).
