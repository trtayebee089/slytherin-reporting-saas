# Data Feeder

Sidebar → **Data → Data Feeder** (`/data-feeder`). Four sections:

| Page           | Route                  | What it does                                                           |
| -------------- | ---------------------- | ---------------------------------------------------------------------- |
| Import Data    | `/data-feeder/import`  | Upload a CSV/XLSX export, map columns, validate, then confirm          |
| Product COGS   | `/data-feeder/cogs`    | Effective-dated unit costs per product and marketplace                 |
| Amazon Fees    | `/data-feeder/fees`    | Manual entry of fees an export does not include                        |
| Import History | `/data-feeder/history` | Every upload with status, row outcomes, error report and original file |

**What is and is not implemented.** Sellerboard and Scale Insights are supported only through
their **exported files**. There is no live API connection to either service and no scraping.
Amazon SP-API, Amazon Ads, Google Sheets, ClickUp and AI integrations still need credentials
(architecture.md, "Integration workstreams").

## Permissions

| Permission                                                                      | Admin | Team lead | Analyst | Client viewer |
| ------------------------------------------------------------------------------- | :---: | :-------: | :-----: | :-----------: |
| `feeder.view`: open pages, history, row outcomes, error reports, original files |   ✓   |     ✓     |    ✓    |       –       |
| `feeder.import`: upload, map, validate, retry                                   |   ✓   |     ✓     |    ✓    |       –       |
| `feeder.confirm`: confirm an import (makes data reportable)                     |   ✓   |     ✓     |    –    |       –       |
| `feeder.cogs`: create or correct product costs                                  |   ✓   |     ✓     |    –    |       –       |
| `feeder.fees`: record, correct and void fees                                    |   ✓   |     ✓     |    –    |       –       |
| `feeder.products`: add and edit products by hand (Products page)                |   ✓   |     ✓     |    –    |       –       |

Every call is scoped by `?client=`; an import, cost or fee of another client is "not found".
**Please confirm** that analysts should prepare but not confirm imports, and should not edit
costs or fees. Client viewers have no access because costs and fees are internal.

## Import workflow

1. **Upload** (`POST /data-feeder/imports`). Choose the data type, source, marketplace,
   currency, period (period totals only) and date format. The file is checked, then stored
   privately at `storage/app/private/imports/<client>/<uuid>.<ext>` (never public, original
   name kept only as display text). The header row is detected and columns are auto-mapped.
2. **Map and validate** (`POST …/:id/preview`). Adjust sheet, header row, mapping (a patch;
   `null` unmaps) and options. Every row is validated and classified. **Nothing reportable
   changes.**
3. **Confirm** (`POST …/:id/confirm` with the preview fingerprint). Valid rows are stored in
   one transaction. A preview is refused if anything (file, mapping, options) changed since.

Row outcomes:

| Outcome                         | Meaning                                          | On confirm                      |
| ------------------------------- | ------------------------------------------------ | ------------------------------- |
| Ready (`valid`)                 | Passes validation, new                           | Stored                          |
| Rejected (`invalid`)            | Fails validation; reasons listed                 | Skipped                         |
| Duplicate in file (`duplicate`) | Same natural key as another row in the file      | Skipped                         |
| Already stored (`identical`)    | Same key and same values already in the database | Skipped (idempotent replay)     |
| Conflict (`conflict`)           | Same key, different values already stored        | **Never overwritten**; reported |

**Tool exports replace older data.** For marketplace daily metrics (Scale Insights) and period
totals (Sellerboard), a newer import of the same source wins: inside one file the **later** row
of a repeated marketplace + date/period is kept (the earlier one gets the non-error outcome
Overridden (`replaced`), "Overridden by row N", and is not counted as rejected),
and a stored row of the same source, marketplace and date/period with different values is
**updated** (shown as Ready with a "Replaces the stored values (…)" warning; the fact then points
to the new batch and row). Product costs and catalog rows keep the rules above (conflicts are
never overwritten; use their audited correction flows).

