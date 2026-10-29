/**
 * Daily metrics engine. Every (client, marketplace, ASIN, day) cell is computed on demand from a
 * seed, so nothing is stored and the same filters always produce the same numbers.
 */
import type { DateRange, MarketplaceCode } from '~~/app/types/api'
import { toDayNum } from '~~/shared/utils/period'
import {
  CPC_LEVEL,
  DATA_END,
  DATA_START,
  FX_TO_USD,
  MARKET_SCALE,
  type Catalog,
  type Product,
  PRICE_LEVEL,
} from './catalog'
import { gaussian, hashString, lognormal, mix, rng } from './rng'

export interface Facts {
  units: number
  orders: number
  sales: number
  sessions: number
  /** Σ buyBox% × sessions, divide by sessions for the weighted average */
  buyBoxWeighted: number
  adSpend: number
  adSales: number
  adOrders: number
  clicks: number
  impressions: number
  spSpend: number
  sbSpend: number
  sdSpend: number
  spSales: number
  sbSales: number
  sdSales: number
  referralFees: number
  fbaFees: number
  storage: number
  refunds: number
  cogs: number
}

export function emptyFacts(): Facts {
  return {
    units: 0,
    orders: 0,
    sales: 0,
    sessions: 0,
    buyBoxWeighted: 0,
    adSpend: 0,
    adSales: 0,
    adOrders: 0,
    clicks: 0,
    impressions: 0,
    spSpend: 0,
    sbSpend: 0,
    sdSpend: 0,
    spSales: 0,
    sbSales: 0,
    sdSales: 0,
    referralFees: 0,
    fbaFees: 0,
    storage: 0,
    refunds: 0,
    cogs: 0,
  }
}

export function addFacts(into: Facts, f: Facts): Facts {
  for (const k in f) into[k as keyof Facts] += f[k as keyof Facts]
  return into
}

/* ───────────── Derived metrics ───────────── */

const safe = (n: number, d: number) => (d ? n / d : 0)

export const derive = {
  tacos: (f: Facts) => safe(f.adSpend, f.sales),
  acos: (f: Facts) => safe(f.adSpend, f.adSales),
  roas: (f: Facts) => safe(f.adSales, f.adSpend),
  cpc: (f: Facts) => safe(f.adSpend, f.clicks),
  ctr: (f: Facts) => safe(f.clicks, f.impressions),
  conversion: (f: Facts) => safe(f.orders, f.sessions),
  buyBox: (f: Facts) => safe(f.buyBoxWeighted, f.sessions),
  aov: (f: Facts) => safe(f.sales, f.orders),
  adShare: (f: Facts) => safe(f.adSales, f.sales),
  contribution: (f: Facts) =>
    f.sales - f.referralFees - f.fbaFees - f.storage - f.adSpend - f.refunds - f.cogs,
  margin: (f: Facts) => safe(derive.contribution(f), f.sales),
}

/* ───────────── Calendar & seasonality ───────────── */

interface DayCtx {
  date: string
  dayNum: number
  dow: number
  month: number
  mmdd: string
  year: number
  season: number
  event: boolean
}

const WEEKLY = [1.07, 1.04, 0.98, 0.95, 0.96, 0.97, 1.03] // Sun → Sat
const MONTHLY = [0.86, 0.88, 0.97, 1.06, 1.1, 1.08, 1.0, 0.98, 0.97, 1.02, 1.22, 1.3]
const PRIME_DAY: Record<number, [string, string]> = {
  2024: ['07-16', '07-17'],
  2025: ['07-08', '07-11'],
  2026: ['07-07', '07-10'],
}
const FALL_DEALS: Record<number, [string, string]> = {
  2023: ['10-10', '10-11'],
  2024: ['10-08', '10-09'],
  2025: ['10-07', '10-08'],
  2026: ['10-06', '10-07'],
}
const START_NUM = toDayNum(DATA_START)
const END_NUM = toDayNum(DATA_END)

const dayCache = new Map<string, DayCtx>()

