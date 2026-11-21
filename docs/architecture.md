# Architecture

## Overview

```
Browser ──► Nuxt 4 (SSR + SPA, frontend/)
              │
              │ useApi()
              └──► NUXT_PUBLIC_API_BASE_URL (Laravel, backend/)  Authorization: Bearer <token>
                              │
                              ├── auth:sanctum ─► active ─► permission:<p> ─► Form Request (validation
                              │                                               + client resolution)
                              ├── Controller (thin) ─► Service ─► Support/Reporting (SQL aggregation)
                              └── MySQL / MariaDB
```

- **The contract is `frontend/app/types/api.ts`.** The Laravel API and the UI both follow it.
  The front end started on a mock API; that mock and its demo data were removed on 2 Nov 2026,
  so every screen now shows real, imported data (or an empty state).
- **The front end needs the API**; the backend has no runtime dependency on the front end.
- **Requests are made both server-side (SSR) and in the browser.** Nuxt renders pages on the
  server, so the same bearer token (from the `auth_token` cookie) is sent from Nitro during SSR
  and from the browser afterwards. Browser calls cross origins, so the API enables CORS for the
  configured front-end origins.

## Authentication

**Choice: Laravel Sanctum personal access tokens (bearer tokens).** Sanctum's cookie/session SPA
mode was evaluated first, as the task prefers it, and rejected for the current topology:

| Requirement in this app                                                     | Sanctum SPA (cookies)                                                                  | Sanctum tokens (chosen)                                   |
| --------------------------------------------------------------------------- | -------------------------------------------------------------------------------------- | --------------------------------------------------------- |
| The contract's `LoginResponse` returns `{ token, expiresIn, user }`         | Would change the contract                                                              | Matches as is                                             |
| Nuxt SSR calls the API from the Nitro server                                | Needs session-cookie and XSRF forwarding through Nitro on every request; easy to break | The token is in the request; works the same on both sides |
| Front end and API on different origins (ports locally, maybe domains later) | Needs one registrable domain, `SANCTUM_STATEFUL_DOMAINS`, `SameSite` and CSRF setup    | Plain CORS, no credentials                                |
| Existing client (`useApi`, `useAuth`, 401 → sign out)                       | Rewrite                                                                                | Unchanged                                                 |

**Trade-offs of bearer tokens, and mitigations in place:**

- The token is stored in a JavaScript-readable cookie (`auth_token`), so an XSS bug could steal
  it; an HttpOnly session cookie would not be readable. Mitigations:
  - Review narratives are sanitised on the server with the same allow-list as the client
    (`App\Support\HtmlSanitizer`).
  - Tokens expire: 7 days with "remember me", 12 hours without (`AUTH_TOKEN_TTL_*`).
  - Tokens are hashed in the database and single-device: logout revokes only the token used.
  - Disabling a user or resetting a password revokes all of that user's tokens.
  - Expired tokens are pruned daily.
- The cookie is `Secure` outside development, and login is also throttled per IP with a
  constant-time response for unknown emails (audit A-03, A-05).
- **Recommended hardening once the deployment is fixed:** put the API behind the Nuxt server as
  a backend-for-frontend (BFF). Nitro would hold the token in an HttpOnly, Secure cookie and
  proxy `/api` calls, so no token ever reaches browser JavaScript. Alternatively, serve both
  apps from one registrable domain and switch to Sanctum's SPA cookie mode.

**Flows**

| Flow                     | Endpoint(s)                                                             | Notes                                                                                                                                                                                                    |
| ------------------------ | ----------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Sign in                  | `POST /auth/login`                                                      | Same message for unknown email and wrong password; 5 attempts per minute per email + IP (then 429); disabled → 403; invited (no password yet) cannot sign in                                             |
| Session restore          | `GET /auth/me`                                                          | Returns `AuthUser` with `clients` (accessible client ids) and `preferences` (timezone, default marketplace), which the front end applies on every page                                                   |
| Sign out                 | `POST /auth/logout`                                                     | Revokes the current token                                                                                                                                                                                |
| Forgot / reset password  | `POST /auth/forgot-password`, `POST /auth/reset-password`               | Laravel password broker (hashed, expiring, single-use tokens). The forgot response never reveals whether an account exists. Links point at the front end's `/reset-password` page (`PASSWORD_RESET_URL`) |
| Invitation               | `POST /settings/users/invite`                                           | Creates an `invited` user without a password and sends a set-password link (the reset flow). Setting the password activates the account                                                                  |
| Activation, deactivation | `PATCH /settings/users/:id` with `{ "status": "active" \| "disabled" }` | Backwards-compatible extension of the contract (which only sends `role`). Disabling revokes tokens immediately; a disabled user's in-flight token gets 403 from the `active` middleware                  |