A file whose SHA-256 matches an already confirmed import of the same type is refused with 409,
whatever its name. Failed imports (for example a database error during confirm, where nothing is
stored) can be retried; committed imports cannot.

### File rules

- `.csv` (UTF-8, comma, semicolon or tab separated) or `.xlsx`. Rejected: `.xls`, `.xlsm`,
  macro-enabled or encrypted workbooks, binary data in a CSV, non-UTF-8 CSV.
- Limits (`config/data_feeder.php`, env overrides): 20 MB per file, 100,000 data rows, XLSX
  expanding to at most 100 MB (zip-bomb guard), 200 columns.
- Cells holding **formulas are rejected**: only exported values become facts. (The CSV reader also
  treats text starting with `=` as a formula.)
- Blank rows and repeated header rows are skipped and counted.

### Value rules

| Type        | Accepted                                                                                                                                 | Rejected                                                                                           |
| ----------- | ---------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------- |
| Money       | `1234.56`, `1,234.56`, `$1,234.50`, `(12.50)`, `-12`, `CA$7`, `12 EUR`                                                                   | `12,5` (decimal comma is ambiguous), two signs, text                                               |
| Integer     | whole numbers, thousands separators                                                                                                      | fractions                                                                                          |
| Date        | Excel dates (also a whole Excel day number 30000–80000 when the date formatting was lost), `YYYY-MM-DD` (time ignored), `DD.MM.YYYY`, month names (`01-Jun-25`, `1 Jun 2025`, `Jun 1, 2025`; two-digit years are 20YY) | `03/04/2026` unless the batch date format says US or European; impossible dates; years before 2000 |
| Currency    | USD, CAD, MXN, BRL, GBP, EUR, SEK, PLN, TRY, AED, SAR, EGP, INR, JPY, SGD, AUD                                                           | anything else                                                                                      |
| Marketplace | codes (`US`, `DE`, …) or names (`Germany (EUR)`, `GB`)                                                                                   | unknown names                                                                                      |

Empty cells are missing (`null`), never zero; an explicit `0` stays 0. Money is stored with four
decimals, exactly.

## Sources and canonical data

### Scale Insights → marketplace daily metrics (`marketplace_daily_metrics`)

Based on the audited workbook tabs `Scale Insights (US|CA|AU|UK|FR)`: a title block, the
header on row 3, a repeated header on row 4, then one row per day for one marketplace. The
plain CSV export (`BI-WEEKLY REPORT - … - Scale Insights (US).csv`: header on row 1, 38 columns,
dates like `01-Jun-25`) maps the same way: all 38 columns map. The header row is detected
automatically.

| Canonical field                                                                                              | Required | Recognised headers                                                      |
| ------------------------------------------------------------------------------------------------------------ | :------: | ----------------------------------------------------------------------- |
| date                                                                                                         |    ✓     | Start Date, Date, Day (End Date must equal it)                          |
| sales, units                                                                                                 |    ✓     | Sales; Units                                                            |
| ppc_cost, ppc_sales, ppc_orders, ppc_units, ppc_impressions, ppc_clicks                                      |    ✓     | PPC Cost, PPC Sales, PPC Orders, PPC Units, PPC Impressions, PPC Clicks |
| orders, sessions, refund_units, refund_cost, promotion_value, referral_fees, fulfillment_fees, cost_of_goods |    –     | same names                                                              |
| vat, recoverable_vat_on_fees, promotions (count)                                                             |    –     | VAT, Recoverable VAT on Fees, Promotions                                |
| payout, profits (reference only, as exported; never used as inputs)                                          |    –     | Payout, Profits                                                         |
| organic_orders, organic_units                                                                                |    –     | Organic Orders, Organic Units                                           |
| ratios as exported (see below)                                                                               |    –     | ROI, Margin, Refund/Unit, Conversions, Unit Session %, PPC Sales %, Cost Per Click, PPC Conversions, ACOS, TACOS, CTR, PPC Cost Per Order, Avg Sales Price |

