# ZONALYTICS

Multi-client Amazon business reporting for agency teams: sales, advertising, products, inventory,
forecasting, profit, launches, weekly/monthly reviews, alerts, Ask the Data and a team workspace.

This repository is a monorepo with two independent applications:

| App                      | Stack                                           | Default port |
| ------------------------ | ----------------------------------------------- | ------------ |
| [`frontend/`](frontend/) | Nuxt 4, TypeScript, Nuxt UI, Pinia, ECharts     | 3000         |
| [`backend/`](backend/)   | Laravel 12 (PHP 8.2), Sanctum, MySQL or MariaDB | 8001         |

The front end runs in two modes, chosen by one environment variable:

- `NUXT_PUBLIC_USE_MOCKS=true` uses the built-in mock API (seeded demo numbers, no backend needed).
- `NUXT_PUBLIC_USE_MOCKS=false` uses the Laravel API at `NUXT_PUBLIC_API_BASE_URL`, with real
  authentication, role and tenant enforcement, and data persisted in MySQL.

## Repository structure

```
saas/
├── frontend/              Nuxt 4 app (its own package.json, pnpm lockfile and README)
│   ├── app/               pages, components, composables, stores, config, utils
│   │   └── types/api.ts   THE API CONTRACT shared by the mock server and the Laravel API
│   ├── server/api/mock/   mock implementation of every endpoint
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
│   ├── database/          migrations, seeders (reference + local-only demo data)
│   ├── routes/api.php     all endpoints
│   └── tests/             PHPUnit (unit + feature + mock-vs-real contract)
├── docs/
│   ├── architecture.md    architecture, authentication, tenant isolation, data flow, decisions
│   ├── api-contract.md    every endpoint with its implementation status
│   └── setup.md           Windows setup, environment, database, tests
└── README.md
```

## Quick start (Windows)

Requirements: Node 22+ with Corepack, PHP 8.2+ (with `pdo_mysql`, `mbstring`, `openssl`, `bcmath`),
Composer 2, and MySQL 8 or MariaDB 10.4+. The full walkthrough is in [docs/setup.md](docs/setup.md).

**Mock mode (front end only):**

```bash
cd saas/frontend
corepack pnpm install
corepack pnpm dev
```

**Real API:**

```bash
cd saas/backend
composer install
copy .env.example .env
php artisan key:generate
php artisan migrate --seed
php artisan serve --host=127.0.0.1 --port=8001
```

Then, in a second terminal, point the front end at the API (`saas/frontend/.env`):

```
NUXT_PUBLIC_USE_MOCKS=false
NUXT_PUBLIC_API_BASE_URL=http://127.0.0.1:8001/api
```

```bash
cd saas/frontend
corepack pnpm dev
```

For demo content against the real API, set `SEED_DEMO_DATA=true` in `backend/.env` and run
`php artisan migrate:fresh --seed`. That loads three fictional clients, synthetic metrics and
demo users. The sign-in password for the demo users is `DemoSeeder::PASSWORD` in
`backend/database/seeders/DemoSeeder.php`.

## Tests

```bash
cd saas/backend && php artisan test                    # PHPUnit (needs the zonalytics_test database)
cd saas/frontend && corepack pnpm lint && corepack pnpm typecheck && corepack pnpm test && corepack pnpm build
```

## Status

All 42 endpoints of the front end's contract exist in Laravel: 38 are implemented, 3 partly
implemented and 1 is blocked on integration credentials (details in
[docs/api-contract.md](docs/api-contract.md)). There are no live Amazon, ClickUp, Google Sheets
or AI integrations yet. Real persisted data comes from whatever is loaded into the database;
locally that is the demo seeder. See "Integration workstreams" in
[docs/architecture.md](docs/architecture.md).

**Data Feeder** (sidebar → Data): upload Scale Insights, Sellerboard or other CSV/XLSX
exports with a preview-then-confirm workflow, maintain effective-dated product COGS (used by
Profit) and record Amazon fees an export leaves out, with full import history and audit trail.
Exported-file ingestion and manual entry only; no live Sellerboard or Scale Insights connection.
See [docs/data-feeder.md](docs/data-feeder.md). Security and reporting audit findings:
[docs/audit-2026-10-29.md](docs/audit-2026-10-29.md).