Password policy: at least 10 characters with letters and numbers. In production it also requires
mixed case and a check against known breached passwords (`Password::defaults()` in
`AppServiceProvider`).

## Authorization

Authorization is enforced only on the server. The front end hides what a role cannot use, but
that is a convenience, not security.

1. **Role → permission.** `App\Enums\Role::permissions()` copies `frontend/app/config/permissions.ts`
   exactly, so the UI and the API agree. Each route declares the permission it needs
   (`->middleware('permission:profit.view')`).
2. **Server-only permissions** cover actions the UI exposes without a dedicated permission:
   `products.notes` (adding product notes) and `team.view` (assignee directory). Client viewers
   have neither.
3. **Record-level rules** live in policies and services:
   - reviews: editing needs `reviews.edit`; setting or leaving `approved` needs `reviews.approve`;
     approved sections are locked until moved back to draft;
   - user management (`UserPolicy`): only admins grant, revoke or edit the admin role; nobody
     changes their own role or status; team leads manage only people who share one of their
     clients, and can only invite people to clients they themselves have.

| Role          | Pages (from the UI map)                                                       | Writes allowed                                                                                                                                        |
| ------------- | ----------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------- |
| Admin         | everything                                                                    | everything; sees all clients; the only role that edits agency-wide alert rules (`alerts.rules`)                                                       |
| Team lead     | everything except creating clients                                            | alerts, reviews (edit and approve), workspace, notes, goals, targets, users of their clients, Data Feeder (confirm imports, COGS, fees), connections (blocked) |
| Analyst       | everything except Settings › Users, Clients and Goals                         | alerts, review edits (no approval), workspace, notes, targets, Data Feeder uploads and previews (not confirm, COGS or fees)                                    |
| Client viewer | Overview, Reviews, Sales, Ads, Products, Launches, Target Planner (read-only, no net profit), Ops, Forecast, Alerts, Ask | own profile and notification preferences only                                                                                                         |

Client viewers have no Data Feeder access (costs and fees are internal).

### Ambiguous rules resolved here (please confirm)

1. **Admins see every client**, even without an explicit assignment. The mock's admin is assigned
   to all clients; in the API, admin means agency owner.
2. **Profile and notification settings are self-service for every role**, including client viewers.
   The UI hides the Settings page from them, but a person's own profile is not privileged data.
3. **`GET /team/members` returns `[]` to client viewers**, so staff contact details are not exposed
   to clients. The UI only uses the list for assigning work, which client viewers cannot do.
4. **`GET /settings` returns `users: []` without `settings.users`.** Analysts do not see the user
   list.
5. **Alert rules are agency-wide**, not per client, as in the mock. Since 29 Oct only admins
   (who see every client) may change them; team leads and analysts still manage alerts.
6. **Owners and assignees are display names in the contract.** The API resolves a name to an
   active staff member with access to the client and rejects unknown or ambiguous names with 422.
   Switching the contract to user ids is recommended.
7. **The review approval lock**: an approved section cannot be edited until someone with
   `reviews.approve` moves it back.

## Tenant isolation

The **client** is the tenant boundary. Every reporting and collaboration table has `client_id`.

- Every client-scoped request carries `?client=<slug>`. `ClientScopedRequest::client()` →
  `App\Support\Tenancy\ClientAccess` resolves it and throws **403** unless the user may access
  that client. **Unknown** client ids get the same 403, so ids cannot be probed.
- Records addressed by id (alerts, tasks, products, ASINs in paths or in `?asin=`) are always
  looked up **inside the resolved client**. Another client's id is therefore "not found" (404)
  or silently ignored (bulk alert ids, ASIN filters), never read or changed.
- Assignees, goal marketplaces and invitation client lists are validated against the client.
- `TenantIsolationTest` covers URL parameters, query parameters, ids in paths and ids in bodies.

## Data model

