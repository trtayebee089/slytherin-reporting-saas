/**
 * API contract between this front end and the backend.
 *
 * Every request and response shape lives here; the Laravel API (saas/backend) implements
 * exactly these types.
 *
 * Conventions
 * - Dates are calendar dates `YYYY-MM-DD` in the marketplace's reporting day; timestamps are ISO 8601 UTC.
 * - Money values are plain numbers in `currency` of the enclosing response (all marketplaces → USD).
 * - Ratios (TACoS, conversion, change…) are fractions: 0.165 means 16.5 %.
 * - `change` is relative change vs the comparison period: (current − previous) / previous, or null.
 * - This file has no imports so both the app and the server can use it.
 */

/* ───────────────────────────── Shared primitives ───────────────────────────── */

export type MarketplaceCode = 'US' | 'UK' | 'CA' | 'AU'
export type MarketplaceFilter = MarketplaceCode | 'ALL'
export type Currency = 'USD' | 'GBP' | 'CAD' | 'AUD'
export type CompareMode = 'previous' | 'last_year' | 'none'
export type PeriodPreset = 'biweek' | 'week' | 'month' | 'quarter' | 'ytd' | 'custom'
export type Granularity = 'day' | 'week' | 'month'
export type SortDirection = 'asc' | 'desc'
export type Role = 'admin' | 'team_lead' | 'analyst' | 'client_viewer'

/** ISO calendar date, `YYYY-MM-DD` */
export type ISODate = string
/** ISO 8601 timestamp */
export type ISODateTime = string

export interface DateRange {
  from: ISODate
  to: ISODate
}

/**
 * Query parameters accepted by every analytics/list endpoint.
 * `asin` is a comma-separated list of parent or child ASINs; a parent expands to its children.
 * `sort` is `<field>:<asc|desc>`, e.g. `sales:desc`.
 */
export interface ListQuery {
  client: string
  marketplace: MarketplaceFilter
  from: ISODate
  to: ISODate
  compare: CompareMode
  asin?: string
  page?: number
  pageSize?: number
  sort?: string
}

export interface Paginated<T> {
  items: T[]
  total: number
  page: number
  pageSize: number
}

/** Echo of the resolved period, returned by every analytics response. */
export interface PeriodContext {
  current: DateRange
  comparison: DateRange | null
  compare: CompareMode
  currency: Currency
  marketplace: MarketplaceFilter
}

/** A KPI value with its comparison. */
export interface MetricValue {
  value: number
  previous: number | null
  change: number | null
}

/** A KPI value plus a daily sparkline for the current period. */
export interface KpiMetric extends MetricValue {
  spark: number[]
}

export interface TimePoint {
  date: ISODate
  value: number
}

/* ───────────────────────────── Auth ───────────────────────────── */

export interface UserPreferences {
  /** IANA timezone used for every date and time in the UI, e.g. "Asia/Dhaka" */
  timezone: string
  /** Marketplace the dashboard opens on when a link does not specify one */
  defaultMarketplace: MarketplaceFilter
}

export interface AuthUser {
  id: string
  name: string
  email: string
  role: Role
  avatarUrl: string | null
  /** Client ids this user may access */
  clients: string[]
  preferences: UserPreferences
}

/** POST /auth/login */
export interface LoginRequest {
  email: string
  password: string
  remember: boolean
}

/** POST /auth/login → */
export interface LoginResponse {
  token: string
  /** Seconds until the token expires */
  expiresIn: number
  user: AuthUser
}

/** GET /auth/me → */
export type MeResponse = AuthUser

/* ───────────────────────────── Meta ───────────────────────────── */

export interface Client {
  id: string
  name: string
  marketplaces: MarketplaceCode[]
  timezone: string
  /** Amazon seller ID (merchant token) per marketplace; null until entered */
  sellerIds: Partial<Record<MarketplaceCode, string | null>>
}

export type FreshnessStatus = 'fresh' | 'stale' | 'outdated'

export interface MarketplaceFreshness {
  marketplace: MarketplaceCode
  dataThrough: ISODate
  lastSyncAt: ISODateTime
  status: FreshnessStatus
}

/** GET /meta → app bootstrap data */
export interface MetaResponse {
  clients: Client[]
  freshness: MarketplaceFreshness[]
  /** Latest date with complete data across all marketplaces; period presets anchor on it */
  dataThrough: ISODate
}

/** GET /products/options?client&marketplace → used by the product filter */
export interface ProductOption {
  asin: string
  parentAsin: string | null
  title: string
  sku: string | null
  isParent: boolean
}

/* ───────────────────────────── Alerts (shared by several pages) ───────────────────────────── */

export type Severity = 'critical' | 'high' | 'medium' | 'low'
export type AlertSource = 'Inventory' | 'Ads' | 'Sales' | 'Compliance' | 'Reviews' | 'ClickUp'
export type AlertStatus = 'open' | 'snoozed' | 'resolved'

export interface AlertItem {
  id: string
  severity: Severity
  title: string
  description: string
  source: AlertSource
  marketplace: MarketplaceCode
  asin: string | null
  owner: string | null
  status: AlertStatus
  read: boolean
  createdAt: ISODateTime
  snoozedUntil: ISODate | null
  /** Optional evidence chart shown in the alert drawer */
  metric: {
    name: string
    format: 'money' | 'percent' | 'number'
    threshold: number | null
    series: TimePoint[]
  } | null
}

/* ───────────────────────────── Overview ───────────────────────────── */

export interface OverviewKpis {
  sales: KpiMetric
  units: KpiMetric
  orders: KpiMetric
  tacos: KpiMetric
  adSalesShare: KpiMetric
  contributionMargin: KpiMetric
}

export interface DailyComparisonPoint {
  date: ISODate
  /** Matching date in the previous period (null when compare=none) */
  previousDate: ISODate | null
  lastYearDate: ISODate
  current: number
  previous: number | null
  lastYear: number
}

export interface GoalPacing {
  id: string
  label: string
  metric: 'sales' | 'margin'
  marketplace: MarketplaceFilter
  month: string
  target: number
  actual: number
  /** Fraction of the month elapsed (0–1) */
  elapsed: number
  /** actual ÷ (target × elapsed) */
  pace: number
  status: 'on_track' | 'at_risk' | 'behind'
  format: 'money' | 'percent'
}

export type ChecklistStatus = 'missing' | 'draft' | 'ready'

export interface ChecklistItem {
  id: string
  marketplace: MarketplaceCode
  kind: 'sales_note' | 'tacos_note' | 'top_movers' | 'risks'
  label: string
  status: ChecklistStatus
  owner: string
}

export interface MarketplaceBreakdownRow {
  marketplace: MarketplaceCode
  currency: Currency
  sales: number
  salesUsd: number
  units: number
  tacos: number
  margin: number
  salesChange: number | null
  unitsChange: number | null
}

/** GET /overview → */
export interface OverviewResponse {
  period: PeriodContext
  kpis: OverviewKpis
  tacosTarget: number
  daily: DailyComparisonPoint[]
  goals: GoalPacing[]
  attention: AlertItem[]
  checklist: ChecklistItem[]
  marketplaces: MarketplaceBreakdownRow[]
  /** Bi-weekly report grid (previous · current · same period last year), one block per marketplace */
  scorecard: OverviewScorecard
  /** 10-day report: previous · prediction · actual · WoW · YoY · last year, per Amazon marketplace */
  tenDay?: TenDayReport
  /** Daily sales per channel (Amazon, then Shopify when loaded): current · previous · last year */
  channels?: ChannelDailySales[]
  /** Last five periods of the selected length (oldest first), each against the same dates last year */
  periodTrends?: PeriodTrendPoint[]
}

