/**
 * Response builders for the analytics endpoints. Route handlers stay one-liners.
 */
import type {
  DailyComparisonPoint,
  ForecastResponse,
  Granularity,
  InventoryRow,
  Launch,
  LaunchCurveResponse,
  LaunchesResponse,
  MarketplaceBreakdownRow,
  MarketplaceCode,
  OverviewResponse,
  ProductCard,
  ProductDetailResponse,
  ProfitAsinRow,
  ProfitResponse,
  SalesAsinRow,
  SalesAsinsResponse,
  SalesResponse,
  SalesTrendPoint,
  StockHealth,
  WaterfallStep,
} from '~~/app/types/api'
import { addDays, bucketStart, daysBetween, eachDay, toDayNum } from '~~/shared/utils/period'
import { listAlerts, TACOS_CEILING } from './alerts'
import {
  type Catalog,
  CURRENCY,
  DATA_END,
  DATA_START,
  FX_TO_USD,
  type Parent,
  priceIn,
  type Product,
} from './catalog'
import { checklist, goalPacing } from './content'
import {
  addFacts,
  byAsin,
  byDay,
  byMarketplace,
  derive,
  emptyFacts,
  type Facts,
  type Scope,
  seasonFactor,
  totals,
} from './engine'
import { inventoryRows } from './inventory'
import { notesFor } from './notes'
import {
  change,
  F,
  kpi,
  metric,
  paginate,
  type ParsedQuery,
  periodContext,
  round,
  sortRows,
} from './query'
import { between, hashString, mix, rng } from './rng'

/* ───────────── Overview ───────────── */

export function buildOverview(q: ParsedQuery): OverviewResponse {
  const daily = byDay(q.scope, q.current)
  const prevDaily = q.comparison ? byDay(q.scope, q.comparison) : new Map<string, Facts>()
  const lyDaily = byDay(q.scope, q.lastYear)
  const cur = sumMap(daily)
  const prev = q.comparison ? sumMap(prevDaily) : null

  const curDays = eachDay(q.current)
  const prevDays = q.comparison ? eachDay(q.comparison) : []
  const lyDays = eachDay(q.lastYear)
  const points: DailyComparisonPoint[] = curDays.map((date, i) => ({
    date,
    previousDate: prevDays[i] ?? null,
    lastYearDate: lyDays[i] ?? date,
    current: round(daily.get(date)?.sales ?? 0),
    previous: q.comparison ? round(prevDaily.get(prevDays[i] ?? '')?.sales ?? 0) : null,
    lastYear: round(lyDaily.get(lyDays[i] ?? '')?.sales ?? 0),
  }))

  const mpRows = marketplaceBreakdown(q)
  const alerts = listAlerts(q.client).filter(
    (a) => a.status === 'open' && q.mps.includes(a.marketplace),
  )

  return {
    period: periodContext(q),
    kpis: {
      sales: kpi(F.sales, cur, prev, daily, q.current),
      units: kpi(F.units, cur, prev, daily, q.current, 0),
      orders: kpi(F.orders, cur, prev, daily, q.current, 0),
      tacos: kpi(F.tacos, cur, prev, daily, q.current, 4),
      adSalesShare: kpi(F.adShare, cur, prev, daily, q.current, 4),
      contributionMargin: kpi(F.contribution, cur, prev, daily, q.current),
    },
    tacosTarget: TACOS_CEILING,
    daily: points,
    goals: goalPacing(q),
    attention: alerts.slice(0, 6),
    checklist: checklist(q),
    marketplaces: mpRows,
  }
}

function sumMap(m: Map<string, Facts>): Facts {
  const out = emptyFacts()
  for (const f of m.values()) addFacts(out, f)
  return out
}

export function marketplaceBreakdown(q: ParsedQuery): MarketplaceBreakdownRow[] {
  const local: Scope = { ...q.scope, toUsd: false }
  const cur = byMarketplace(local, q.current)
  const prev = byMarketplace(local, q.comparison)
  return q.mps.map((mp) => {
    const f = cur.get(mp) ?? emptyFacts()
    const p = prev.get(mp)
    return {
      marketplace: mp,
      currency: CURRENCY[mp],
      sales: round(f.sales),
      salesUsd: round(f.sales * FX_TO_USD[mp]),
      units: f.units,
      tacos: round(derive.tacos(f), 4),
      margin: round(derive.margin(f), 4),
      salesChange: p ? change(f.sales, p.sales) : null,
      unitsChange: p ? change(f.units, p.units) : null,
    }
  })
}