```
marketplaces (US, UK, CA, AU · currency · usd_rate)
clients ─┬─ client_marketplaces
         ├─ client_user ── users (role, status, timezone, default_marketplace, notification_prefs)
         ├─ products (parent + child ASINs) ─┬─ product_marketplaces (price, bsr)
         │                                   ├─ daily_product_metrics  ◄── fact table for analytics
         │                                   ├─ product_review_stats, listing_issues, product_notes
         │                                   └─ inventory_snapshots
         ├─ ad_campaigns ─ ad_groups ─ ad_targets ─ ad_search_terms
         │       └─ ad_campaign_products     ad_target_daily_metrics, ad_search_term_daily_metrics
         ├─ fba_capacity, inbound_shipments, account_health_snapshots
         ├─ monthly_goals
         ├─ target_plans ─┬─ target_periods ── target_values
         │                └─ target_changes (append-only audit), target_notes
         ├─ alerts (fingerprint, owner_id → users) ── alert_rules (agency-wide)
         ├─ review_documents ─ review_sections ─┬─ review_section_versions
         │                                       └─ review_comments (threaded)
         ├─ workspace_tasks, marketplace_notes, activity_logs, ask_queries
         ├─ shopify_daily_metrics, shopify_period_costs (Shopify store reporting)
         └─ data_connections, sync_runs
personal_access_tokens, password_reset_tokens (auth)
```

- **Money** is `DECIMAL(14,2)` in the marketplace's local currency. Aggregation runs in SQL on
  decimals, and USD roll-ups multiply by `marketplaces.usd_rate` at query time. Ratios use
  `DECIMAL(6,4)`. The precision tests check that 100.10 + 200.20 + 0.30 = 300.60 exactly.
- **Dates and times.** Metric dates are `DATE` in the marketplace's reporting day, matching the
  contract. Timestamps are stored in UTC (`APP_TIMEZONE=UTC`) and serialised as ISO 8601 `Z`.
  The user's timezone (`users.timezone`) is returned in `AuthUser.preferences` and applied by
  the front end for display.
- **Idempotent ingestion.** Every fact table has a natural unique key: product, marketplace and
  date; target and date; term and date; product, marketplace and snapshot date; client and
  external id for campaigns and shipments. Integrations upsert on those keys, so retries never
  duplicate. Alerts carry a `fingerprint` (rule, subject, week).
- **No demo data.** `DatabaseSeeder` loads reference data only. Databases seeded before 2 Nov
  2026 can drop the old demo clients (flagged `clients.is_demo`) and users with
  `php artisan app:purge-demo-data`; the first admin comes from `php artisan app:create-admin`.
- **Roles and permissions are code, not tables.** There are four fixed roles mirroring the front
  end, and storing them in the database would let the two drift apart.

## How the analytics are computed

`App\Support\Reporting` is a PHP port of the mock's query layer:

- `Period`: preset, comparison and last-year ranges, and Thursday-start week buckets. It is a
  line-by-line port of `shared/utils/period.ts`, with parity unit tests.
- `ReportQuery`: the parsed `ListQuery`: client, marketplace scope (falls back to ALL like the
  mock), currency (local, or USD for ALL), ranges, ASIN filter (parents expand to children),
  sort and paging.
- `MetricsRepository`: SQL `SUM`s grouped by nothing, day, ASIN, marketplace or ASIN ×
  marketplace. Marketplace-level questions (totals, by day, by marketplace) for a client with
  imported daily totals read `marketplace_daily_metrics` (one source per marketplace day, by
  `data_feeder.daily_source_priority`); per-ASIN questions read `daily_product_metrics`. The two
  are never added together.
- `Facts`: derived metrics with the mock's exact formulas (TACoS, ACoS, ROAS, CPC, CTR,
  conversion, session-weighted Buy Box, AOV, ad share, contribution and margin).
- Services build each response, mirroring the mock's builders: Overview, Sales, Advertising,
  Products, Inventory, Forecast, Profit, Launches, Alerts, Reviews, Ask, Workspace, Settings.

**Anchor date.** Period presets anchor on the latest day with complete data across the client's
marketplaces (the earliest "latest day"). `GET /meta` reports this per marketplace across the
user's clients. Without `from`/`to`, the API defaults to the latest complete Thu→Wed bi-week, as
the mock does.

**Derived rather than invented.** Where the mock generated content at random, the API derives it
from data or leaves it empty:

- the overview checklist comes from the weekly review's state;
- alerts come from rules evaluated over the data (`alerts:evaluate`, hourly);
- review first drafts come from a template filled with the section's numbers ("System draft");
- the workspace activity feed records real actions.

Errors from the API use the h3 shape, `{ statusCode, statusMessage, message, errors? }`,
and the HTTP reason phrase carries the message, which `friendlyError()` shows. A 401 still signs
the user out.

## Target Planner

Monthly targets per client and marketplace scope (a marketplace or `ALL`), split into performance
periods and tracked against actual reporting data. Page: `/targets` (sidebar › Performance ›
Target Planner); API: `/targets/*` ([api-contract.md](api-contract.md)).

```
TargetController ─► TargetPlanService (plans, values, history; DB transactions)
                 └► TargetPerformanceService ─► MetricsRepository::byDay (live actuals)
                                              └► Support/Targets/Pacing + PeriodSchedule (pure math)
```