function dayCtx(date: string): DayCtx {
  let ctx = dayCache.get(date)
  if (ctx) return ctx
  const dayNum = toDayNum(date)
  const d = new Date(dayNum * 86_400_000)
  const year = d.getUTCFullYear()
  const month = d.getUTCMonth()
  const mmdd = date.slice(5)
  let season = MONTHLY[month]! * WEEKLY[d.getUTCDay()]!
  let event = false
  const prime = PRIME_DAY[year]
  const fall = FALL_DEALS[year]
  if (prime && mmdd >= prime[0] && mmdd <= prime[1]) {
    season *= 1.9
    event = true
  } else if (fall && mmdd >= fall[0] && mmdd <= fall[1]) {
    season *= 1.4
    event = true
  } else if (mmdd >= '11-24' && mmdd <= '12-02') {
    season *= 1.55 // Black Friday → Cyber Monday
    event = true
  } else if (mmdd >= '12-20') {
    season *= 0.78 // after last shipping day
  }
  // ~22 %/yr growth
  season *= Math.pow(1.22, (dayNum - START_NUM) / 365)
  ctx = { date, dayNum, dow: d.getUTCDay(), month, mmdd, year, season, event }
  if (dayCache.size > 5000) dayCache.clear()
  dayCache.set(date, ctx)
  return ctx
}

/** Combined weekly × annual × event × growth multiplier for a date (used by the forecast) */
export function seasonFactor(date: string): number {
  return dayCtx(date).season
}

/* ───────────── Deliberate anomalies (visible in recent periods) ───────────── */

interface Anomaly {
  mp: MarketplaceCode
  /** Product index in the catalog; null = all products */
  idx: number[] | null
  from: string
  to: string
  units?: number
  sessions?: number
  adSpend?: number
  buyBox?: number
}

export const ANOMALIES: Anomaly[] = [
  // UK stockout of the hero kit
  { mp: 'UK', idx: [0], from: '2026-09-08', to: '2026-09-27', units: 0, sessions: 0.55 },
  // US listing suppression on the Clear Epoxy family
  { mp: 'US', idx: [0, 1, 2, 3], from: '2026-10-14', to: '2026-10-16', units: 0.15, sessions: 0.2 },
  // CA runaway ad spend on construction adhesive → TACoS breach
  { mp: 'CA', idx: [13], from: '2026-10-09', to: '2026-10-21', adSpend: 3.6 },
  // AU buy box lost to a hijacker (wood glue)
  { mp: 'AU', idx: [16], from: '2026-10-12', to: '2026-10-21', buyBox: 0.55, units: 0.6 },
  // US lightning deal spike (coaster molds)
  { mp: 'US', idx: [22], from: '2026-09-26', to: '2026-09-28', units: 3.2, sessions: 2.4 },
]

const MP_IDX: Record<MarketplaceCode, number> = { US: 1, UK: 2, CA: 3, AU: 4 }

function anomalyFactors(p: Product, mp: MarketplaceCode, date: string) {
  let units = 1
  let sessions = 1
  let adSpend = 1
  let buyBox = 1
  for (const a of ANOMALIES) {
    if (a.mp !== mp || date < a.from || date > a.to) continue
    if (a.idx && !a.idx.includes(p.idx)) continue
    units *= a.units ?? 1
    sessions *= a.sessions ?? 1
    adSpend *= a.adSpend ?? 1
    buyBox *= a.buyBox ?? 1
  }
  return { units, sessions, adSpend, buyBox }
}

/* ───────────── One cell ───────────── */

/**
 * Add one product-marketplace-day into `out`, with money multiplied by `fx`.
 * Days outside the data window contribute nothing.
 */