/** One channel's daily sales chart. Values are null on days with no loaded data. */
export interface ChannelDailySales {
  key: 'amazon' | 'shopify'
  label: string
  currency: Currency
  daily: Array<{
    date: ISODate
    previousDate: ISODate | null
    lastYearDate: ISODate | null
    current: number | null
    previous: number | null
    lastYear: number | null
  }>
}

export interface PeriodTrendValues {
  /** Ad sales ÷ total sales */
  adShare: number
  /** Ad orders ÷ ad clicks */
  cvr: number
  tacos: number
}

export interface PeriodTrendPoint {
  current: { from: ISODate; to: ISODate }
  lastYear: { from: ISODate; to: ISODate }
  /** null = no data loaded for that window */
  values: PeriodTrendValues | null
  lastYearValues: PeriodTrendValues | null
}

/** One metric row of the report grid. Changes are relative (0.05 = +5%); null = no baseline. */
/** One metric of the 10-day report (Overview › Period report) */
export interface TenDayRow {
  key: string
  label: string
  format: 'money' | 'number' | 'percent'
  better: 'up' | 'down'
  /** A cost: shown as a negative amount, like the sheet */
  cost: boolean
  previous: number | null
  prediction: number | null
  /** Whole period once complete; figures to date while the period is in progress */
  actual: number | null
  lastYear: number | null
  /** What WoW / YoY compare: the actual once the period is complete, the prediction until then */
  basis: 'actual' | 'prediction' | null
  previousChange: number | null
  lastYearChange: number | null
  /** Actual ÷ prediction; null until the actual period is complete */
  achievement: number | null
}

export type TenDaySource = 'sellerboard' | 'facts' | null

export interface TenDayBlock {
  marketplace: MarketplaceCode
  currency: Currency
  /** complete: the whole current period is loaded; partial: some days; pending: none yet */
  status: 'complete' | 'partial' | 'pending'
  dataThrough: string | null
  /** targets: Target Planner targets of the period; run_rate: previous period scaled */
  predictionSource: 'targets' | 'run_rate' | null
  sources: { previous: TenDaySource; current: TenDaySource; lastYear: TenDaySource }
  rows: TenDayRow[]
}

export interface TenDayReport {
  ranges: { previous: DateRange; current: DateRange; lastYear: DateRange }
  /** Periods the report can show, newest first; the first is the default (upcoming) one */
  options: DateRange[]
  /** Size of the active parent list (0 = no list, every product counts) */
  activeParents: number
  blocks: TenDayBlock[]
}

export interface ReportParent {
  asin: string
  /** The parent's product name (Sellerboard, catalog, first child), else the typed label */
  title: string | null
  /** Short name typed into the list, if any */
  label: string | null
  /** Catalog products listed under this parent */
  children: number
}

export interface SellerboardParentImportResult {
  id?: number
  dryRun: boolean
  marketplace: MarketplaceCode
  periodStart: string
  periodEnd: string
  fileName: string
  rows: number
  parents: number
  salesTotal: number
  /** Parent rows already stored for this marketplace and period (replaced on import) */
  replaces: number
  activeMatched: number | null
  activeMissing: string[]
  items: {
    asin: string
    title: string
    standalone: boolean
    units: number
    sales: number
    active: boolean | null
  }[]
}

export interface SellerboardParentImport {
  id: number
  marketplace: MarketplaceCode
  periodStart: string
  periodEnd: string
  fileName: string
  parents: number
  salesTotal: number
  by: string | null
  at: string
}

export interface ScorecardRow {
  key: string
  label: string
  /** 'decimal' = a plain ratio such as ROAS (2.14) */
  format: 'money' | 'number' | 'percent' | 'decimal'
  /** Which direction is good: drives the green/red colouring */
  better: 'up' | 'down'
  current: number | null
  previous: number | null
  lastYear: number | null
  previousChange: number | null
  lastYearChange: number | null
}

export interface ScorecardBlock {
  /** 'amazon' marketplace blocks; 'shopify' = the client's Shopify store (US) */
  channel: 'amazon' | 'shopify'
  /** 'ALL' = every marketplace in scope, rolled up to USD */
  marketplace: MarketplaceCode | 'ALL'
  label: string
  currency: Currency
  rows: ScorecardRow[]
}

export interface OverviewScorecard {
  ranges: { current: DateRange; previous: DateRange | null; lastYear: DateRange | null }
  blocks: ScorecardBlock[]
}

/* ───────────────────────────── Sales ───────────────────────────── */

export interface SalesKpis {
  sales: KpiMetric
  units: KpiMetric
  sessions: KpiMetric
  conversionRate: KpiMetric
  buyBoxPct: KpiMetric
  averageOrderValue: KpiMetric
}

export interface SalesTrendPoint {
  /** First day of the bucket */
  date: ISODate
  sales: number
  units: number
  orders: number
  sessions: number
  conversionRate: number
  buyBoxPct: number
  averageOrderValue: number
}

/** GET /sales?…&granularity= → */
export interface SalesResponse {
  period: PeriodContext
  granularity: Granularity
  kpis: SalesKpis
  trend: SalesTrendPoint[]
  /** Same buckets for the comparison period (empty when compare=none) */
  comparisonTrend: SalesTrendPoint[]
}

export interface SalesAsinRow {
  asin: string
  parentAsin: string | null
  title: string
  sku: string | null
  isParent: boolean
  sales: number
  salesChange: number | null
  units: number
  unitsChange: number | null
  orders: number
  sessions: number
  conversionRate: number
  buyBoxPct: number
  averageOrderValue: number
  adSales: number
  tacos: number
  children?: SalesAsinRow[]
}

/** GET /sales/asins → Paginated over parent rows; children are nested. Sort fields: any numeric column. */
export type SalesAsinsResponse = Paginated<SalesAsinRow> & { period: PeriodContext }

/* ───────────────────────────── Advertising ───────────────────────────── */

export type AdType = 'SP' | 'SB' | 'SD'
export type AdStatus = 'enabled' | 'paused' | 'archived'

export interface AdvertisingKpis {
  spend: KpiMetric
  adSales: KpiMetric
  acos: KpiMetric
  roas: KpiMetric
  tacos: KpiMetric
  cpc: KpiMetric
  ctr: KpiMetric
}

export interface AdDailyPoint {
  date: ISODate
  spend: Record<AdType, number>
  sales: Record<AdType, number>
  totalSales: number
}

export interface BudgetPacingRow {
  campaignId: string
  campaignName: string
  type: AdType
  marketplace: MarketplaceCode
  monthlyBudget: number
  spendMtd: number
  /** Fraction of month elapsed */
  elapsed: number
  /** spendMtd ÷ (monthlyBudget × elapsed) */
  pace: number
  status: 'under' | 'on_pace' | 'over'
}

export interface WastedSpendRow {
  id: string
  level: 'target' | 'search_term'
  text: string
  campaignId: string
  campaignName: string
  marketplace: MarketplaceCode
  spend: number
  clicks: number
}

/** GET /advertising → */
export interface AdvertisingResponse {
  period: PeriodContext
  kpis: AdvertisingKpis
  daily: AdDailyPoint[]
  byType: Array<{ type: AdType; spend: number; sales: number; acos: number }>
  budgetPacing: BudgetPacingRow[]
  wastedSpend: WastedSpendRow[]
  wastedTotal: number
}

export interface AdPerformance {
  impressions: number
  clicks: number
  spend: number
  sales: number
  orders: number
  ctr: number
  cpc: number
  acos: number
  roas: number
  conversionRate: number
  spendChange: number | null
  salesChange: number | null
}