**Tables.** `target_plans` (client, marketplace, year, month, currency, `period_end_days`, notes,
created/updated by; unique client + marketplace + year + month) · `target_periods` (plan, number,
start, end; unique plan + number) · `target_values` (plan, period, metric, `DECIMAL(18,4)` value,
created/updated by; unique period + metric) · `target_changes` (append-only: action, period,
metric, old value, new value, reason, user, time) · `target_notes`. Targets never touch the fact
tables, so editing a target cannot change an actual. Every write runs in one transaction (updates
lock the plan row); the unique keys stop duplicate plans and values.

**Periods.** `config/targets.php › period_end_days` (default `[10, 20]`) gives 1–10, 11–20,
21–end: 10/10/10 for 30 days, 10/10/11 for 31, 10/10/8 or 10/10/9 in February. A plan stores its
own boundaries when it is created (the API accepts custom `periodEndDays`), so changing the
default never rewrites existing plans. Changing the boundaries of an existing plan is not
supported.

**Metrics** (`App\Enums\TargetMetric`, using `Support\Reporting\Facts`): sales, units, orders,
ad spend and ad sales are sums of the facts; ACOS = ad spend ÷ ad sales; TACoS = ad spend ÷
sales; net profit = the Profit page's contribution margin (sales − referral − FBA − storage − ad
spend − refunds − COGS). Seeing or planning net profit needs `profit.view`.

**Actuals.** `MetricsRepository::byDay` over the elapsed days of the month, with the reporting
engine's rules: imported marketplace totals when the client has any (one source per market and
day, by priority), otherwise per-ASIN facts, never both; `ALL` sums the client's marketplaces in
USD at the fixed rates when there are several. Actuals are read on every request, so a Data
Feeder import shows up immediately.

**Elapsed days.** `asOf` = the earlier of yesterday in the client's timezone (`clients.timezone`;
today is still in progress) and the last day with data across the selected marketplaces. Elapsed
days of a period = days from its start to `min(end, asOf)`. Future days and days not yet imported
are never elapsed; a period the calendar has reached without any data is `awaiting_data`.

**Formulas** (`Support\Targets\Pacing`, mirrored in `frontend/shared/utils/targets.ts` with the
same test vectors on both sides). Achievements are fractions (1.2 = 120 %).

| Figure                | Additive metrics                                                                       |
| --------------------- | -------------------------------------------------------------------------------------- |
| Achievement           | actual to date ÷ target                                                                |
| Remaining             | max(target − actual, 0)                                                                |
| Required daily        | remaining ÷ remaining days (null when none remain)                                     |
| Current daily average | actual ÷ elapsed days (null before the first elapsed day)                              |
| Projected final       | current daily average × total days                                                     |
| Projected achievement | projected ÷ target                                                                     |
| Expected to date      | target × elapsed ÷ total days (month: Σ period target × period elapsed ÷ period days) |
| Variance              | actual − expected to date                                                              |

The monthly target is the sum of the period targets, only when every period has one. Zero
targets give no percentages (no division by zero); negative targets (planned losses, net profit
only) are simply met or missed.

Ratios are recomputed from their summed numerator and denominator, never summed or averaged by
day: actual = Σ ad spend ÷ Σ ad sales (or sales); variance = actual − target in ratio points;
projected = the ratio to date; required ratio = (target × projected denominator − numerator to
date) ÷ remaining projected denominator, floored at 0. The monthly ratio target is the period
targets weighted by the denominator's period targets when they all exist, otherwise by period
length.

**Status** (thresholds in `config/targets.php`). Higher-is-better metrics compare the projected
final with the target: ≥ 105 % ahead, ≥ 95 % on track, ≥ 70 % behind, else at risk; reaching the
target, or a finished period at 100 %, is achieved. ACOS/TACoS compare the actual ratio with the
ceiling: ≤ 95 % ahead, ≤ 100 % on track, ≤ 110 % behind. Ad spend is a budget: within ± 5 % of
the target (projected) on track, ± 15 % behind, beyond that at risk (over- or under-spending).
Periods and the month take the sales status when sales has a target, else the worst metric.
Colors: green ahead/achieved, blue on track, amber behind, red at risk.

**Permissions.** `targets.view` (admin, team lead, analyst, client viewer) and `targets.manage`
(admin, team lead, analyst). Client viewers are read-only and never see net profit. Tenant
isolation as everywhere: `?client=` is resolved by `ClientAccess` and plan ids are looked up
inside that client.