function addCell(
  seed: number,
  p: Product,
  mp: MarketplaceCode,
  ctx: DayCtx,
  fx: number,
  out: Facts,
) {
  if (ctx.dayNum < START_NUM || ctx.dayNum > END_NUM) return
  if (!p.marketplaces.includes(mp)) return
  const age = ctx.dayNum - toDayNum(p.launchDate)
  if (age < 0) return

  const r = rng(mix(seed, p.idx, MP_IDX[mp], ctx.dayNum))
  const ramp = 1 - Math.exp(-(age + 1) / 26)
  const an = anomalyFactors(p, mp, ctx.date)
  const demand = p.baseUnits * MARKET_SCALE[mp] * ctx.season * ramp * lognormal(r, 0.22)

  const units = Math.floor(demand * an.units + r())
  const listPrice = p.price * PRICE_LEVEL[mp]
  const discount = ctx.event ? 0.12 + r() * 0.06 : r() * 0.03
  const price = listPrice * (1 - discount)
  const sales = units * price
  const orders = units ? Math.max(1, Math.round(units / (1.03 + r() * 0.08))) : 0
  const conv = p.conversion * lognormal(r, 0.1) * (ctx.event ? 1.25 : 1)
  const sessions = Math.round((demand / conv) * an.sessions)
  const buyBox = Math.min(0.999, p.buyBox * (1 + gaussian(r) * 0.008)) * an.buyBox

  // Ads: spend follows demand (it keeps running during a stockout, at a lower level)
  const tacos = p.tacosBase * lognormal(r, 0.25) * (ctx.month >= 10 ? 1.12 : 1)
  const adSpend = Math.max(sales, demand * listPrice * 0.18) * tacos * an.adSpend
  const adSales = Math.min((adSpend * p.roas * lognormal(r, 0.2)) / an.adSpend ** 0.8, sales * 0.78)
  const sp = 0.66 + r() * 0.06
  const sb = 0.18 + r() * 0.05
  const sd = 1 - sp - sb
  const wSp = sp * 1.12
  const wSb = sb * 0.92
  const wSd = sd * 0.6
  const wSum = wSp + wSb + wSd
  const cpc = CPC_LEVEL[mp] * (0.85 + r() * 0.3) * (p.price > 40 ? 1.35 : 1)
  const clicks = adSpend / cpc
  const impressions = clicks / (p.ctr * lognormal(r, 0.15))

  const storageRate = ctx.month >= 9 ? 0.026 : 0.011

  out.units += units
  out.orders += orders
  out.sessions += sessions
  out.buyBoxWeighted += buyBox * sessions
  out.clicks += clicks
  out.impressions += impressions
  out.adOrders += adSales / price || 0
  out.sales += sales * fx
  out.adSpend += adSpend * fx
  out.adSales += adSales * fx
  out.spSpend += adSpend * sp * fx
  out.sbSpend += adSpend * sb * fx
  out.sdSpend += adSpend * sd * fx
  out.spSales += (adSales * wSp * fx) / wSum
  out.sbSales += (adSales * wSb * fx) / wSum
  out.sdSales += (adSales * wSd * fx) / wSum
  out.referralFees += sales * 0.15 * fx
  out.fbaFees += units * p.fbaFee * PRICE_LEVEL[mp] * fx
  out.storage += (sales * storageRate + listPrice * 0.05) * fx
  out.refunds += sales * p.refundRate * lognormal(r, 0.3) * fx
  out.cogs += units * listPrice * p.cogsRatio * fx
}

/* ───────────── Aggregation ───────────── */

export interface Scope {
  catalog: Catalog
  mps: MarketplaceCode[]
  /** Child ASINs to include; null = all */
  asins: Set<string> | null
  /** Convert money to USD (used when more than one marketplace is in scope) */
  toUsd: boolean
}

export function scopeProducts(scope: Scope): Product[] {
  return scope.asins
    ? scope.catalog.products.filter((p) => scope.asins!.has(p.asin))
    : scope.catalog.products
}

type KeyFn = (p: Product, mp: MarketplaceCode, date: string) => string

/** Aggregate facts over a range, bucketed by `key` (default: one bucket). */
export function aggregate(
  scope: Scope,
  range: DateRange,
  key: KeyFn = () => '*',
): Map<string, Facts> {
  const seed = hashString(scope.catalog.client.id)
  const products = scopeProducts(scope)
  const out = new Map<string, Facts>()
  const start = toDayNum(range.from)
  const end = toDayNum(range.to)
  for (let n = start; n <= end; n++) {
    const date = new Date(n * 86_400_000).toISOString().slice(0, 10)
    const ctx = dayCtx(date)
    for (const mp of scope.mps) {
      const fx = scope.toUsd ? FX_TO_USD[mp] : 1
      for (const p of products) {
        const k = key(p, mp, date)
        let bucket = out.get(k)
        if (!bucket) {
          bucket = emptyFacts()
          out.set(k, bucket)
        }
        addCell(seed, p, mp, ctx, fx, bucket)
      }
    }
  }
  return out
}

export function totals(scope: Scope, range: DateRange | null): Facts {
  if (!range) return emptyFacts()
  return aggregate(scope, range).get('*') ?? emptyFacts()
}

export function byDay(scope: Scope, range: DateRange): Map<string, Facts> {
  return aggregate(scope, range, (_p, _mp, date) => date)
}

export function byAsin(scope: Scope, range: DateRange | null): Map<string, Facts> {
  if (!range) return new Map()
  return aggregate(scope, range, (p) => p.asin)
}

export function byMarketplace(scope: Scope, range: DateRange | null): Map<string, Facts> {
  if (!range) return new Map()
  return aggregate(scope, range, (_p, mp) => mp)
}

export function byAsinAndMarketplace(scope: Scope, range: DateRange): Map<string, Facts> {
  return aggregate(scope, range, (p, mp) => `${p.asin}|${mp}`)
}
