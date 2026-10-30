# Architecture

## Overview

```
Browser ──► Nuxt 4 (SSR + SPA, frontend/)
              │
              │ useApi(): NUXT_PUBLIC_USE_MOCKS ?
              ├── true  ──► /api/mock/**  (Nitro routes in the same Nuxt server, seeded demo data)
              └── false ──► NUXT_PUBLIC_API_BASE_URL (Laravel, backend/)  Authorization: Bearer <token>
                              │
                              ├── auth:sanctum ─► active ─► permission:<p> ─► Form Request (validation
                              │                                               + client resolution)
                              ├── Controller (thin) ─► Service ─► Support/Reporting (SQL aggregation)
                              └── MySQL / MariaDB
```

- **The contract is `frontend/app/types/api.ts`.** The mock server, the Laravel API and the UI all
  follow it. The backend did not invent a new API: paths, query parameters, bodies and response
  shapes match the mock, and a contract test (`backend/tests/Feature/MockContractTest.php`)
  compares real responses with captured mock responses, key by key and type by type.
- **The two apps are independent.** The front end can run without the backend (mocks), and the
  backend has no runtime dependency on the front end.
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
| Team lead     | everything except creating clients                                            | alerts, reviews (edit and approve), workspace, notes, goals, users of their clients, Data Feeder (confirm imports, COGS, fees), connections (blocked) |
| Analyst       | everything except Settings › Users, Clients and Goals                         | alerts, review edits (no approval), workspace, notes, Data Feeder uploads and previews (not confirm, COGS or fees)                                    |
| Client viewer | Overview, Reviews, Sales, Ads, Products, Launches, Ops, Forecast, Alerts, Ask | own profile and notification preferences only                                                                                                         |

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
         ├─ alerts (fingerprint, owner_id → users) ── alert_rules (agency-wide)
         ├─ review_documents ─ review_sections ─┬─ review_section_versions
         │                                       └─ review_comments (threaded)
         ├─ workspace_tasks, marketplace_notes, activity_logs, ask_queries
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
- **Demo data never reaches production.** `DatabaseSeeder` only runs `DemoSeeder` when `APP_ENV`
  is `local` or `testing` and `SEED_DEMO_DATA=true`; `DemoSeeder` also refuses production
  outright. Demo clients are flagged `clients.is_demo`.
- **Roles and permissions are code, not tables.** There are four fixed roles mirroring the front
  end, and storing them in the database would let the two drift apart.

## How the analytics are computed

`App\Support\Reporting` is a PHP port of the mock's query layer:

- `Period`: preset, comparison and last-year ranges, and Thursday-start week buckets. It is a
  line-by-line port of `shared/utils/period.ts`, with parity unit tests.
- `ReportQuery`: the parsed `ListQuery`: client, marketplace scope (falls back to ALL like the
  mock), currency (local, or USD for ALL), ranges, ASIN filter (parents expand to children),
  sort and paging.
- `MetricsRepository`: SQL `SUM`s over `daily_product_metrics`, grouped by nothing, day, ASIN,
  marketplace or ASIN × marketplace.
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

## Mock-to-real switching

`useApi()` already chose the base URL from `NUXT_PUBLIC_USE_MOCKS`. The changes made to connect
the front end to Laravel were deliberately small:

- `frontend/.env.example` documents `NUXT_PUBLIC_API_BASE_URL` (for example
  `http://127.0.0.1:8001/api`).
- The login page shows API errors (wrong password, disabled account, rate limit), and hides
  Google sign-in when mocks are off (no OAuth integration yet).
- The "dev role" preview only exists in mock mode. Against the API, a stale `dev_role` cookie
  is ignored, so the UI never shows a role the server does not enforce.
- After `GET /meta`, the client filter falls back to the first client the user can access
  (the hard-coded default `wavesrx` may not be one of them).
- New pages: `/forgot-password` and `/reset-password` (used by reset and invitation emails),
  plus matching mock routes so mock mode keeps working.

Errors from the API use the mock's (h3) shape, `{ statusCode, statusMessage, message, errors? }`,
and the HTTP reason phrase carries the message, which `friendlyError()` shows. A 401 still signs
the user out.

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
| AI (Ask the Data, review drafts) | Replace the rule-based `AskService` and the template drafts                                                                                                                                                                    | Model provider decision, prompt and grounding design, data-access guardrails                |
| Data connections (OAuth)         | `POST /settings/connections/:id/reconnect` (501 today), `data_connections`, `sync_runs`                                                                                                                                        | All of the above                                                                            |
| FX rates                         | Daily rates instead of fixed `marketplaces.usd_rate`                                                                                                                                                                           | Rate source                                                                                 |

Each sync job should record a `sync_runs` row with `data_through`, so `GET /meta` freshness and
`lastSyncAt` reflect real syncs. Today they fall back to the latest metric date.