**Mock mode.** `NUXT_PUBLIC_TARGET_PLANNER_MOCK=true` serves the `/targets` calls from
`frontend/app/utils/targetsMock.ts` (in-memory sample targets and actuals, same math and shapes,
reset on reload). Sign-in, clients and every other page still use the API, because the app-wide
mock was removed on 2 Nov.

**Not included yet.** `ALL` plans are independent of per-marketplace plans (no automatic roll-up
of targets); copying does not convert currencies; plans cannot be deleted; period boundaries of
an existing plan cannot be edited; the Overview's goal pacing still uses Settings › Goals
(`monthly_goals`), a separate, older feature.

## Data Feeder

Manual data entry and exported-file ingestion; full rules in [data-feeder.md](data-feeder.md).

```
Upload ─► UploadInspector (size, signature, UTF-8, zip-bomb, macros) ─► private storage
       ─► SheetReader (OpenSpout, streaming, formulas flagged, never evaluated)
       ─► header detection + alias auto-mapping (config/data_feeder.php)
Preview ─► ValueParser per mapped cell ─► natural key ─► in-file duplicates
        ─► compare with stored facts (identical / conflict) ─► import_rows    (nothing reportable)
Confirm ─► preview fingerprint check ─► transaction, row locks, re-check ─► fact tables + audit
```

| Table                           | Holds                                                                                                                            |
| ------------------------------- | -------------------------------------------------------------------------------------------------------------------------------- |
| `import_batches`, `import_rows` | Batch metadata, mapping version, counts; per-row outcome, parsed values, source cells, errors                                    |
| `marketplace_daily_metrics`     | Scale Insights–style marketplace daily totals (unique client + source + market + date)                                           |
| `marketplace_period_metrics`    | Sellerboard-style marketplace period totals (unique client + source + market + period)                                           |
| `product_costs`                 | Effective-dated unit costs; corrections supersede, `active_key` keeps one active version per product, marketplace scope and date |
| `amazon_fee_entries`            | Versioned manual fees (`root_id`, `version`, `status` active, superseded or void)                                                |
| `audit_events`                  | Actor, time, subject, before/after for imports, costs and fees                                                                   |

Imported facts carry their own market code (any Amazon market, e.g. DE, SE), wider than the
dashboard's US/UK/CA/AU. **Reporting integration:** effective-dated COGS feeds Profit.
Imported marketplace totals and manual fees are stored with provenance but not mixed into the
per-ASIN dashboard figures until the source-precedence decisions are made (data-feeder.md).

## Integration workstreams (not implemented)

These need credentials, contracts or business decisions that are not available yet. The schema
already has the tables and idempotency keys they will write to.

| Workstream                       | Fills                                                                                                                                                                                                                          | Needs                                                                                       |
| -------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------------- |
| Amazon SP-API                    | `products`, `product_marketplaces`, `daily_product_metrics` (orders, traffic, fees, refunds), `inventory_snapshots`, `inbound_shipments`, `fba_capacity`, `account_health_snapshots`, `listing_issues`, `product_review_stats` | LWA app credentials per region, seller authorisation (OAuth), report schedules, fee mapping |
| Amazon Ads API                   | `ad_*` tables, ad columns of `daily_product_metrics`                                                                                                                                                                           | Ads API client, profile ids per marketplace, report pipeline                                |
| Google Sheets                    | COGS (`daily_product_metrics.cogs`), goals import                                                                                                                                                                              | Service account or OAuth, the sheet layout                                                  |
| ClickUp                          | `workspace_tasks` sync, "Create ClickUp task", alert channel `clickup`                                                                                                                                                         | API token, list mapping per client                                                          |
| Notifications                    | Slack and email for alert rules, digests, review events                                                                                                                                                                        | Slack app or webhook, mail provider (`MAIL_*`)                                              |
| AI (Ask the Data, review drafts) | Ask: OpenAI (`App\Services\Ask\OpenAiAskModel`, active with `OPENAI_API_KEY`, model `OPENAI_MODEL`; it only words answers from figures the API computed). Review drafts: replace the templates                                                                                                                                                                    | Model provider decision, prompt and grounding design, data-access guardrails                |
| Data connections (OAuth)         | `POST /settings/connections/:id/reconnect` (501 today), `data_connections`, `sync_runs`                                                                                                                                        | All of the above                                                                            |
| FX rates                         | Daily rates instead of fixed `marketplaces.usd_rate`                                                                                                                                                                           | Rate source                                                                                 |

Each sync job should record a `sync_runs` row with `data_through`, so `GET /meta` freshness and
`lastSyncAt` reflect real syncs. Today they fall back to the latest metric date.