**Ratios as exported.** The ratios Scale Insights calculates are imported and stored exactly as
exported in the row's `exported_ratios` JSON (percentages as fractions: `5.56 %` → `0.0556`), for
reference and reconciliation. Reports never read them: the dashboard recomputes every ratio from
the raw totals. Only `PPC Data` (a section label with no data) is ignored. A file with an `ASIN`
column is refused here: it is a per-product export (below), and as marketplace totals only one
product per day would be kept. Natural key: client + source + marketplace + date.

### Scale Insights → product daily metrics (`product_daily_metrics`)

The **Product Sales Trend** export: one row per ASIN and day for one marketplace (header on row 1,
41 columns: `Start Date, End Date, Parent, ASIN, SKU, Short Name`, the raw figures, and the same
ratios). All 41 columns map. Rows are stored in `daily_product_metrics`, the per-ASIN fact table the
Products, Sales by ASIN, Launches and per-product Ask the Data answers read.

- **Catalog.** An ASIN not in the catalog yet is added (title = Short Name, SKU, parent; a parent
  ASIN missing from the catalog is created as a parent row) and listed in the file's marketplace.
  Existing products are never changed. A row whose ASIN is a parent ASIN in the catalog is rejected
  (parents have no sales of their own). A product without variations that lists itself as "Parent"
  gets no parent.
- **Columns.** Sales, Units, Orders, Sessions, Referral Fees, Fulfillment Fees (`fba_fees`), Cost of
  Goods (`cogs`), Refund Cost (`refunds`), PPC Cost/Sales/Orders/Impressions/Clicks
  (`ad_spend`, `ad_sales`, `ad_orders`, `impressions`, `clicks`) feed the reports; Organic
  Orders/Units, Refund Units, Promotion Value, Promotions, VAT, Recoverable VAT on Fees, PPC Units,
  Payout and Profits are stored as exported; the ratios go to `exported_ratios`. Amounts are stored
  to the cent.
- **Lines with no product.** Scale Insights adds a daily `NA` line ("Sponsored Brands Product
  Collection/Brand Video"): ad spend and ad sales no ASIN owns. It is stored in
  `daily_unattributed_ad_metrics` (keyed by name and day), never as a product, and counted in
  marketplace-level ad totals whenever those are built from product rows.
- Natural key: client + marketplace + ASIN + date (unattributed lines: name instead of ASIN).
  Re-importing replaces changed days and skips identical ones, like the daily totals. A year of a
  ~190-ASIN catalog is about 60,000 rows: preview and confirmation take about a minute each.

Import the **Sales Trend** (daily totals) export as well: marketplace-level figures (Overview,
Sales and Advertising totals, Profit) come from it when present; the product rows answer
per-product questions. The two are never added together.

### Sellerboard Orders report → product daily metrics (`product_order_lines`)

Added 12 Nov 2026. Sellerboard › Orders exported as CSV or XLSX: one row per order line
(`Order number, Order date, Product, ASIN, SKU, Units, Refunds, Sales, Promo, Sellable Quota,
Refund сost, Amazon fees, Cost of Goods, Shipping, Gross profit, Expenses, Net profit, Margin, ROI,
Coupon, Comment`), e.g. the bi-weekly report's "C.Profit" tab. Import type **Product orders (per
order line)**, source **Sellerboard Orders report**, and choose the marketplace (the export has no
marketplace column).

- **Summed per ASIN and day** in the preview: each extra line of the same ASIN and order date is
  shown as "Added into row N"; Orders = distinct order numbers.
- **Columns written** to `daily_product_metrics`: sales, units, orders, refund units (`Refunds`),
  refunds (`Refund сost`), promotion value (`Promo`), Amazon fees → `fba_fees` (Sellerboard gives
  referral + FBA as one figure, so `referral_fees` is set to 0 to avoid counting it twice), COGS,
  and Net profit as exported (`profits`, reference only). Costs are stored as positive amounts.
  The product name loses Sellerboard's " / Price: …" suffix; new ASINs join the catalog.
- **Merge, not replace.** Ad spend, ad sales, clicks, impressions and sessions already stored for
  the day (Scale Insights Product Sales Trend) are kept; only the columns above are replaced (the
  preview says "Replaces the stored values (…)"). A later Scale Insights product import of the same
  day replaces the whole row again (newest file wins).