export interface CampaignRow extends AdPerformance {
  id: string
  name: string
  type: AdType
  status: AdStatus
  marketplace: MarketplaceCode
  dailyBudget: number
  targeting: 'manual' | 'auto'
}

export interface AdGroupRow extends AdPerformance {
  id: string
  name: string
  campaignId: string
  campaignName: string
  type: AdType
  status: AdStatus
  marketplace: MarketplaceCode
  defaultBid: number
}

export interface TargetRow extends AdPerformance {
  id: string
  text: string
  matchType: 'exact' | 'phrase' | 'broad' | 'asin' | 'category' | 'audience'
  adGroupId: string
  campaignId: string
  campaignName: string
  type: AdType
  status: AdStatus
  marketplace: MarketplaceCode
  bid: number
}

export interface SearchTermRow extends AdPerformance {
  id: string
  searchTerm: string
  targetId: string
  targetText: string
  campaignId: string
  campaignName: string
  type: AdType
  marketplace: MarketplaceCode
}

/**
 * Extra filters for the advertising tables:
 * GET /advertising/{campaigns|ad-groups|targets|search-terms}?…&status&type&minSpend&campaignId&search
 */
export interface AdTableQuery extends ListQuery {
  status?: AdStatus | 'all'
  type?: AdType | 'all'
  minSpend?: number
  campaignId?: string
  search?: string
}

export type CampaignsResponse = Paginated<CampaignRow>
export type AdGroupsResponse = Paginated<AdGroupRow>
export type TargetsResponse = Paginated<TargetRow>
export type SearchTermsResponse = Paginated<SearchTermRow>

/* ───────────────────────────── Products ───────────────────────────── */

export type StockHealth = 'healthy' | 'low' | 'critical' | 'overstock' | 'out_of_stock'

export interface ProductCard {
  asin: string
  parentAsin: string | null
  title: string
  sku: string | null
  imageUrl: string | null
  /** Category used for the image placeholder icon */
  category: string
  /** Listing price in the marketplace's currency; null when not known yet */
  price: number | null
  rating: number
  reviewCount: number
  bsr: number | null
  bsrCategory: string
  sales: number
  salesChange: number | null
  units: number
  marginPct: number
  stockHealth: StockHealth
  daysOfCover: number | null
  launchDate: ISODate
}

/** GET /products?…&search → Paginated product cards (child ASINs). Sort: sales|units|margin|rating|price|bsr */
export type ProductsResponse = Paginated<ProductCard> & { period: PeriodContext }

export interface ListingIssue {
  id: string
  severity: Severity
  title: string
  detail: string
  detectedAt: ISODate
}

export interface ProductNote {
  id: string
  author: string
  body: string
  createdAt: ISODateTime
}

/** POST /products/:asin/notes → ProductNote */
export interface CreateNoteRequest {
  body: string
}

export interface ProductDailyPoint {
  date: ISODate
  sales: number
  units: number
  sessions: number
  adSpend: number
  adSales: number
  tacos: number
}

/** GET /products/:asin → */
export interface ProductDetailResponse {
  period: PeriodContext
  product: ProductCard & {
    brand: string
    bulletCount: number
    imageCount: number
    hasAplus: boolean
    variations: Array<{ asin: string; title: string }>
  }
  kpis: {
    sales: KpiMetric
    units: KpiMetric
    sessions: KpiMetric
    conversionRate: KpiMetric
    adSpend: KpiMetric
    tacos: KpiMetric
  }
  daily: ProductDailyPoint[]
  inventory: InventoryRow[]
  reviewsTrend: Array<{ month: string; rating: number; reviews: number; newReviews: number }>
  listingIssues: ListingIssue[]
  notes: ProductNote[]
}

/* ───────────────────────────── Inventory & Operations ───────────────────────────── */

export interface InventoryRow {
  asin: string
  parentAsin: string | null
  title: string
  sku: string | null
  marketplace: MarketplaceCode
  available: number
  inbound: number
  reserved: number
  /** Average units/day over the last 30 days */
  velocity: number
  daysOfCover: number | null
  projectedStockout: ISODate | null
  suggestedRestock: number
  status: StockHealth
}

export interface FbaCapacity {
  marketplace: MarketplaceCode
  unit: 'cubic_feet'
  limit: number
  used: number
  months: Array<{ month: string; limit: number; projectedUse: number }>
}

export interface InboundShipment {
  id: string
  name: string
  marketplace: MarketplaceCode
  status: 'working' | 'shipped' | 'in_transit' | 'receiving' | 'closed'
  units: number
  skus: number
  createdAt: ISODate
  eta: ISODate
  destination: string
}

export interface AccountHealth {
  marketplace: MarketplaceCode
  onTimeDeliveryRate: number
  onTimeDeliveryTarget: number
  lateShipmentRate: number
  lateShipmentTarget: number
  orderDefectRate: number
  complianceIssues: number
  status: 'good' | 'at_risk' | 'critical'
}

/** GET /inventory?…&status → */
export interface InventoryResponse {
  asOf: ISODate
  rows: InventoryRow[]
  summary: Record<StockHealth, number>
  capacity: FbaCapacity[]
  shipments: InboundShipment[]
  accountHealth: AccountHealth[]
}

/* ───────────────────────────── Forecasting ───────────────────────────── */

export interface ForecastPoint {
  date: ISODate
  actual: number | null
  forecast: number | null
  lower: number | null
  upper: number | null
}

export interface RunwaySeries {
  asin: string
  title: string
  marketplace: MarketplaceCode
  stockoutDate: ISODate | null
  points: Array<{ date: ISODate; units: number }>
}

/** Inputs for the client-side ad budget scenario (sales = base × (1 + Δbudget)^elasticity) */
export interface AdScenarioBaseline {
  /** Next-30-day projections at the current budget */
  sales: number
  adSales: number
  organicSales: number
  adSpend: number
  tacos: number
  /** Elasticity of ad sales to spend (diminishing returns, 0–1) */
  adSalesElasticity: number
  /** Halo: organic sales lift per 1.0 relative ad sales change */
  organicHalo: number
}

/** GET /forecast → */
export interface ForecastResponse {
  period: PeriodContext
  horizonDays: number
  sales: ForecastPoint[]
  runway: RunwaySeries[]
  scenario: AdScenarioBaseline
}

/* ───────────────────────────── Profit ───────────────────────────── */

export interface WaterfallStep {
  key:
    | 'revenue'
    | 'referral_fees'
    | 'fba_fees'
    | 'storage'
    | 'ad_spend'
    | 'refunds'
    | 'cogs'
    | 'contribution_margin'
  label: string
  value: number
  kind: 'total' | 'decrease'
}

export interface ProfitAsinRow {
  asin: string
  parentAsin: string | null
  title: string
  units: number
  revenue: number
  referralFees: number
  fbaFees: number
  storage: number
  adSpend: number
  refunds: number
  cogs: number
  contributionMargin: number
  marginPct: number
  marginPctChange: number | null
}

/**
 * Where the COGS of units sold in the period came from: effective-dated costs entered in the
 * Data Feeder, the COGS reported by the data source, or nowhere (counted as 0 and listed).
 */
export interface CogsCoverage {
  manualUnits: number
  reportedUnits: number
  missingUnits: number
  missingAsins: string[]
}

/** GET /profit → */
export interface ProfitResponse {
  period: PeriodContext
  waterfall: WaterfallStep[]
  marginPct: MetricValue
  rows: ProfitAsinRow[]
  cogsCoverage: CogsCoverage
}

/* ───────────────────────────── New launches ───────────────────────────── */