/* ───────────── Sales ───────────── */

function trendPoints(
  daily: Map<string, Facts>,
  days: string[],
  granularity: Granularity,
): SalesTrendPoint[] {
  const buckets = new Map<string, Facts>()
  for (const d of days) {
    const k = bucketStart(d, granularity)
    addFacts(buckets.get(k) ?? buckets.set(k, emptyFacts()).get(k)!, daily.get(d) ?? emptyFacts())
  }
  return [...buckets.entries()].map(([date, f]) => ({
    date,
    sales: round(f.sales),
    units: f.units,
    orders: f.orders,
    sessions: f.sessions,
    conversionRate: round(derive.conversion(f), 4),
    buyBoxPct: round(derive.buyBox(f), 4),
    averageOrderValue: round(derive.aov(f)),
  }))
}

export function buildSales(q: ParsedQuery): SalesResponse {
  const granularity =
    (['day', 'week', 'month'] as const).find((g) => g === q.raw.granularity) ?? 'day'
  const daily = byDay(q.scope, q.current)
  const prevDaily = q.comparison ? byDay(q.scope, q.comparison) : new Map<string, Facts>()
  const cur = sumMap(daily)
  const prev = q.comparison ? sumMap(prevDaily) : null
  return {
    period: periodContext(q),
    granularity,
    kpis: {
      sales: kpi(F.sales, cur, prev, daily, q.current),
      units: kpi(F.units, cur, prev, daily, q.current, 0),
      sessions: kpi(F.sessions, cur, prev, daily, q.current, 0),
      conversionRate: kpi(F.conversion, cur, prev, daily, q.current, 4),
      buyBoxPct: kpi(F.buyBox, cur, prev, daily, q.current, 4),
      averageOrderValue: kpi(F.aov, cur, prev, daily, q.current),
    },
    trend: trendPoints(daily, eachDay(q.current), granularity),
    comparisonTrend: q.comparison ? trendPoints(prevDaily, eachDay(q.comparison), granularity) : [],
  }
}

function salesRow(
  asin: string,
  meta: { parentAsin: string | null; title: string; sku: string | null; isParent: boolean },
  f: Facts,
  p: Facts | undefined,
  hasComparison: boolean,
): SalesAsinRow {
  return {
    asin,
    ...meta,
    sales: round(f.sales),
    salesChange: hasComparison ? change(f.sales, p?.sales ?? 0) : null,
    units: f.units,
    unitsChange: hasComparison ? change(f.units, p?.units ?? 0) : null,
    orders: f.orders,
    sessions: f.sessions,
    conversionRate: round(derive.conversion(f), 4),
    buyBoxPct: round(derive.buyBox(f), 4),
    averageOrderValue: round(derive.aov(f)),
    adSales: round(f.adSales),
    tacos: round(derive.tacos(f), 4),
  }
}

/** Top-level rows: parents (with children) and standalone products. */
function topLevel(catalog: Catalog, products: Product[]): Array<Parent | Product> {
  const ids = new Set(products.map((p) => p.asin))
  const parents = catalog.parents
    .map((pa) => ({ ...pa, children: pa.children.filter((c) => ids.has(c.asin)) }))
    .filter((pa) => pa.children.length)
  const standalone = products.filter((p) => !p.parentAsin)
  return [...parents, ...standalone]
}

export function buildSalesAsins(q: ParsedQuery): SalesAsinsResponse {
  const cur = byAsin(q.scope, q.current)
  const prev = byAsin(q.scope, q.comparison)
  const has = !!q.comparison
  const products = q.catalog.products.filter(
    (p) => (!q.asins || q.asins.has(p.asin)) && p.marketplaces.some((m) => q.mps.includes(m)),
  )
  const rows: SalesAsinRow[] = topLevel(q.catalog, products).map((node) => {
    if ('children' in node) {
      const children = node.children.map((c) =>
        salesRow(
          c.asin,
          { parentAsin: node.asin, title: c.title, sku: c.sku, isParent: false },
          cur.get(c.asin) ?? emptyFacts(),
          prev.get(c.asin),
          has,
        ),
      )
      const f = node.children.reduce(
        (acc, c) => addFacts(acc, cur.get(c.asin) ?? emptyFacts()),
        emptyFacts(),
      )
      const p = node.children.reduce(
        (acc, c) => addFacts(acc, prev.get(c.asin) ?? emptyFacts()),
        emptyFacts(),
      )
      return {
        ...salesRow(
          node.asin,
          { parentAsin: null, title: node.title, sku: null, isParent: true },
          f,
          p,
          has,
        ),
        children: sortRows(children, q.sort, 'sales'),
      }
    }
    return salesRow(
      node.asin,
      { parentAsin: null, title: node.title, sku: node.sku, isParent: false },
      cur.get(node.asin) ?? emptyFacts(),
      prev.get(node.asin),
      has,
    )
  })
  return { ...paginate(sortRows(rows, q.sort, 'sales'), q), period: periodContext(q) }
}