- Ignored: Sellable Quota, Shipping, Gross profit, Expenses, Margin, ROI, Coupon, Comment (derived
  or empty). The dashboard's contribution does not subtract Promo, so it is higher than Sellerboard's
  net profit by the promo amount.
- Verified with `Copy of BI-WEEKLY REPORT - WAVESRX - C.Profit (Current).csv`: 1,248 lines → 624
  ASIN-days, 88 products, 0 rejected; totals reproduce the file (1,335 units, $71,387.90 sales,
  $18,923.82 Amazon fees, $21,061.36 COGS).

### Sellerboard → marketplace period totals (`marketplace_period_metrics`)

No native Sellerboard export was available, so there is **no fixed column layout**. The adapter
expects a flat table, one row per marketplace (and optionally per period), and the user maps
the columns. The `Sellerboard (EU)` workbook tab is a metric-by-country block layout that must
be flattened first. Required: Sales, Units, Advertising Cost, Net Profit. Optional:
Orders, Refunds, Amazon Fees, Cost of Goods, Marketplace/Country, Currency, Period Start/End
(else the batch period is used). Amounts in a currency other than the marketplace's local one
(the workbook mixes SEK/PLN with EUR) are stored as given with a warning; **no FX conversion**
(Open Questions §5). Natural key: client + source + marketplace + period start + period end.

### Sellerboard Dashboard "Products, group by parent" → parent period metrics (`sellerboard_parent_metrics`)

Added 1 Dec 2026 for the Overview 10-day report. Imported from **Overview › Period report ›
Import Sellerboard** (not the generic import flow): `POST /data-feeder/sellerboard-parents`
(multipart `file`, `marketplace`, optional `periodStart`/`periodEnd`, `dryRun`; `feeder.import`).
The file is Sellerboard › Dashboard › Products, group by parent › Export, e.g.
`WavesRx_Dashboard_Products_Group_by_Parent_01_12_2025-10_12_2025_(…)_sellerboard.com.xlsx`.