export interface Launch {
  asin: string
  title: string
  marketplace: MarketplaceCode
  launchDate: ISODate
  daysSinceLaunch: number
  cumulativeSales: number
  cumulativeUnits: number
  /** cumulativeSales ÷ benchmark at the same day */
  vsBenchmark: number
  stage: 'launch' | 'ramp' | 'established'
}

/** GET /launches → */
export interface LaunchesResponse {
  currency: Currency
  launches: Launch[]
}

/** GET /launches/:asin/curve?marketplace → */
export interface LaunchCurveResponse {
  asin: string
  currency: Currency
  days: number[]
  launch: Array<number | null>
  benchmark: number[]
  benchmarkSampleSize: number
  milestones: Array<{ day: 30 | 60 | 90; launch: number | null; benchmark: number }>
}

/* ───────────────────────────── Alerts ───────────────────────────── */

/** GET /alerts?…&severity&source&status&owner (comma lists) → */
export type AlertsResponse = Paginated<AlertItem> & { unread: number }

/** PATCH /alerts/:id */
export interface AlertUpdateRequest {
  status?: AlertStatus
  owner?: string | null
  read?: boolean
  snoozedUntil?: ISODate | null
}

/** POST /alerts/bulk */
export interface AlertBulkRequest extends AlertUpdateRequest {
  ids: string[]
}

export interface AlertRule {
  id: string
  name: string
  metric:
    | 'tacos'
    | 'acos'
    | 'sales_change'
    | 'days_of_cover'
    | 'buy_box_pct'
    | 'rating'
    | 'spend_no_sales'
  condition: 'above' | 'below' | 'drops_by' | 'rises_by'
  threshold: number
  marketplace: MarketplaceFilter
  channel: 'slack' | 'clickup' | 'email'
  severity: Severity
  enabled: boolean
  lastTriggeredAt: ISODateTime | null
}

/** GET /alerts/rules → AlertRule[]; PUT /alerts/rules/:id with AlertRule → AlertRule */
export type AlertRulesResponse = AlertRule[]

/* ───────────────────────────── Reviews (weekly / monthly) ───────────────────────────── */

export type ReviewStatus = 'draft' | 'in_review' | 'approved'

export interface Mover {
  asin: string
  title: string
  sales: number
  change: number
  delta: number
}

export interface Comment {
  id: string
  author: string
  body: string
  createdAt: ISODateTime
  resolved: boolean
  replies: Array<{ id: string; author: string; body: string; createdAt: ISODateTime }>
}

export interface ReviewSection {
  marketplace: MarketplaceCode
  currency: Currency
  status: ReviewStatus
  /** Rich text (HTML) narrative; AI-drafted, then edited by the team */
  narrativeHtml: string
  kpis: {
    sales: MetricValue
    units: MetricValue
    tacos: MetricValue
    margin: MetricValue
  }
  gainers: Mover[]
  losers: Mover[]
  risks: Array<{ severity: Severity; text: string }>
  comments: Comment[]
  updatedAt: ISODateTime
  updatedBy: string
  approvedBy: string | null
}

export interface ReviewVersion {
  id: string
  label: string
  author: string
  createdAt: ISODateTime
  marketplace: MarketplaceCode
  summary: string
}

/** GET /reviews/:type (weekly|monthly) → */
export interface ReviewDocument {
  id: string
  type: 'weekly' | 'monthly'
  title: string
  period: PeriodContext
  sections: ReviewSection[]
  versions: ReviewVersion[]
  recipients: string[]
}

/** PATCH /reviews/:type/:marketplace */
export interface ReviewSectionUpdate {
  narrativeHtml?: string
  status?: ReviewStatus
}

/* ───────────────────────────── Ask the Data ───────────────────────────── */

/** POST /ask */
export interface AskRequest extends Omit<ListQuery, 'page' | 'pageSize' | 'sort'> {
  question: string
}

export type AskVisualization =
  | {
      type: 'line' | 'bar'
      xLabel: string
      yFormat: 'money' | 'percent' | 'number'
      categories: string[]
      series: Array<{ name: string; data: number[] }>
    }
  | {
      type: 'table'
      columns: Array<{
        key: string
        label: string
        format: 'money' | 'percent' | 'number' | 'text'
      }>
      rows: Array<Record<string, string | number>>
    }

export interface AskResponse {
  id: string
  question: string
  answer: string
  currency: Currency
  visualization: AskVisualization | null
  query: string
  suggestions: string[]
  /** 'rules' (built-in engine) or the model that worded the answer, e.g. 'claude-opus-5-5' */
  engine?: string
}

/** GET /ask/suggestions → */
export type AskSuggestionsResponse = string[]

/* ───────────────────────────── Team workspace ───────────────────────────── */

export type TaskStatus = 'todo' | 'in_progress' | 'done'

export interface WorkspaceTask {
  id: string
  title: string
  status: TaskStatus
  assignee: string
  marketplace: MarketplaceCode | null
  dueDate: ISODate
  priority: 'urgent' | 'high' | 'normal' | 'low'
  tags: string[]
  clickupUrl: string
  order: number
}

export interface ActivityItem {
  id: string
  actor: string
  action: string
  target: string
  createdAt: ISODateTime
  icon: string
}

export interface MarketplaceNote {
  marketplace: MarketplaceCode
  body: string
  updatedAt: ISODateTime
  updatedBy: string
}

/** GET /workspace → */
export interface WorkspaceResponse {
  tasks: WorkspaceTask[]
  activity: ActivityItem[]
  notes: MarketplaceNote[]
  members: TeamMember[]
}

/** PATCH /workspace/tasks/:id */
export interface TaskUpdateRequest {
  status?: TaskStatus
  order?: number
  assignee?: string
}

/* ───────────────────────────── Settings ───────────────────────────── */

export interface TeamMember {
  id: string
  name: string
  email: string
  role: Role
  status: 'active' | 'invited' | 'disabled'
  clients: string[]
  lastActiveAt: ISODateTime | null
}

export type ConnectionStatus = 'connected' | 'error' | 'not_connected'

export interface DataConnection {
  id: 'amazon_sp_api' | 'amazon_ads' | 'clickup' | 'google_sheets' | 'meta_ads'
  name: string
  description: string
  status: ConnectionStatus
  lastSyncAt: ISODateTime | null
  detail: string | null
  accounts: string[]
}

export interface MonthlyGoal {
  marketplace: MarketplaceCode
  month: string
  salesTarget: number
  marginTarget: number
  tacosCeiling: number
  currency: Currency
}

export interface NotificationPrefs {
  channels: { email: boolean; slack: boolean; clickup: boolean }
  digest: 'none' | 'daily' | 'weekly'
  events: Record<
    'critical_alerts' | 'review_ready' | 'review_approved' | 'sync_errors' | 'mentions',
    boolean
  >
}

export interface UserProfile {
  name: string
  email: string
  timezone: string
  avatarUrl: string | null
  defaultMarketplace: MarketplaceFilter
}

/** GET /account → the signed-in user's own settings (every role) */
export interface AccountResponse {
  profile: UserProfile
  notifications: NotificationPrefs
}

/** GET /team/members → people work can be assigned to (alerts, tasks) */
export type TeamMembersResponse = TeamMember[]

/** GET /settings → */
export interface SettingsResponse {
  profile: UserProfile
  users: TeamMember[]
  clients: Client[]
  connections: DataConnection[]
  goals: MonthlyGoal[]
  notifications: NotificationPrefs
}

/** PUT /settings/profile → UserProfile (email is read-only) */
export type UpdateProfileRequest = Partial<Omit<UserProfile, 'email'>>

/** POST /settings/users/invite */
export interface InviteUserRequest {
  email: string
  role: Role
  clients: string[]
}

