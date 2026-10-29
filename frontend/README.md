# ZONALYTICS: Amazon reporting dashboard (front end)

Multi-client Amazon business reporting for agency teams: sales, advertising, products, inventory,
forecasting, profit, launches, weekly/monthly reviews, alerts, Ask the Data and a team workspace.

This is the **front end** of the ZONALYTICS monorepo. The Laravel API lives in [`../backend`](../backend)
and the shared docs in [`../docs`](../docs). Every screen can run on realistic mock data served by
Nuxt server routes, or on the real API; switching is one environment variable, with no page or
component changes.

> The product name lives in one place: `app/config/app.ts` (`APP_CONFIG.name`). The first client is **Waves RX**;
> two demo clients (Northwind Home, Kestrel Outdoors) prove the multi-client switcher.

---

## Quick start

Requirements: **Node 22+** (tested on 24) and **pnpm**, available through Corepack (bundled with Node).

```bash
corepack pnpm install
corepack pnpm dev
```

Open <http://localhost:3000>. In mock mode, sign in with **any** email and password (or "Sign in with
Google"). Against the real API, sign in with a real account (see [`../docs/setup.md`](../docs/setup.md)).

If `pnpm` is installed globally (`corepack enable`), drop the `corepack` prefix.

### Scripts

| Script                        | What it does                                     |
| ----------------------------- | ------------------------------------------------ |
| `pnpm dev`                    | Dev server with hot reload on port 3000          |
| `pnpm build`                  | Production build (`.output/`)                    |
| `pnpm preview`                | Serve the production build locally               |
| `pnpm typecheck`              | `vue-tsc` over app and server (strict mode)      |
| `pnpm lint` / `pnpm lint:fix` | ESLint (`@nuxt/eslint` + Prettier compatibility) |
| `pnpm format`                 | Prettier on the whole repo                       |

### Environment variables

Copy `.env.example` to `.env`.

| Variable                   | Default   | Meaning                                                                                                              |
| -------------------------- | --------- | -------------------------------------------------------------------------------------------------------------------- |
| `NUXT_PUBLIC_USE_MOCKS`    | `true`    | `true`: all requests go to the built-in mock API at `/api/mock`. `false`: requests go to `NUXT_PUBLIC_API_BASE_URL`. |
| `NUXT_PUBLIC_API_BASE_URL` | _(empty)_ | Base URL of the Laravel API including `/api`, e.g. `http://127.0.0.1:8001/api`. Used only when mocks are off.        |

When mocks are on, the top bar shows a small **Demo data** badge.

---

## Tech stack