/* ───────────── Products ───────────── */

const HEALTH_ORDER: StockHealth[] = ['out_of_stock', 'critical', 'low', 'overstock', 'healthy']

function worstStock(rows: InventoryRow[]): { health: StockHealth; cover: number | null } {
  if (!rows.length) return { health: 'healthy', cover: null }
  const worst = [...rows].sort(
    (a, b) => HEALTH_ORDER.indexOf(a.status) - HEALTH_ORDER.indexOf(b.status),
  )[0]!
  return { health: worst.status, cover: worst.daysOfCover }
}

function productCard(q: ParsedQuery, p: Product, f: Facts, prev: Facts | undefined): ProductCard {
  const r = rng(mix(hashString(q.client), p.idx, 303))
  const inv = inventoryRows(q.client).filter(
    (x) => x.asin === p.asin && q.mps.includes(x.marketplace),
  )
  const stock = worstStock(inv)
  const dailyUnits = f.units / Math.max(1, daysBetween(q.current.from, q.current.to) + 1)
  const age = toDayNum(DATA_END) - toDayNum(p.launchDate)
  const mp: MarketplaceCode = q.marketplace === 'ALL' ? 'US' : q.marketplace
  return {
    asin: p.asin,
    parentAsin: p.parentAsin,
    title: p.title,
    sku: p.sku,
    imageUrl: null,
    category: p.category,
    price: priceIn(p, mp),
    rating: p.rating,
    reviewCount: Math.round(p.reviewBase * Math.min(1, age / 900) + 12),
    bsr: f.units ? Math.round((9000 / (dailyUnits + 0.4)) * between(r, 0.7, 1.3)) : null,
    bsrCategory: p.bsrCategory,
    sales: round(f.sales),
    salesChange: q.comparison ? change(f.sales, prev?.sales ?? 0) : null,
    units: f.units,
    marginPct: round(derive.margin(f), 4),
    stockHealth: stock.health,
    daysOfCover: stock.cover,
    launchDate: p.launchDate,
  }
}

export function buildProducts(q: ParsedQuery) {
  const cur = byAsin(q.scope, q.current)
  const prev = byAsin(q.scope, q.comparison)
  const search = (q.raw.search ?? '').toLowerCase()
  const cards = q.catalog.products
    .filter(
      (p) => (!q.asins || q.asins.has(p.asin)) && p.marketplaces.some((m) => q.mps.includes(m)),
    )
    .filter(
      (p) =>
        !search || p.title.toLowerCase().includes(search) || p.asin.toLowerCase().includes(search),
    )
    .map((p) => productCard(q, p, cur.get(p.asin) ?? emptyFacts(), prev.get(p.asin)))
  const key = q.sort?.key === 'margin' ? { ...q.sort, key: 'marginPct' } : q.sort
  return { ...paginate(sortRows(cards, key, 'sales'), q), period: periodContext(q) }
}

const ISSUES = [
  {
    severity: 'medium',
    title: 'Missing A+ content',
    detail:
      'A+ content is not published for this ASIN; conversion is typically 5–10% higher with it.',
  },
  {
    severity: 'low',
    title: 'Only 5 of 7 images',
    detail: 'Add a lifestyle image and an infographic to fill all image slots.',
  },
  {
    severity: 'high',
    title: 'Hazmat Safety Data Sheet expiring',
    detail: 'The SDS on file expires within 30 days. Expired SDS leads to suppression.',
  },
  {
    severity: 'low',
    title: 'Backend search terms over 249 bytes',
    detail: 'Keywords beyond the limit are ignored by Amazon. Trim duplicates.',
  },
] as const