/** POST /settings/clients */
export interface CreateClientRequest {
  name: string
  marketplaces: MarketplaceCode[]
  timezone: string
  sellerIds?: Partial<Record<MarketplaceCode, string | null>>
}

/** PATCH /settings/clients/:id (marketplaces cannot change) */
export interface UpdateClientRequest {
  name?: string
  timezone?: string
  /** Marketplaces to add to the client (existing ones are never removed) */
  addMarketplaces?: MarketplaceCode[]
  sellerIds?: Partial<Record<MarketplaceCode, string | null>>
}

/** PUT /settings/goals */
export type UpdateGoalsRequest = MonthlyGoal[]

/* ─────────────────────── Product catalog (manual) ─────────────────────── */

/** GET /products/:asin/catalog, and the result of POST /products and PATCH /products/:asin */
export interface CatalogProduct {
  asin: string
  title: string
  sku: string | null
  parentAsin: string | null
  brand: string | null
  category: string
  imageUrl: string | null
  launchDate: string | null
  /** Marketplaces the product is listed in → price in local currency (null = unknown) */
  listings: Partial<Record<MarketplaceCode, number | null>>
}

/** POST /products (asin and listings required) and PATCH /products/:asin (all optional, no asin) */
export interface SaveProductRequest {
  asin?: string
  title?: string
  sku?: string | null
  parentAsin?: string | null
  /** Title for a parent ASIN that is not in the catalog yet */
  parentTitle?: string | null
  brand?: string | null
  category?: string | null
  imageUrl?: string | null
  launchDate?: string | null
  listings?: Partial<Record<MarketplaceCode, number | null>>
}

/* ───────────────────────────── Data Feeder ───────────────────────────── */

export type ImportType =
  | 'marketplace_daily_metrics'
  | 'product_daily_metrics'
  /** Sellerboard Orders report: order lines summed per ASIN and day into the per-ASIN facts */
  | 'product_order_lines'
  /** Sellerboard Products report: one row per product for a date range, spread over its days */
  | 'product_period_report'
  | 'marketplace_period_metrics'
  | 'product_costs'
  | 'products'
  | 'shopify_daily_metrics'
  | 'shopify_period_costs'
export type ImportSource =
  | 'scale_insights'
  | 'sellerboard'
  | 'sellerboard_orders'
  | 'sellerboard_products'
  | 'shopify'
  | 'template'
  | 'meta_ads'
  | 'generic'
export type ImportStatus = 'uploaded' | 'preview_ready' | 'committed' | 'failed'
export type ImportRowStatus =
  'valid' | 'invalid' | 'duplicate' | 'identical' | 'conflict' | 'imported' | 'replaced'
export type ImportFieldType =
  | 'date'
  | 'money'
  /** A ratio as exported (percentages as fractions), kept for reference */
  | 'ratio'
  | 'integer'
  | 'currency'
  | 'market'
  | 'dashboard_marketplace'
  | 'asin'
  /** An ASIN, or "NA" for a line that belongs to no product */
  | 'asin_or_none'
  | 'text'
  | 'url'
export type DateFormatChoice = 'auto' | 'm/d/Y' | 'd/m/Y'

/** GET /data-feeder/meta → what can be imported and recorded */
export interface DataFeederMeta {
  types: Array<{
    key: ImportType
    label: string
    fields: Array<{ key: string; label: string; type: ImportFieldType; required: boolean }>
  }>
  sources: Array<{ key: ImportSource; label: string; types: ImportType[]; note: string }>
  /** Amazon marketplaces accepted on imports and fees (wider than MarketplaceCode) */
  markets: Array<{ code: string; currency: string }>
  currencies: string[]
  feeCategories: Array<{
    key: string
    label: string
    /** null = every marketplace */
    markets: string[] | null
    /** Already part of the per-ASIN facts; manual entries are for reconciliation only */
    coveredByAsinFacts: boolean
  }>
  limits: { maxFileBytes: number; maxRows: number }
}

export interface ImportCounts {
  total: number
  /** Ready to import (preview) */
  valid: number
  /** Invalid or duplicated inside the file */
  rejected: number
  /** Already stored with the same values (skipped) */
  identical: number
  /** Already stored with different values (never overwritten) */
  conflict: number
  imported: number
  /** Stored rows an earlier import of the same report has and this file no longer does (removed on confirm) */
  removed: number
}

/** GET /data-feeder/imports → items */
export interface ImportBatchSummary {
  id: string
  client: string
  importType: ImportType
  source: ImportSource
  status: ImportStatus
  filename: string
  fileFormat: 'csv' | 'xlsx'
  fileSize: number
  market: string | null
  currency: string | null
  periodStart: ISODate | null
  periodEnd: ISODate | null
  counts: ImportCounts
  errorSummary: string | null
  uploadedBy: string
  uploadedAt: ISODateTime
  committedAt: ISODateTime | null
  committedBy: string | null
  fileAvailable: boolean
}

/** POST /data-feeder/imports, GET/POST …/imports/:id[/preview|/confirm|/retry] → */
export interface ImportBatchDetail extends ImportBatchSummary {
  sheets: string[]
  sheet: string | null
  headerRow: number | null
  dateFormat: DateFormatChoice
  mappingVersion: number
  columns: Array<{
    index: number
    header: string
    field: string | null
    status: 'mapped' | 'unmapped' | 'ignored'
  }>
  fields: Array<{
    key: string
    label: string
    type: ImportFieldType
    required: boolean
    /** Mapped column index */
    column: number | null
  }>
  sampleRows: Array<{ row: number; cells: string[] }>
  /** Set once validated; send it back to confirm (stale previews are refused) */
  previewHash: string | null
  previewedAt: ISODateTime | null
}

export type ImportBatchesResponse = Paginated<ImportBatchSummary>

/** POST /data-feeder/imports/:id/preview (all optional; mapping is a patch, null unmaps) */
export interface ImportPreviewRequest {
  mapping?: Record<string, number | null>
  sheet?: string | null
  headerRow?: number | null
  market?: string | null
  currency?: string | null
  periodStart?: ISODate | null
  periodEnd?: ISODate | null
  dateFormat?: DateFormatChoice
}

export interface ImportRowOutcome {
  rowNumber: number
  status: ImportRowStatus
  values: Record<string, string | number | null> | null
  sourceValues: Record<string, string>
  errors: string[]
  warnings: string[]
}

/** GET /data-feeder/imports/:id/rows?status= → */
export type ImportRowsResponse = Paginated<ImportRowOutcome>

export interface AuditEntry {
  id: string
  event: string
  actor: string
  at: ISODateTime
  subjectId: string
  before: Record<string, unknown> | null
  after: Record<string, unknown> | null
  meta: Record<string, unknown> | null
}

export type CogsStatus = 'configured' | 'partial' | 'unconfigured'

/** GET /data-feeder/cogs → items: the cost that applies on `date` per marketplace */
export interface CogsProductRow {
  asin: string
  parentAsin: string | null
  sku: string | null
  title: string
  productId: string
  marketplaces: MarketplaceCode[]
  status: CogsStatus
  costs: Array<{
    marketplace: MarketplaceCode
    unitCost: number | null
    currency: string | null
    effectiveFrom: ISODate | null
    appliesFrom: 'marketplace' | 'default' | null
    entryId: string | null
  }>
  /** Costs that start after `date` */
  scheduled: number
  lastUpdatedAt: ISODateTime | null
  lastUpdatedBy: string | null
}

export type CogsResponse = Paginated<CogsProductRow> & { date: ISODate }