Nuxt 4 · TypeScript (strict) · Nuxt UI 4 + Tailwind CSS 4 · Pinia · VueUse · Apache ECharts via
`vue-echarts` · dayjs (utc, timezone, isoWeek) · TanStack Table (through Nuxt UI's `UTable`) ·
ESLint + Prettier · pnpm.

---

## Folder structure

```
app/
  assets/css/main.css      Tailwind + design tokens (brand scale, surfaces, metric and chart colours, print, reduced motion)
  app.config.ts            Nuxt UI colour mapping (primary = brand, neutral = slate…)
  app.vue · error.vue      Root and the global 404 / error page
  components/
    charts/                BaseChart (the only ECharts wrapper), TrendChart, ComboChart, WaterfallChart, GaugeChart, Sparkline
    kpi/                   KpiCard, DeltaBadge
    tables/                DataTable (sort, expand, column chooser, CSV, sticky column, paging)
    filters/               FilterBar, MarketplaceSwitch, PeriodPicker, CompareSelect, ProductMultiSelect
    layout/                Sidebar pieces, AppTopBar, UserMenu, ExportMenu, SidePanel, PresentModeShell…
    common/                PageHeader, SectionCard, StatusChip, SeverityDot, Empty/Error/Skeleton states, CommentThread, RichTextEditor
    overview/ sales/ ads/ products/ ops/ forecast/ launches/ reviews/ alerts/ ask/ workspace/ settings/
  composables/             useApi, useAuth, useCan, useFilters (URL sync, meta), one per domain (useOverview, useSales…)
  config/                  app.ts (name, marketplaces), permissions.ts (roles → permissions), navigation.ts
  layouts/                 default.vue (app shell), auth.vue (login)
  middleware/auth.global.ts
  pages/                   One file per route (see the sidebar), plus /dev/components (dev-only gallery)
  stores/                  auth, filters, ui (Pinia)
  types/api.ts             THE API CONTRACT: every request and response type
  utils/                   format.ts (money, %, dates), chart/table helpers, sanitize.ts, errors.ts
server/
  api/mock/**              Mock endpoints mirroring the real API, one file per endpoint
  utils/mock/              Seeded data generators (catalog, daily engine, ads, inventory, alerts, content…)
shared/utils/period.ts     Period maths shared by the app and the mock server
```

Components are auto-imported by file name (`KpiCard`, `DataTable`…), without folder prefixes.

---

## How the API layer works

```
page → useSales() → useFilteredFetch() → useApiFetch() → useApi() ──► /api/mock/sales      (mocks on)
                     adds client, marketplace,              $fetch      └► {API_BASE_URL}/sales (mocks off)
                     from, to, compare, asin                + Bearer token from the auth_token cookie
```

- **`useApi()`** (`app/composables/useApi.ts`): typed `get/post/put/patch`. Picks the base URL from
  `NUXT_PUBLIC_USE_MOCKS`, sends `Authorization: Bearer <token>`, and signs the user out on `401`.
- **`useApiFetch()`**: reactive GET (refetches when path or query change), with SSR and request
  de-duplication. It keeps the previous data on screen while a new filter combination loads.
- **Domain composables** (`useOverview`, `useSales`, `useAdvertising`, `useProducts`, `useInventory`,
  `useProfit`, `useLaunches`, `useForecast`, `useAlerts`, `useReviews`, `useWorkspace`,
  `useSettings`, `useAsk`): each returns `{ data, pending, error, refresh }`. Mutations live in
  matching `use…Actions()` helpers.
- **`app/types/api.ts` is the contract.** The mock server is typed against it, so anything the UI
  needs is guaranteed to exist in the types the backend must implement.

### Global filters and URLs

`stores/filters.ts` holds client, marketplace, period preset and offset (or a custom range),
comparison mode and ASINs. `useFiltersUrlSync()` keeps them in the query string, so every view can be
shared and reloaded, for example:

```
/sales?mp=CA&period=month&offset=1&compare=last_year&asin=B0Q3P79463
```

Period presets anchor on the latest complete data day from `GET /meta`. The default is the latest
complete **Thursday → Wednesday bi-week**.

### How the mocks work

- **Seeded**: every number is a pure function of (client, marketplace, ASIN, day). The same filters
  always return the same data, and nothing is stored.
- **Catalog**: 40 Waves RX ASINs (14 parent families plus 2 standalone) across epoxy resin,
  adhesives, pigments, molds and tools, with prices per marketplace in USD, GBP, CAD and AUD.
- **3 years of daily data** per marketplace, with weekly seasonality, Prime Day, October deal days,
  a Black Friday / Q4 spike, ~22 % yearly growth and launch ramps. Selecting all marketplaces converts
  money to USD with fixed FX rates.
- **Deliberate anomalies** that drive alerts and stories: a UK hero-kit stockout, a 3-day US listing
  suppression, runaway CA ad spend (TACoS spike), an AU Buy Box loss, a US deal spike, and an AU
  out-of-stock.
- **Ads**: 65 campaigns (Sponsored Products, Brands and Display) → ad groups → targets → search
  terms. Campaign spend reconciles exactly with ASIN-level ad spend.
- **Inventory, FBA capacity, shipments, account health, fees, COGS, forecasts, launches, alerts,
  rules, review narratives, workspace tasks and settings** are generated from the same data.
- Every mock route waits **200–500 ms** so loading states are visible.
- **Edits** (assign/snooze alerts, review status, task moves, goals, notes…) persist **in memory**
  until the dev server restarts.

### Switching to the real backend

The Laravel API in `../backend` implements the endpoints below (status per endpoint in
[`../docs/api-contract.md`](../docs/api-contract.md)).

1. Start the API (`php artisan serve --host=127.0.0.1 --port=8001` in `../backend`).
2. Set `NUXT_PUBLIC_USE_MOCKS=false` and `NUXT_PUBLIC_API_BASE_URL=http://127.0.0.1:8001/api`.
3. The API accepts `Authorization: Bearer <token>`, answers `401` when the token is invalid (the app
   then signs out) and allows the origins in its `CORS_ALLOWED_ORIGINS`.

The mock routes stay in the build but are never called when mocks are off.

---

## Authentication and roles

With the real API, authentication, roles and client access are enforced by the server (Laravel
Sanctum bearer tokens; see [`../docs/architecture.md`](../docs/architecture.md)). The UI checks
below only decide what to show.

- `/login` calls `POST /auth/login` (the mock accepts any input) and shows the API's error message on failure.
  `/forgot-password` and `/reset-password` handle password resets and invitations. The token is stored in the `auth_token`
  cookie (7 days) and the user in `stores/auth.ts`. `GET /auth/me` restores the session on reload.
- `middleware/auth.global.ts` redirects signed-out users to `/login?redirect=…` and blocks pages the
  current role cannot see.
- Roles: **admin, team lead, analyst, client viewer**. Permissions live in
  `app/config/permissions.ts` and are checked with `useCan('profit.view')` or
  `usePermissions().can()`. For example, client viewers cannot open Profit, Team Workspace or
  Settings, and analysts cannot manage users, clients or goals.
- **Switch role** in the user menu previews the UI as another role. It exists only in mock mode;
  against the real API the server's role always applies.

---

## Design system

- One brand accent: the `--color-brand-*` scale in `app/assets/css/main.css`, mapped to Nuxt UI's
  `primary` in `app.config.ts`. Change the scale to re-skin the app.
- Slate neutrals, white cards with subtle borders, Inter with tabular numbers everywhere.
- Semantic metric colours (`--metric-positive/negative/warning/neutral`) and chart colours
  (`--chart-*`), all redefined for dark mode. Charts read these tokens at runtime.
- "Lower is better" metrics (ACoS, TACoS, CPC, refunds) invert the good/bad colouring. Changes always
  show an arrow too, so colour is never the only signal.
- Formatting helpers in `app/utils/format.ts`: `formatMoney`, `formatPercent`, `formatCompact`,
  `formatNumber`, `formatDate` (user timezone, default `Asia/Dhaka`), `formatPeriod`
  ("Oct 8 – Oct 21, 2026").

### Responsive and accessible

- 360 px to 1920 px+. Below 1024 px the sidebar becomes a drawer; below 1280 px the filters collapse
  into a summary button with a side panel. Tables scroll horizontally with a sticky first column, and
  tab bars scroll instead of truncating.
- "Skip to content" link, visible focus rings, ARIA labels on every icon button, screen-reader
  summaries on charts, keyboard alternatives for drag and drop (task menus), and arrow-key navigation
  for the marketplace switch and present mode.
- Honours `prefers-reduced-motion` (CSS transitions and chart animations).

### Export and present

- **Export menu** (top bar): PDF via the browser print dialog (print stylesheet included), one PNG
  with every chart on the page, and CSV of any table on the page.
- **Present**: full screen, sidebar and filters hidden, larger type, ←/→ to move between sections,
  Esc to exit.

---

## API endpoints the backend must implement

Paths are relative to `NUXT_PUBLIC_API_BASE_URL`. Response types are in `app/types/api.ts`.

**Common filter params** (`ListQuery`), sent by every analytics endpoint:
`client`, `marketplace` (`ALL | US | UK | CA | AU`), `from`, `to` (`YYYY-MM-DD`),
`compare` (`previous | last_year | none`), and optionally `asin` (comma-separated parent or child
ASINs; a parent expands to its children). List endpoints also accept `page`, `pageSize` and
`sort` (`field:asc|desc`).

### Auth and app bootstrap

| Method | Path                | Query / body            | Response type                                           |
| ------ | ------------------- | ----------------------- | ------------------------------------------------------- |
| POST   | `/auth/login`       | body `LoginRequest`     | `LoginResponse`                                         |
| GET    | `/auth/me`          | Bearer token            | `MeResponse`                                            |
| POST   | `/auth/logout`      | Bearer token            | `{ ok: true }`                                          |
| GET    | `/meta`             | n/a                     | `MetaResponse` (clients, data freshness, `dataThrough`) |
| GET    | `/products/options` | `client`, `marketplace` | `ProductOption[]`                                       |
| GET    | `/team/members`     | n/a                     | `TeamMembersResponse`                                   |

### Analytics

| Method | Path                        | Query / body                                                                               | Response type           |
| ------ | --------------------------- | ------------------------------------------------------------------------------------------ | ----------------------- |
| GET    | `/overview`                 | common                                                                                     | `OverviewResponse`      |
| GET    | `/sales`                    | common + `granularity` (`day \| week \| month`)                                            | `SalesResponse`         |
| GET    | `/sales/asins`              | common + `page`, `pageSize`, `sort`                                                        | `SalesAsinsResponse`    |
| GET    | `/advertising`              | common                                                                                     | `AdvertisingResponse`   |
| GET    | `/advertising/campaigns`    | common + `page`, `pageSize`, `sort`, `status`, `type`, `minSpend`, `search`                | `CampaignsResponse`     |
| GET    | `/advertising/ad-groups`    | as campaigns + `campaignId`                                                                | `AdGroupsResponse`      |
| GET    | `/advertising/targets`      | as campaigns + `campaignId`                                                                | `TargetsResponse`       |
| GET    | `/advertising/search-terms` | as campaigns + `campaignId` (no `status`)                                                  | `SearchTermsResponse`   |
| GET    | `/products`                 | common + `search`, `page`, `pageSize`, `sort` (`sales\|units\|margin\|rating\|price\|bsr`) | `ProductsResponse`      |
| GET    | `/products/:asin`           | common                                                                                     | `ProductDetailResponse` |
| POST   | `/products/:asin/notes`     | `client`; body `CreateNoteRequest`                                                         | `ProductNote`           |
| GET    | `/inventory`                | common + `status` (comma list of `StockHealth`), `sort`                                    | `InventoryResponse`     |
| GET    | `/forecast`                 | common                                                                                     | `ForecastResponse`      |
| GET    | `/profit`                   | common + `sort`                                                                            | `ProfitResponse`        |
| GET    | `/launches`                 | common                                                                                     | `LaunchesResponse`      |
| GET    | `/launches/:asin/curve`     | common                                                                                     | `LaunchCurveResponse`   |

### Alerts

| Method | Path                | Query / body                                                                                                   | Response type        |
| ------ | ------------------- | -------------------------------------------------------------------------------------------------------------- | -------------------- |
| GET    | `/alerts`           | common + `severity`, `source`, `status`, `owner` (comma lists; `owner=unassigned` allowed), `page`, `pageSize` | `AlertsResponse`     |
| PATCH  | `/alerts/:id`       | `client`; body `AlertUpdateRequest`                                                                            | `AlertItem`          |
| POST   | `/alerts/bulk`      | `client`; body `AlertBulkRequest`                                                                              | `AlertItem[]`        |
| GET    | `/alerts/rules`     | n/a                                                                                                            | `AlertRulesResponse` |
| PUT    | `/alerts/rules/:id` | body `AlertRule` (create or update)                                                                            | `AlertRule`          |

### Reviews and Ask the Data

| Method | Path                                   | Query / body                                          | Response type            |
| ------ | -------------------------------------- | ----------------------------------------------------- | ------------------------ |
| GET    | `/reviews/:type` (`weekly \| monthly`) | common (monthly always covers a whole calendar month) | `ReviewDocument`         |
| PATCH  | `/reviews/:type/:marketplace`          | common; body `ReviewSectionUpdate`                    | `ReviewSection`          |
| POST   | `/ask`                                 | common; body `AskRequest`                             | `AskResponse`            |
| GET    | `/ask/suggestions`                     | n/a                                                   | `AskSuggestionsResponse` |

### Team workspace

| Method | Path                            | Query / body                       | Response type       |
| ------ | ------------------------------- | ---------------------------------- | ------------------- |
| GET    | `/workspace`                    | `client`, `marketplace`            | `WorkspaceResponse` |
| PATCH  | `/workspace/tasks/:id`          | `client`; body `TaskUpdateRequest` | `WorkspaceTask`     |
| PUT    | `/workspace/notes/:marketplace` | `client`; body `{ body: string }`  | `MarketplaceNote`   |

### Settings

| Method | Path                                  | Query / body                        | Response type       |
| ------ | ------------------------------------- | ----------------------------------- | ------------------- |
| GET    | `/settings`                           | `client`                            | `SettingsResponse`  |
| PUT    | `/settings/profile`                   | body `UpdateProfileRequest`         | `UserProfile`       |
| POST   | `/settings/users/invite`              | body `InviteUserRequest`            | `TeamMember`        |
| PATCH  | `/settings/users/:id`                 | body `{ role: Role }`               | `TeamMember`        |
| POST   | `/settings/clients`                   | body `CreateClientRequest`          | `Client`            |
| POST   | `/settings/connections/:id/reconnect` | n/a                                 | `DataConnection`    |
| PUT    | `/settings/goals`                     | `client`; body `UpdateGoalsRequest` | `MonthlyGoal[]`     |
| PUT    | `/settings/notifications`             | body `NotificationPrefs`            | `NotificationPrefs` |

### Not in the contract yet (UI only today)

These actions work in the UI but do not call an API yet. Each is marked `TODO(backend)` in the code:

| Feature                       | Where                                       | Suggested endpoint                                |
| ----------------------------- | ------------------------------------------- | ------------------------------------------------- |
| Review comment threads        | `components/reviews/ReviewDocumentView.vue` | `POST/PATCH /reviews/:type/:marketplace/comments` |
| Restore a review version      | same                                        | `POST /reviews/:type/versions/:id/restore`        |
| Send review to client         | `components/reviews/SendToClientModal.vue`  | `POST /reviews/:type/send`                        |
| Create ClickUp task           | `components/ads/ClickUpTaskModal.vue`       | `POST /integrations/clickup/tasks`                |
| Connect a data source (OAuth) | `components/settings/ConnectionsTab.vue`    | provider OAuth redirect + callback                |

---

## Development notes

- `/dev/components` is a component gallery on live mock data (development only; 404 in production).
- No new runtime libraries beyond the agreed stack. A few deliberate choices:
  - Sparklines are plain SVG (cheap, rendered on the server); every other chart is ECharts.
  - The review editor is a small built-in rich-text editor with an HTML allow-list sanitizer.
    Nuxt UI's editor would need `@tiptap/*`.
  - Kanban drag and drop uses native HTML5 drag and drop.
  - The PNG export covers charts only. A full-page PNG would need a DOM-to-image library.
- `pnpm-workspace.yaml` allows install scripts for `esbuild`, `unrs-resolver` and `vue-demi` only.