export function buildProductDetail(q: ParsedQuery, asin: string): ProductDetailResponse | null {
  const p = q.catalog.byAsin.get(asin.toUpperCase())
  if (!p) return null
  const scope: Scope = { ...q.scope, asins: new Set([p.asin]) }
  const daily = byDay(scope, q.current)
  const prevDaily = q.comparison ? byDay(scope, q.comparison) : new Map<string, Facts>()
  const cur = sumMap(daily)
  const prev = q.comparison ? sumMap(prevDaily) : null
  const r = rng(mix(hashString(q.client), p.idx, 404))
  const parent = q.catalog.parents.find((x) => x.asin === p.parentAsin)
  const age = toDayNum(DATA_END) - toDayNum(p.launchDate)

  const reviewsTrend = Array.from({ length: 12 }, (_, i) => {
    const d = new Date(Date.UTC(2026, 9 - (11 - i), 1))
    const monthAge = age - (11 - i) * 30
    return {
      month: d.toISOString().slice(0, 7),
      rating: round(Math.min(5, p.rating + Math.sin(i / 2 + p.idx) * 0.12), 1),
      reviews: Math.max(0, Math.round(p.reviewBase * Math.min(1, monthAge / 900))),
      newReviews: monthAge > 0 ? Math.round(p.baseUnits * between(r, 0.4, 1.4)) : 0,
    }
  })

  const issues = ISSUES.filter(
    (_, i) => r() < [0.5, 0.4, p.category === 'resin' ? 0.8 : 0, 0.3][i]!,
  ).map((x, i) => ({
    id: `li_${p.idx}_${i}`,
    ...x,
    detectedAt: addDays(DATA_END, -Math.floor(between(r, 1, 30))),
  }))

  return {
    period: periodContext(q),
    product: {
      ...productCard(q, p, cur, prev ?? undefined),
      brand: p.brand,
      bulletCount: 5,
      imageCount: issues.some((x) => x.title.startsWith('Only')) ? 5 : 7,
      hasAplus: !issues.some((x) => x.title.includes('A+')),
      variations: (parent?.children ?? []).map((c) => ({ asin: c.asin, title: c.shortTitle })),
    },
    kpis: {
      sales: kpi(F.sales, cur, prev, daily, q.current),
      units: kpi(F.units, cur, prev, daily, q.current, 0),
      sessions: kpi(F.sessions, cur, prev, daily, q.current, 0),
      conversionRate: kpi(F.conversion, cur, prev, daily, q.current, 4),
      adSpend: kpi(F.adSpend, cur, prev, daily, q.current),
      tacos: kpi(F.tacos, cur, prev, daily, q.current, 4),
    },
    daily: eachDay(q.current).map((date) => {
      const f = daily.get(date) ?? emptyFacts()
      return {
        date,
        sales: round(f.sales),
        units: f.units,
        sessions: f.sessions,
        adSpend: round(f.adSpend),
        adSales: round(f.adSales),
        tacos: round(derive.tacos(f), 4),
      }
    }),
    inventory: inventoryRows(q.client).filter(
      (x) => x.asin === p.asin && q.mps.includes(x.marketplace),
    ),
    reviewsTrend,
    listingIssues: issues,
    notes: [
      ...notesFor(q.client, p.asin),
      {
        id: `n_${p.idx}_1`,
        author: 'Ayesha Rahman',
        body: 'Coupon (10%) running through end of month to defend rank against the new competitor listing.',
        createdAt: '2026-10-20T09:12:00Z',
      },
      {
        id: `n_${p.idx}_2`,
        author: 'Tanvir Hasan',
        body: 'Main image refresh approved by client; upload scheduled after Prime Big Deal Days.',
        createdAt: '2026-10-02T14:40:00Z',
      },
    ],
  }
}

/* ───────────── Profit ───────────── */