export interface ProductCostEntry {
  id: string
  /** null = default cost for every marketplace (USD) */
  marketplace: MarketplaceCode | null
  unitCost: number
  currency: string
  effectiveFrom: ISODate
  supplierCost: number | null
  notes: string | null
  reference: string | null
  source: 'manual' | 'import'
  importBatchId: string | null
  createdBy: string
  createdAt: ISODateTime
  supersededAt: ISODateTime | null
  changeReason: string | null
  active: boolean
}

/** GET /data-feeder/cogs/:asin → */
export interface CogsHistoryResponse {
  asin: string
  sku: string | null
  title: string
  entries: ProductCostEntry[]
  audit: AuditEntry[]
}

/** POST /data-feeder/cogs (reason required to correct a cost with the same effective date) */
export interface SaveCostRequest {
  asin: string
  marketplace: MarketplaceCode | null
  unitCost: number
  currency: string
  effectiveFrom: ISODate
  supplierCost?: number | null
  notes?: string | null
  reference?: string | null
  reason?: string | null
}

export interface AmazonFeeEntry {
  /** This version */
  id: string
  /** Stable id across versions */
  entryId: string
  version: number
  status: 'active' | 'superseded' | 'void'
  market: string
  category: string
  categoryLabel: string
  periodStart: ISODate
  periodEnd: ISODate
  /** Positive = charged, negative = credit */
  amount: number
  currency: string
  referenceType: 'order' | 'sku' | 'asin' | 'settlement' | 'other' | null
  reference: string | null
  notes: string | null
  sourceDescription: string | null
  changeReason: string | null
  createdBy: string
  createdAt: ISODateTime
  updatedAt: ISODateTime
  coveredByAsinFacts: boolean
}

/** GET /data-feeder/fees → */
export type FeesResponse = Paginated<AmazonFeeEntry> & {
  totals: Array<{ currency: string; total: number; count: number }>
}

/** POST /data-feeder/fees, PUT /data-feeder/fees/:entryId (reason required on PUT) */
export interface SaveFeeRequest {
  market: string
  category: string
  periodStart: ISODate
  periodEnd: ISODate
  amount: number
  currency: string
  referenceType?: AmazonFeeEntry['referenceType']
  reference?: string | null
  notes?: string | null
  sourceDescription?: string | null
  /** Record it even though an identical entry exists (otherwise 409) */
  confirmDuplicate?: boolean
  reason?: string
}

/** GET /data-feeder/fees/:entryId → */
export interface FeeHistoryResponse {
  entryId: string
  versions: AmazonFeeEntry[]
  audit: AuditEntry[]
}

/* ───────────── Shopify period financials (Data Feeder › Shopify) ───────────── */

/** One period of the bi-weekly sheet's SHOPIFY PROFIT tab. Amounts in USD; null = not entered. */
export interface ShopifyFinancialsInput {
  periodStart: ISODate
  periodEnd: ISODate
  shopifySales: number | null
  shippingCosts: number | null
  paymentFees: number | null
  costOfGoods: number | null
  taxes: number | null
  metaAdSpend: number | null
  googleAdSpend: number | null
  mcfFees: number | null
  metaAdSales?: number | null
  metaAdOrders?: number | null
  metaClicks?: number | null
  metaImpressions?: number | null
  metaAddsToCart?: number | null
  metaContentViews?: number | null
  notes?: string | null
}

export interface ShopifyFinancialsEntry extends Required<ShopifyFinancialsInput> {
  id: number
  /** 'manual' (typed in) or the import source ('sellerboard', 'meta_ads', 'generic') */
  source: string
  currency: Currency
  importBatchId: number | null
  updatedBy: string | null
  updatedAt: string | null
  /** Shopify Sales − every cost, when all eight inputs are present */
  contributionProfit: number | null
}

/** GET /data-feeder/shopify-financials → */
export interface ShopifyFinancialsResponse {
  items: ShopifyFinancialsEntry[]
}

/* ───────────────────────────── Target Planner ───────────────────────────── */

/** Metrics a monthly target can be set for (net profit needs `profit.view`) */
export type TargetMetricKey =
  'sales' | 'units' | 'orders' | 'adSpend' | 'adSales' | 'acos' | 'tacos' | 'netProfit'

export interface TargetMetricDef {
  key: TargetMetricKey
  label: string
  /** money in the plan's currency, count, or ratio (fraction: 0.25 = 25 %) */
  kind: 'money' | 'count' | 'ratio'
  /** sum: monthly target = sum of the periods; ratio: recomputed from numerator ÷ denominator */
  aggregation: 'sum' | 'ratio'
  /** higher is better, lower is better (ACOS, TACoS), or a budget to land on (ad spend) */
  direction: 'higher' | 'lower' | 'budget'
  numerator: TargetMetricKey | null
  denominator: TargetMetricKey | null
}

/**
 * achieved / ahead (green) · on_track (blue) · behind (amber) · at_risk (red) ·
 * not_started, awaiting_data, no_target (neutral)
 */
export type TargetStatus =
  | 'achieved'
  | 'ahead'
  | 'on_track'
  | 'behind'
  | 'at_risk'
  | 'not_started'
  | 'awaiting_data'
  | 'no_target'

/** upcoming: calendar not there yet; awaiting_data: started but no day with data yet */
export type TargetPeriodState = 'upcoming' | 'awaiting_data' | 'in_progress' | 'completed'

export interface TargetPeriod {
  /** 1-based */
  number: number
  start: ISODate
  end: ISODate
  days: number
}

export interface TargetValue {
  period: number
  metric: TargetMetricKey
  /** Money in the plan's currency, counts, or ratios as fractions */
  value: number
}

export interface TargetPlan {
  id: number
  /** A marketplace code or ALL (ALL plans are in USD when several marketplaces roll up) */
  marketplace: MarketplaceFilter
  /** YYYY-MM */
  month: string
  currency: Currency
  /** Last day of every period but the final one, e.g. [10, 20] */
  periodEndDays: number[]
  periods: TargetPeriod[]
  targets: TargetValue[]
  notes: string | null
  createdBy: string | null
  updatedBy: string | null
  createdAt: ISODateTime | null
  updatedAt: ISODateTime | null
}

/** GET /targets/plan?client&marketplace&month → */
export interface TargetPlanResponse {
  plan: TargetPlan | null
  /** The plan's periods, or the default split of the month when there is no plan yet */
  periods: TargetPeriod[]
  currency: Currency
  metrics: TargetMetricDef[]
  canEdit: boolean
  previousMonth: { month: string; hasTargets: boolean }
}

/** GET /targets/plans?client[&marketplace] → TargetPlanSummary[] (newest first) */
export interface TargetPlanSummary {
  id: number
  marketplace: MarketplaceFilter
  month: string
  currency: Currency
  targetCount: number
  updatedBy: string | null
  updatedAt: ISODateTime | null
}

export interface TargetValueInput {
  period: number
  metric: TargetMetricKey
  /** null removes the target */
  value: number | null
}

/** POST /targets/plans?client → TargetPlan (201; 409 when the month already has a plan) */
export interface CreateTargetPlanRequest {
  marketplace: MarketplaceFilter
  month: string
  /** Optional custom boundaries; default [10, 20] */
  periodEndDays?: number[]
  notes?: string | null
  targets?: TargetValueInput[]
  /** Stored with every logged change */
  reason?: string | null
}

/** PUT /targets/plans/:id?client → TargetPlan. Unchanged values are not logged. */
export interface UpdateTargetPlanRequest {
  targets?: TargetValueInput[]
  notes?: string | null
  reason?: string | null
}

/** POST /targets/plans/copy?client → TargetPlan (201). `month` is the destination. */
export interface CopyTargetsRequest {
  marketplace: MarketplaceFilter
  month: string
  /** Scale additive targets by period length (ratios are copied unchanged) */
  prorate?: boolean
}

