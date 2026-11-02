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
| Duplicate in file (`duplicate`) | Same natural key as an earlier row in the file   | Skipped                         |
| Already stored (`identical`)    | Same key and same values already in the database | Skipped (idempotent replay)     |
| Conflict (`conflict`)           | Same key, different values already stored        | **Never overwritten**; reported |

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
| Date        | Excel dates, `YYYY-MM-DD` (time ignored), `DD.MM.YYYY`, month names (`01-Jun-25`, `1 Jun 2025`, `Jun 1, 2025`; two-digit years are 20YY) | `03/04/2026` unless the batch date format says US or European; impossible dates; years before 2000 |
| Currency    | USD, CAD, MXN, BRL, GBP, EUR, SEK, PLN, TRY, AED, SAR, EGP, INR, JPY, SGD, AUD                                                           | anything else                                                                                      |
| Marketplace | codes (`US`, `DE`, …) or names (`Germany (EUR)`, `GB`)                                                                                   | unknown names                                                                                      |

Empty cells are missing (`null`), never zero; an explicit `0` stays 0. Money is stored with four
decimals, exactly.

## Sources and canonical data

### Scale Insights → marketplace daily metrics (`marketplace_daily_metrics`)

Based on the audited workbook tabs `Scale Insights (US|CA|AU|UK|FR)`: a title block, the
header on row 3, a repeated header on row 4, then one row per day for one marketplace. The
plain CSV export (`BI-WEEKLY REPORT - … - Scale Insights (US).csv`: header on row 1, 38 columns,
dates like `01-Jun-25`) maps the same way: 23 columns map and the other 15 are ignored. The
header row is detected automatically.

| Canonical field                                                                                              | Required | Recognised headers                                                      |
| ------------------------------------------------------------------------------------------------------------ | :------: | ----------------------------------------------------------------------- |
| date                                                                                                         |    ✓     | Start Date, Date, Day (End Date must equal it)                          |
| sales, units                                                                                                 |    ✓     | Sales; Units                                                            |
| ppc_cost, ppc_sales, ppc_orders, ppc_units, ppc_impressions, ppc_clicks                                      |    ✓     | PPC Cost, PPC Sales, PPC Orders, PPC Units, PPC Impressions, PPC Clicks |
| orders, sessions, refund_units, refund_cost, promotion_value, referral_fees, fulfillment_fees, cost_of_goods |    –     | same names                                                              |
| vat, recoverable_vat_on_fees, promotions (count)                                                             |    –     | VAT, Recoverable VAT on Fees, Promotions                                |
| payout, profits (reference only, as exported; never used as inputs)                                          |    –     | Payout, Profits                                                         |

Ignored (ratios and splits the source calculates; the dashboard recomputes them from the totals):
ROI, Margin, Refund/Unit, Organic Orders, Organic Units, Conversions, Unit Session %, PPC Sales %,
Cost Per Click, PPC Conversions, ACOS, TACOS, CTR, PPC Cost Per Order, Avg Sales Price, PPC Data.
Natural key: client + source + marketplace + date.

### Sellerboard → marketplace period totals (`marketplace_period_metrics`)

No native Sellerboard export was available, so there is **no fixed column layout**. The adapter
expects a flat table, one row per marketplace (and optionally per period), and the user maps
the columns. The `Sellerboard (EU)` workbook tab is a metric-by-country block layout that must
be flattened first. Required: Sales, Units, Advertising Cost, Net Profit. Optional:
Orders, Refunds, Amazon Fees, Cost of Goods, Marketplace/Country, Currency, Period Start/End
(else the batch period is used). Amounts in a currency other than the marketplace's local one
(the workbook mixes SEK/PLN with EUR) are stored as given with a warning; **no FX conversion**
(Open Questions §5). Natural key: client + source + marketplace + period start + period end.

### Generic CSV/XLSX

Any of the three data types from any flat table, mapped by the user. Saved mapping templates
are not implemented yet; each upload proposes a mapping from the known header names.

### Product COGS import (`product_costs`)

Columns: ASIN or SKU (one required), Marketplace (blank = default for all), Unit Cost,
Currency, Effective From, optional Supplier Cost, Notes, Reference. Imported costs follow the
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
- Products appear on every page once listed; sales, ads and stock per ASIN stay empty until a
  per-ASIN source exists (the Scale Insights export is marketplace totals only).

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
- There is no correction mode for imported facts: conflicts are reported, never applied.
- No saved mapping templates per client and source yet.
- Mock mode parses uploaded CSVs but not XLSX (a sample Scale Insights layout is shown) and keeps
  nothing after a restart.
- Original files are kept indefinitely; `IMPORT_RETAIN_FILES_DAYS` is defined but no
  clean-up job exists yet.