- **Layout.** Header on row 1 (`Product, ASIN, SKU, Units, Refunds, Sales, Promo, Ads`, the ad
  types, `Refund cost, Amazon fees, Cost of Goods, …, Gross profit, Net profit, …, Sessions, …`).
  A **parent row** has no SKU and carries the parent's totals; its **child rows** follow, each
  with a SKU and a second name line `COG: x / Price: y` (skipped: already in the parent's totals).
  A SKU row **without** that line is a product without variations: it becomes its own parent and
  several SKUs of the same ASIN are added up.
- **Period** comes from the file name (`DD_MM_YYYY-DD_MM_YYYY`) unless entered; there is no
  marketplace column, so it is chosen on upload.
- **Stored** per parent: units, refund units, sales, promo, ads (total and SP/SD/SB/SBV), refund
  cost, Amazon fees, COGS, gross and net profit (reference), sessions. Costs are exported negative
  and stored as amounts spent. A newer file of the same marketplace and period **replaces** the
  older one. Audited as `sellerboard_parents.imported`.
- Verified with the WavesRx export for 1–10 Dec 2025: 153 rows → 45 parents (25 with sales),
  $34,974.32 sales and 672 units, equal to the sum of its child rows.

**Active parent list** (`report_parents`, Overview › Period report › Active parents; `GET
/report-parents` with `overview.view`, `PUT` with `feeder.products`): when set, the 10-day report
counts only these parent ASINs (Sellerboard rows by parent ASIN, daily facts by the products whose
parent ASIN or own ASIN is listed). Empty = every product counts.

### Generic CSV/XLSX

Any of the three data types from any flat table, mapped by the user. Saved mapping templates
are not implemented yet; each upload proposes a mapping from the known header names.

### Product COGS import (`product_costs`)

Columns: ASIN or SKU (one required), Unit Cost (required), Marketplace (blank = default for all),
Currency, Effective From (blank or no column = the cost applies to all dates; stored from
2000-01-01), optional Supplier Cost, Notes, Reference. Imported costs follow the
same rules as manual ones (below); an existing cost with the same product, marketplace and date
is reported as identical or conflict, **never overwritten**.

### Product catalog import (`products`)

Until the Amazon catalog (SP-API) is connected, products come from **Products › Add product**
(one at a time) or **Products › Import products** (this import type, source "Other / generic"
or Sellerboard). Columns: ASIN and Title (required); optional SKU, Parent ASIN, Parent Title,
Brand, Category, Marketplace, Price (local currency), Launch Date, Image URL (http/https).
A header-only template with exactly these columns is offered on both pages
(`frontend/public/templates/product-catalog-template.csv`); a test keeps it importable.

- One row per ASIN, or per ASIN and marketplace when prices differ. Without a Marketplace
  column the marketplace chosen for the whole file applies; without either, the product is
  listed in every marketplace of the client. A row with a price needs a marketplace when the
  client sells in more than one (prices are local currency).
- A parent ASIN that is not in the catalog is created as a parent row, titled from Parent
  Title, else "Parent &lt;ASIN&gt;".
- Imports **only add**: new products, and listings in marketplaces a stored product is not
  listed in yet. A stored product with different values (title, SKU, price…) is a conflict and
  is never overwritten; correct it with **Edit product** on the product page (audited as
  `product.updated`).
- An unknown price is stored empty and shown as "–", never as 0.
- Products appear on every page once listed; their sales and ads come from the Scale Insights
  Product Sales Trend import (`product_daily_metrics`). Stock per ASIN stays empty until an
  inventory source exists.

### Shopify daily sales report (`shopify_daily_metrics`, source `shopify`)

Shopify Analytics' report by day. The export's own headers map automatically: `Day`, `Total sales`,
`Sessions`, `Sessions that completed checkout`, `Gross sales`, `Discounts`, `Orders`,
`Sessions with cart additions`, `Returning customers`, `Gross profit`. `Conversion rate`,
`Average order value` and `Gross margin` are ignored and recomputed (ratios of sums):
conversion = checkout sessions ÷ sessions; AOV = (gross sales + discounts) ÷ orders (Shopify's
definition; reproduces the sheet); add-to-cart rate = cart sessions ÷ sessions. Returning customers
is a sum of daily counts, not distinct people. One row per client and day; re-importing a day
replaces it (newer export wins). A generic import of the same day never adds to a Shopify one.

### Shopify ads & costs (`shopify_period_costs`, sources `sellerboard`, `meta_ads`, `generic`, or typed in)

The bi-weekly sheet's SHOPIFY PROFIT tab: **Shopify Sales** (period financials, kept apart from the
daily report's total sales), shipping costs, payment fees, cost of goods, tax, advertising cost
(Facebook), advertising cost (Google), Amazon fees → FBA fee (MCF); optionally Meta Ads results
(purchases value, purchases, clicks (all), impressions). The tab's labels are aliases, so a flat
export of it maps itself. One row per period; a single `Day` column makes one-day periods. Each
source fills only its own columns. For the same period and field: typed-in figures win, then
the template, then Sellerboard, then Meta Ads, then the Meta API sync, then generic (`data_feeder.shopify_cost_source_priority`).

**Shopify costs template (source `template`).** For figures with no export, the team downloads
**Data Feeder › Shopify Financials › Download template** (XLSX, `GET
/data-feeder/shopify-financials/template?periods=6`): sheet 1 has the headers above (they map
themselves) and the last six dashboard bi-weeks (Thursday–Wednesday) already dated; sheet 2 says how
to fill it in. They fill it in Excel or Google Sheets, save or download it as XLSX or CSV, and import
it with source "Shopify costs template" (the **Import filled template** button pre-selects it).
Rows left without amounts are skipped, not rejected; a blank cell is "not known", 0 is zero. The
"Contribution profit" check column and "Notes" are ignored on import. Re-importing a period replaces
it. Priority: typed-in figures, then the template, then Sellerboard, Meta Ads, generic.

**Data Feeder › Shopify Financials** is the form for typing a period in (team leads and admins;
`feeder.fees`). Saving the same period again replaces it; every change is audited.

**Reporting.** Contribution profit = Shopify Sales − shipping − payment fees − COGS − tax − Meta
spend − Google spend − MCF fees; margin = contribution ÷ Shopify Sales; TROAS = Shopify Sales ÷
(Meta + Google spend). A cost or ad figure counts for a report window only when its periods lie
inside the window and cover every day of it exactly once: partial coverage shows "—" rather than an
inflated profit, and a longer period is never spread over days. Enter the same dates as the report
period (or daily rows). Verified: the sheet's 30 Sep – 13 Oct 2026 figures reproduce its −$512.91
contribution profit, −4.32 % margin, $5,547.55 total ad spend and 2.14 TROAS.

**Cost signs (12 Nov 2026).** Shipping, payment fees, COGS, tax, Meta and Google spend and MCF fees
are amounts spent, whatever their sign. Sellerboard shows costs as negative numbers; imports and the
Shopify Financials page store them as positive (the preview warns "Negative costs read as amounts
spent"), and the report uses their magnitude, so rows stored with negative signs before this change
also report correctly without re-importing.

**Meta Ads auto-sync (source `meta_api`, 21 Nov 2026).** `php artisan meta:sync` (scheduled every 3
hours) pulls each linked client's account-level Meta results per day from the Marketing API
(`/act_<id>/insights`, `time_increment=1`, `use_unified_attribution_setting=true` so attribution
matches Ads Manager): spend, purchases and purchase value (`omni_purchase`), clicks (all),
impressions, adds to cart, content views. Each run re-fetches the last `META_LOOKBACK_DAYS` (28)
through yesterday in the client's time zone and overwrites them, because Meta keeps attributing
purchases to past days; days without delivery are stored as zeros so windows are fully covered.
Several ad accounts are added up per day (they must share a currency). Setup:
1. Business Manager › System users: create one, assign the client ad accounts (view performance),
   generate a token with `ads_read`, put it in `META_ACCESS_TOKEN`.
2. `php artisan meta:connect <client-slug> act_123… [act_456…]` (checks the account; `--disconnect` unlinks).
3. History: `php artisan meta:sync <client-slug> --since=2026-01-01`.
4. Production cron: `* * * * * php artisan schedule:run`.
Imported or typed-in Meta figures still win over the API for their days: a lower-ranked source's
period that overlaps days a better source already gave is left out whole, so a bi-weekly export
plus API days around it add up correctly. Runs are logged in `sync_runs`; failures show on
Settings › Connections › Meta Ads.

Meta "Ad Sales", "Ad Orders", CTR and CPC show only when Meta Ads results are synced, imported or typed in;
Google/wetracked attribution has no agreed file layout yet and is not shown
(reports/REPORTING-OPEN-QUESTIONS.md §6).

## Product COGS (effective-dated)

- Each cost is a row with an **effective date**. It applies from that date until the next one for
  the same product and scope, so earlier report periods keep their earlier cost. Example: $8.00
  from 1 Jan and $9.25 from 15 Mar → March 1–14 uses $8.00, March 15 onwards $9.25 (tested
  through the Profit endpoint).
- **Scope.** A marketplace-specific cost must be in that marketplace's currency and wins over the
  product's **default** cost. The default cost (marketplace blank) must be in USD and is converted
  with the marketplace's fixed `usd_rate`.
- **Corrections.** Saving a cost with the same product, scope and effective date requires a reason.
  The previous row is marked superseded and kept; the audit trail stores before and after values.
- **In reports.** For each sold unit, Profit uses the cost effective on that day. Without one it
  falls back to the COGS reported by the data source. Without either, COGS is 0, and Profit's
  `cogsCoverage` reports the missing units and ASINs (shown as a warning on the Profit page).
  COGS is never estimated.

## Amazon fees (manual)

For fees an export leaves out (Scale Insights shows them on screen but does not export them).

- Fields: client, marketplace (any Amazon market), category, period start/end, amount (+ charge,
  − credit), currency, optional reference type and reference (order, SKU, ASIN, settlement),
  notes, source description. Creator and timestamps are recorded.
- Categories (`config/data_feeder.php`): referral, FBA fulfilment, FBA storage, long-term storage,
  inbound placement (US), inbound transportation, inbound convenience, AWD storage, processing and
  transportation (US), removal/disposal, refund administration, deal fees, subscription,
  reimbursement (credit), miscellaneous adjustment, other. Categories marked for some markets
  only are refused elsewhere.
- **Corrections** create a new version (reason required). The old version is kept as
  `superseded`; **voiding** keeps the entry with its reason. History and audit:
  `GET /data-feeder/fees/:entryId`.
- **Duplicates.** An active entry with the same marketplace, category, period, amount, currency
  and reference triggers a 409 warning; the user can confirm it is a separate charge. Equal
  amounts alone are never discarded.

## Source precedence and reporting integration

| Data                                                                       | Used by the dashboard today                                                                                                                   | Why                                                                                                                                                                                                                                                                |
| -------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Per-ASIN daily facts (`daily_product_metrics`: SP-API/Ads once integrated) | Per-ASIN views (product tables, Profit rows, Inventory, Launches); marketplace totals only for clients without imports                        | The existing contract is per ASIN                                                                                                                                                                                                                                  |
| Sellerboard period totals (`marketplace_period_metrics`)                   | **Not mixed into dashboard figures**                                                                                                          | Period totals cannot be split across days without inventing numbers                                                                                                                                                                                                |
| Manual / imported COGS                                                     | **Profit** (replaces the source-reported COGS for covered units)                                                                              | Effective dating defines it unambiguously                                                                                                                                                                                                                          |
| Scale Insights daily totals (`marketplace_daily_metrics`)                  | **Marketplace-level figures** for any client with imports: Overview, Sales and Advertising totals, Profit waterfall, Forecast, data freshness | Never added to per-ASIN facts (that would double count). One source per marketplace day: `daily_source_priority` in `config/data_feeder.php` (Scale Insights before generic). No Buy Box, SP/SB/SD split or storage fees in the export, so those read 0            |
| Manual Amazon fees                                                         | **Not added to the Profit waterfall**                                                                                                         | Referral, FBA and storage fees are already in the per-ASIN facts (these categories are marked "reconciliation only"). For other categories the rule for periods that only partly overlap a report range is undecided, and the spec forbids splitting period totals |

**Decisions needed** (Open Questions §3–5): which source is authoritative per metric when
several cover it; whether non-overlapping fee categories should enter Profit, and how period
fees are matched to report ranges; EU currency basis. Until then, imported totals and fees are
stored with full provenance (batch, row number, source values) and visible in the Data Feeder,
but not shown as dashboard KPIs.

## Provenance and audit

- `import_batches`: client, type, source, uploader, timestamps, file hash and size, sheet,
  header row, mapping and mapping version, market, currency, period, counts, status, confirmer.
- `import_rows`: per row outcome, parsed values, mapped source cells as read, errors, warnings.
- Fact tables keep `import_batch_id` and `import_row_number`.
- `audit_events`: `import.uploaded|previewed|confirmed|retried|failed`,
  `cogs.created|corrected`, `fee.created|corrected|voided`, with actor, time, before/after.
- Error reports (`GET …/errors.csv`) neutralise formula-like text.

## Known limitations

- Imports run synchronously within the request (fine within the limits above). Very large
  files would need a queue worker (`QUEUE_CONNECTION=database` is configured, no worker runs).
- Imported marketplace metrics are replaced by newer imports of the same source; the replaced
  values are not kept (the earlier batch's import rows still hold them).
- No saved mapping templates per client and source yet.
- Mock mode parses uploaded CSVs but not XLSX (a sample Scale Insights layout is shown) and keeps
  nothing after a restart.
- Original files are kept indefinitely; `IMPORT_RETAIN_FILES_DAYS` is defined but no
  clean-up job exists yet.