export interface TargetChange {
  id: number
  at: ISODateTime | null
  user: string
  action: 'plan_created' | 'created' | 'updated' | 'removed' | 'copied'
  period: number | null
  metric: TargetMetricKey | null
  oldValue: number | null
  newValue: number | null
  reason: string | null
}

export interface TargetNote {
  id: number
  at: ISODateTime | null
  user: string
  period: number | null
  metric: TargetMetricKey | null
  body: string
}

/** GET /targets/plans/:id/history?client → (newest first) */
export interface TargetHistoryResponse {
  changes: TargetChange[]
  notes: TargetNote[]
}

/** POST /targets/plans/:id/notes?client → TargetNote (201) */
export interface CreateTargetNoteRequest {
  body: string
  period?: number | null
  metric?: TargetMetricKey | null
}

/**
 * Target vs actual of one metric over a period or the month. Achievements are fractions
 * (1.2 = 120 %). Target-dependent fields are null without a target; ratio metrics have no
 * achievement, remaining or daily figures (see requiredRatio instead).
 */
export interface MetricPerformance {
  metric: TargetMetricKey
  target: number | null
  /** Actual to date; for ratios numerator ÷ denominator (null when the denominator is 0) */
  actual: number | null
  /** actual ÷ target */
  achievement: number | null
  /** max(target − actual, 0) */
  remaining: number | null
  /** remaining ÷ remaining days (null when no days remain) */
  requiredDaily: number | null
  /** actual ÷ elapsed days */
  currentDaily: number | null
  /** current daily × total days (ratios: the ratio to date) */
  projected: number | null
  /** projected ÷ target */
  projectedAchievement: number | null
  /** target × elapsed ÷ total days (months: the sum over periods) */
  expectedToDate: number | null
  /** actual − expected to date (ratios: actual − target, in ratio points) */
  variance: number | null
  status: TargetStatus
  /** Ratios only: what the rest of the period must run at to land on the target */
  requiredRatio?: number | null
  numerator?: number
  denominator?: number
}

export interface PeriodPerformance {
  period: TargetPeriod
  state: TargetPeriodState
  elapsedDays: number
  remainingDays: number
  /** Sales status when sales has a target, else the worst metric status */
  status: TargetStatus
  metrics: MetricPerformance[]
}

/** Additive metrics (ratios are derived from their cumulative parts) */
export type TargetAdditiveKey = Exclude<TargetMetricKey, 'acos' | 'tacos'>

/** One elapsed day of the month */
export type TargetDailyRow = { date: ISODate; hasData: boolean } & Partial<
  Record<TargetAdditiveKey, number>
>

/** GET /targets/performance?client&marketplace&month → */
export interface TargetPerformanceResponse {
  marketplace: MarketplaceFilter
  month: string
  currency: Currency
  /** The plan was created in another currency (the client's marketplaces changed since) */
  currencyMismatch: boolean
  /** Last day counted as elapsed: yesterday in the client's timezone, or the last day with data */
  asOf: ISODate | null
  /** Today in the client's reporting timezone */
  today: ISODate
  timezone: string
  /** Latest day with data across the selected marketplaces */
  dataThrough: ISODate | null
  /** When the underlying reporting data last changed (import or sync) */
  lastUpdatedAt: ISODateTime | null
  metrics: TargetMetricDef[]
  plan: TargetPlan | null
  summary: {
    days: number
    elapsedDays: number
    remainingDays: number
    state: TargetPeriodState
    status: TargetStatus
    metrics: MetricPerformance[]
  }
  periods: PeriodPerformance[]
  daily: TargetDailyRow[]
  canEdit: boolean
}

/** A row of the Target Planner breakdown (the "Product Performance" sheet view) */
export type TargetBreakdownMetricKey =
  | 'sales'
  | 'units'
  | 'asp'
  | 'promo'
  | 'refunds'
  | 'amazonFees'
  | 'fbaFees'
  | 'referralFees'
  | 'cogs'
  | 'adSpend'
  | 'tacos'
  | 'netProfit'
  | 'margin'
  | 'contributionProfit'
  | 'contributionMargin'
  | 'sessions'
  | 'conversion'

export interface TargetBreakdownMetricDef {
  key: TargetBreakdownMetricKey
  label: string
  kind: 'money' | 'count' | 'ratio'
  /** Whether a rise is good (higher) or bad (lower: costs, TACoS) */
  direction: 'higher' | 'lower'
  /** A cost: shown as a negative amount, like the sheet */
  cost: boolean
  /** Only the account block has this row */
  accountOnly: boolean
}

/** Metric → value; null where a ratio has no denominator */
export type TargetBreakdownValues = Partial<Record<TargetBreakdownMetricKey, number | null>>

export interface TargetBreakdownRange {
  from: ISODate
  to: ISODate
}

export interface TargetBreakdownPeriod {
  number: number
  start: ISODate
  end: ISODate
  days: number
  state: TargetPeriodState
  elapsedDays: number
  /** First days of the period (mid-period checkpoint) */
  checkpoint: TargetBreakdownRange
  /** The same number of days right before the period */
  previous: TargetBreakdownRange
  /** The same calendar days last year */
  ly: TargetBreakdownRange
  previousLy: TargetBreakdownRange
}

export interface TargetBreakdownBlockPeriod {
  number: number
  /** Forecast ("PREDICTION ★") of the period; the account's is the sum of its parents */
  forecast: TargetBreakdownValues | null
  /** Actual so far ÷ forecast (1 = 100 %) */
  vsForecast: TargetBreakdownValues | null
  /** Null until the period has elapsed days */
  actual: TargetBreakdownValues | null
  checkpoint: TargetBreakdownValues | null
  /** Null until the whole previous window has elapsed */
  previous: TargetBreakdownValues | null
  previousLy: TargetBreakdownValues
  ly: TargetBreakdownValues
  /**
   * Changes against the same number of days of the previous window (wow) and of last year
   * (yoy): relative for amounts and counts (0.12 = +12 %), point differences for ratios.
   */
  wow: TargetBreakdownValues | null
  yoy: TargetBreakdownValues | null
}

export interface TargetBreakdownBlock {
  periods: TargetBreakdownBlockPeriod[]
  month: {
    actual: TargetBreakdownValues | null
    forecast: TargetBreakdownValues | null
    vsForecast: TargetBreakdownValues | null
    ly: TargetBreakdownValues
    yoy: TargetBreakdownValues | null
  }
}

export interface TargetBreakdownParent extends TargetBreakdownBlock {
  key: string
  asin: string
  title: string
  imageUrl: string | null
  /** Available units in the latest inventory snapshot; null when there is none */
  stock: number | null
  childCount: number
}

/** GET /targets/breakdown?client&marketplace&month */
export interface TargetBreakdownResponse {
  month: string
  marketplace: MarketplaceFilter
  currency: Currency
  asOf: ISODate | null
  dataThrough: ISODate | null
  lastUpdatedAt: ISODateTime | null
  timezone: string
  checkpointDays: number
  /** Whether any parent has a forecast this month */
  hasForecast: boolean
  /** The side the signed-in user writes: BD team (staff) or client (client viewers) */
  feedbackSide: TargetFeedbackSide
  /** Feedback slots that have text */
  feedback: TargetFeedbackSlot[]
  /** Where the account block comes from: imported marketplace totals or per-ASIN facts */
  accountSource: 'imported' | 'products'
  metrics: TargetBreakdownMetricDef[]
  periods: TargetBreakdownPeriod[]
  monthLy: TargetBreakdownRange
  account: TargetBreakdownBlock & {
    /** The plan's targets for rows defined the same way (sales, units, ad spend, TACoS) */
    targets: {
      periods: Record<string, TargetBreakdownValues>
      month: TargetBreakdownValues
    } | null
  }
  parents: TargetBreakdownParent[]
}