export function buildProfit(q: ParsedQuery): ProfitResponse {
  const cur = byAsin(q.scope, q.current)
  const prev = byAsin(q.scope, q.comparison)
  const t = sumMap(cur)
  const tp = q.comparison ? sumMap(prev) : null
  const steps: Array<[WaterfallStep['key'], string, number, WaterfallStep['kind']]> = [
    ['revenue', 'Revenue', t.sales, 'total'],
    ['referral_fees', 'Referral fees', t.referralFees, 'decrease'],
    ['fba_fees', 'FBA fees', t.fbaFees, 'decrease'],
    ['storage', 'Storage', t.storage, 'decrease'],
    ['ad_spend', 'Ad spend', t.adSpend, 'decrease'],
    ['refunds', 'Refunds', t.refunds, 'decrease'],
    ['cogs', 'COGS', t.cogs, 'decrease'],
    ['contribution_margin', 'Contribution margin', derive.contribution(t), 'total'],
  ]
  const rows: ProfitAsinRow[] = q.catalog.products
    .filter((p) => cur.has(p.asin) && (cur.get(p.asin)!.sales > 0 || cur.get(p.asin)!.adSpend > 0))
    .map((p) => {
      const f = cur.get(p.asin)!
      const pf = prev.get(p.asin)
      return {
        asin: p.asin,
        parentAsin: p.parentAsin,
        title: p.title,
        units: f.units,
        revenue: round(f.sales),
        referralFees: round(f.referralFees),
        fbaFees: round(f.fbaFees),
        storage: round(f.storage),
        adSpend: round(f.adSpend),
        refunds: round(f.refunds),
        cogs: round(f.cogs),
        contributionMargin: round(derive.contribution(f)),
        marginPct: round(derive.margin(f), 4),
        marginPctChange: pf && pf.sales ? round(derive.margin(f) - derive.margin(pf), 4) : null,
      }
    })
  return {
    period: periodContext(q),
    waterfall: steps.map(([key, label, value, kind]) => ({
      key,
      label,
      value: round(value),
      kind,
    })),
    marginPct: metric(derive.margin(t), tp ? derive.margin(tp) : null, 4),
    rows: sortRows(rows, q.sort, 'revenue'),
    // The generator reports COGS for every unit; no manual costs exist in mock mode
    cogsCoverage: {
      manualUnits: 0,
      reportedUnits: rows.reduce((s, r) => s + r.units, 0),
      missingUnits: 0,
      missingAsins: [],
    },
  }
}

/* ───────────── Launches ───────────── */

const CURVE_DAYS = 120
const RECENT_LAUNCH_DAYS = 200

function cumulativeCurve(q: ParsedQuery, p: Product): number[] {
  const scope: Scope = { ...q.scope, asins: new Set([p.asin]) }
  const end = addDays(p.launchDate, CURVE_DAYS - 1)
  const daily = byDay(scope, { from: p.launchDate, to: end < DATA_END ? end : DATA_END })
  let sum = 0
  const out: number[] = []
  for (let i = 0; i < CURVE_DAYS; i++) {
    const d = addDays(p.launchDate, i)
    if (d > DATA_END) break
    sum += daily.get(d)?.sales ?? 0
    out.push(round(sum))
  }
  return out
}

function pastLaunches(q: ParsedQuery): Product[] {
  return q.catalog.products.filter(
    (p) =>
      p.launchDate > DATA_START &&
      daysBetween(p.launchDate, DATA_END) >= CURVE_DAYS + 30 &&
      p.marketplaces.some((m) => q.mps.includes(m)),
  )
}

function benchmarkCurve(q: ParsedQuery): { curve: number[]; n: number } {
  const curves = pastLaunches(q).map((p) => cumulativeCurve(q, p))
  if (!curves.length) return { curve: Array(CURVE_DAYS).fill(0), n: 0 }
  const curve = Array.from({ length: CURVE_DAYS }, (_, i) =>
    round(curves.reduce((s, c) => s + (c[i] ?? 0), 0) / curves.length),
  )
  return { curve, n: curves.length }
}

export function buildLaunches(q: ParsedQuery): LaunchesResponse {
  const { curve } = benchmarkCurve(q)
  const launches: Launch[] = q.catalog.products
    .filter(
      (p) =>
        daysBetween(p.launchDate, DATA_END) <= RECENT_LAUNCH_DAYS &&
        daysBetween(p.launchDate, DATA_END) >= 0,
    )
    .filter((p) => p.marketplaces.some((m) => q.mps.includes(m)))
    .map((p) => {
      const c = cumulativeCurve(q, p)
      const days = daysBetween(p.launchDate, DATA_END)
      const cum = c[c.length - 1] ?? 0
      const units = totals(
        { ...q.scope, asins: new Set([p.asin]) },
        { from: p.launchDate, to: DATA_END },
      ).units
      const bench = curve[Math.min(c.length, CURVE_DAYS) - 1] ?? 0
      return {
        asin: p.asin,
        title: p.title,
        marketplace: q.marketplace === 'ALL' ? 'US' : q.marketplace,
        launchDate: p.launchDate,
        daysSinceLaunch: days,
        cumulativeSales: cum,
        cumulativeUnits: units,
        vsBenchmark: bench ? round(cum / bench, 3) : 0,
        stage: (days < 45
          ? 'launch'
          : days < CURVE_DAYS
            ? 'ramp'
            : 'established') as Launch['stage'],
      }
    })
    .sort((a, b) => a.daysSinceLaunch - b.daysSinceLaunch)
  return { currency: q.currency, launches }
}