export type TargetFeedbackSide = 'team' | 'client'

export interface TargetFeedbackEntry {
  body: string
  by: string
  at: ISODateTime | null
}

/** Feedback of the account (parent null) or a parent, for a period or the month (period null) */
export interface TargetFeedbackSlot {
  parent: string | null
  period: number | null
  team: TargetFeedbackEntry | null
  client: TargetFeedbackEntry | null
}

/** PUT /targets/feedback — an empty body removes the user's side of the slot */
export interface SaveTargetFeedbackRequest {
  marketplace: MarketplaceFilter
  month: string
  parent: string | null
  period: number | null
  body: string
}

export type TargetForecastBase = 'ly' | 'previous' | 'manual'

export interface TargetForecastSummary {
  sales: number
  units: number
  adSpend: number
}

export interface TargetForecastRow {
  key: string
  asin: string
  title: string
  imageUrl: string | null
  stock: number | null
  childCount: number
  /** Month totals of each base: same days last year, and the days before the month scaled */
  base: { ly: TargetForecastSummary; previous: TargetForecastSummary }
  setting: {
    base: TargetForecastBase
    /** Fractions: 0.15 = +15 % */
    salesGrowth: number
    adGrowth: number
    manualSales: number | null
    manualAdSpend: number | null
    updatedBy: string | null
    updatedAt: ISODateTime | null
  } | null
  /** Current month forecast (whatever made it) */
  forecast: TargetForecastSummary | null
  /** growth: from a saved setting; manual / demo: values without a setting */
  source: 'growth' | 'manual' | 'demo' | null
}

/** GET /targets/forecasts?client&marketplace&month */
export interface TargetForecastResponse {
  month: string
  marketplace: MarketplaceFilter
  currency: Currency
  planId: number | null
  periods: Array<{ number: number; start: ISODate; end: ISODate; days: number }>
  previousRange: { from: ISODate; to: ISODate }
  lyRange: { from: ISODate; to: ISODate }
  parents: TargetForecastRow[]
  canEdit: boolean
}

/** PUT /targets/forecasts — base none removes the parent's forecast */
export interface SaveTargetForecastsRequest {
  marketplace: MarketplaceFilter
  month: string
  parents: Array<{
    parent: string
    base: TargetForecastBase | 'none'
    salesGrowth?: number
    adGrowth?: number
    manualSales?: number | null
    manualAdSpend?: number | null
  }>
}

/** GET /targets/summary?client&marketplace&year → planned months of a year */
export interface TargetSummaryResponse {
  marketplace: MarketplaceFilter
  year: number
  currency: Currency
  months: Array<{
    month: string
    planId: number | null
    state: TargetPeriodState
    status: TargetStatus
    sales: MetricPerformance | null
    netProfit: MetricPerformance | null
  }>
}

/* ── Money Back (Sellerboard Money Back › Returns and › Lost & Damaged) ── */

export type MoneyBackType = 'returns' | 'lost-damaged'
/** "Reimbursement Status" in the team's sheet; new = still to file */
export type MoneyBackCaseStatus =
  | 'new'
  | 'case_opened'
  | 'wait_60_days'
  | 'reimbursed'
  | 'partially_reimbursed'
  | 'quantity_reimbursed'
  | 'inventory_found'
  | 'returnless_resolution'
  | 'partial_refund'
  | 'denied'
  | 'resolved'
  | 'excluded'
/** "Status" column of the sheet: what happened to the unit */
export type MoneyBackDisposition =
  'sellable' | 'unsellable' | 'customer_damaged' | 'defective' | 'carrier_damaged'
export type MoneyBackMatch = 'asin' | 'sku' | 'title' | 'manual' | 'none'
export type MoneyBackView = 'open' | 'claimable' | 'waiting' | 'closed' | 'lapsed' | 'all'

export interface MoneyBackAmount {
  value: number
  count: number
}

/** GET /money-back/:type/summary?client&marketplace */
export interface MoneyBackSummary {
  currency: Currency
  claimable: MoneyBackAmount & { units: number }
  watching: MoneyBackAmount
  inCase: MoneyBackAmount
  recovered: MoneyBackAmount
  denied: { count: number }
  lapsed: MoneyBackAmount
  /** Recovered ÷ value of closed cases (reimbursed, partly reimbursed, denied) */
  recoveryRate: number | null
  reportTotal: number
  latestItems: number
  unmatched: number
  units: {
    lost: number
    damaged: number
    found: number
    reimbursed: number
    missing: number
  } | null
  pipeline: Array<{ status: MoneyBackCaseStatus; count: number; value: number }>
  /** Claims (and units) per disposition, like the sheet's header row */
  dispositions: Array<{ disposition: MoneyBackDisposition; count: number; units: number }>
  /** Units to return (Returns) or lost + damaged units (L&D) across tracked claims */
  totalUnits: number
  byProduct: Array<{
    asin: string | null
    title: string
    image: string | null
    items: number
    units: number
    value: number
  }>
  byMonth: Array<{ month: string; items: number; value: number }>
  lastImport: { id: number; fileName: string; at: string; by: string | null; rows: number } | null
}

export interface MoneyBackEvent {
  date: string
  transactionId: string
  type: 'lost' | 'damaged' | 'found' | 'reimbursed' | null
  units: number
}

export interface MoneyBackItem {
  id: number
  marketplace: MarketplaceCode | null
  currency: Currency
  product: {
    id: number | null
    asin: string | null
    sku: string | null
    /** As exported by Sellerboard */
    name: string
    catalogTitle: string | null
    image: string | null
    match: MoneyBackMatch
  }
  orderId: string | null
  refundDate: string | null
  orderDate: string | null
  unitsSold: number | null
  saleAmount: number | null
  unitsToReturn: number | null
  refundedAmount: number | null
  unitsReceived: number | null
  daysSinceClaim: number | null
  reimbursedCash: number | null
  reimbursedInventory: number | null
  units: {
    lost: number | null
    damaged: number | null
    found: number | null
    reimbursed: number | null
    missing: number | null
  } | null
  lastEventDate: string | null
  events: MoneyBackEvent[]
  estimatedAmount: number | null
  reportStatus: string | null
  caseStatus: MoneyBackCaseStatus
  caseId: string | null
  disposition: MoneyBackDisposition | null
  reimbursedAmount: number | null
  comments: string | null
  caseUpdatedBy: string | null
  caseUpdatedAt: string | null
  inLatestReport: boolean
  firstSeenAt: string | null
}

export interface MoneyBackItemsResponse {
  total: number
  page: number
  pageSize: number
  items: MoneyBackItem[]
}

/** POST /money-back/:type/imports?client (multipart: file, dryRun, marketplace) */
export interface MoneyBackImportResult {
  dryRun: boolean
  fileName: string
  rows: number
  items: number
  new: number
  updated: number
  dropped: number
  reportTotal: number
  matched: { asin: number; sku: number; title: number }
  unmatched: Array<{
    asin: string | null
    sku: string | null
    name: string
    rows: number
    reason: string
  }>
  unmatchedRows: number
  sameFileAsImport: number | null
  importId: number | null
}

/** PATCH /money-back/items/:id?client */
export interface MoneyBackItemPatch {
  caseStatus?: MoneyBackCaseStatus
  caseId?: string | null
  disposition?: MoneyBackDisposition | null
  reimbursedAmount?: number | null
  comments?: string | null
  productAsin?: string | null
}