export function buildLaunchCurve(q: ParsedQuery, asin: string): LaunchCurveResponse | null {
  const p = q.catalog.byAsin.get(asin.toUpperCase())
  if (!p) return null
  const { curve, n } = benchmarkCurve(q)
  const c = cumulativeCurve(q, p)
  const days = Array.from({ length: CURVE_DAYS }, (_, i) => i + 1)
  return {
    asin: p.asin,
    currency: q.currency,
    days,
    launch: days.map((_, i) => c[i] ?? null),
    benchmark: curve,
    benchmarkSampleSize: n,
    milestones: ([30, 60, 90] as const).map((day) => ({
      day,
      launch: c[day - 1] ?? null,
      benchmark: curve[day - 1] ?? 0,
    })),
  }
}

/* ───────────── Forecast ───────────── */

const HORIZON = 90
const HISTORY = 90

export function buildForecast(q: ParsedQuery): ForecastResponse {
  const hist = { from: addDays(DATA_END, -(HISTORY - 1)), to: DATA_END }
  const daily = byDay(q.scope, hist)
  const lastDays = eachDay({ from: addDays(DATA_END, -27), to: DATA_END })
  const level =
    lastDays.reduce((s, d) => s + (daily.get(d)?.sales ?? 0), 0) /
    lastDays.reduce((s, d) => s + seasonFactor(d), 0)

  const sales = [
    ...eachDay(hist).map((date) => ({
      date,
      actual: round(daily.get(date)?.sales ?? 0),
      forecast: null,
      lower: null,
      upper: null,
    })),
    ...Array.from({ length: HORIZON }, (_, i) => {
      const date = addDays(DATA_END, i + 1)
      const f = level * seasonFactor(date)
      const width = f * (0.07 + 0.022 * Math.sqrt(i + 1))
      return {
        date,
        actual: null,
        forecast: round(f),
        lower: round(Math.max(0, f - width)),
        upper: round(f + width),
      }
    }),
  ]
  // Connect the forecast line to the last actual
  const lastActual = sales[HISTORY - 1]!
  lastActual.forecast = lastActual.actual

  const inv = inventoryRows(q.client)
    .filter(
      (x) => q.mps.includes(x.marketplace) && (!q.asins || q.asins.has(x.asin)) && x.velocity > 0.2,
    )
    .sort((a, b) => (a.daysOfCover ?? 999) - (b.daysOfCover ?? 999))
    .slice(0, 8)
  const anchorSeason = seasonFactor(DATA_END)
  const runway = inv.map((x) => {
    let stock = x.available
    let stockoutDate: string | null = null
    const points = Array.from({ length: HORIZON }, (_, i) => {
      const date = addDays(DATA_END, i + 1)
      if (i === 20) stock += x.inbound
      stock = Math.max(0, stock - (x.velocity * seasonFactor(date)) / anchorSeason)
      if (stock === 0 && !stockoutDate) stockoutDate = date
      return { date, units: Math.round(stock) }
    })
    return {
      asin: x.asin,
      title: q.catalog.byAsin.get(x.asin)!.shortTitle,
      marketplace: x.marketplace,
      stockoutDate,
      points,
    }
  })

  const recent = totals(q.scope, { from: addDays(DATA_END, -27), to: DATA_END })
  const next30 = sales.slice(HISTORY, HISTORY + 30).reduce((s, x) => s + (x.forecast ?? 0), 0)
  const adShare = derive.adShare(recent)
  const tacos = derive.tacos(recent)
  return {
    period: periodContext(q),
    horizonDays: HORIZON,
    sales,
    runway,
    scenario: {
      sales: round(next30),
      adSales: round(next30 * adShare),
      organicSales: round(next30 * (1 - adShare)),
      adSpend: round(next30 * tacos),
      tacos: round(tacos, 4),
      adSalesElasticity: 0.58,
      organicHalo: 0.22,
    },
  }
}
