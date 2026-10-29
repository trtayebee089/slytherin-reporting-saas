import type { H3Event } from 'h3'
import type {
  CompareMode,
  Currency,
  DateRange,
  KpiMetric,
  MarketplaceCode,
  MarketplaceFilter,
  MetricValue,
  Paginated,
  PeriodContext,
  PeriodPreset,
} from '~~/app/types/api'
import {
  comparisonRange,
  eachDay,
  inferPreset,
  lastYearRange,
  resolvePeriod,
} from '~~/shared/utils/period'
import { CURRENCY, DATA_END, getCatalog, resolveAsins, type Catalog } from './catalog'
import { derive, type Facts, type Scope } from './engine'

export interface ParsedQuery {
  raw: Record<string, string>
  catalog: Catalog
  client: string
  marketplace: MarketplaceFilter
  mps: MarketplaceCode[]
  currency: Currency
  current: DateRange
  comparison: DateRange | null
  lastYear: DateRange
  compare: CompareMode
  preset: PeriodPreset
  asins: Set<string> | null
  page: number
  pageSize: number
  sort: { key: string; dir: 'asc' | 'desc' } | null
  scope: Scope
}

const ISO = /^\d{4}-\d{2}-\d{2}$/

/** Simulated network latency so loading states are visible */
export async function mockDelay(min = 200, max = 500) {
  await new Promise((r) => setTimeout(r, min + Math.random() * (max - min)))
}

function str(v: unknown): string | undefined {
  if (Array.isArray(v)) v = v[0]
  return typeof v === 'string' && v !== '' ? v : undefined
}

export function parseQuery(event: H3Event): ParsedQuery {
  const q = getQuery(event)
  const raw: Record<string, string> = {}
  for (const [k, v] of Object.entries(q)) {
    const s = str(v)
    if (s !== undefined) raw[k] = s
  }

  const catalog = getCatalog(raw.client ?? 'wavesrx')
  const clientMps = catalog.client.marketplaces
  const mpParam = (raw.marketplace ?? 'ALL').toUpperCase()
  const marketplace: MarketplaceFilter = clientMps.includes(mpParam as MarketplaceCode)
    ? (mpParam as MarketplaceCode)
    : 'ALL'
  const mps = marketplace === 'ALL' ? clientMps : [marketplace]

  let current: DateRange
  if (raw.from && raw.to && ISO.test(raw.from) && ISO.test(raw.to) && raw.from <= raw.to) {
    current = { from: raw.from, to: raw.to }
  } else {
    current = resolvePeriod('biweek', DATA_END)
  }
  const preset = inferPreset(current)
  const compare: CompareMode = (['previous', 'last_year', 'none'] as const).includes(
    raw.compare as CompareMode,
  )
    ? (raw.compare as CompareMode)
    : 'previous'

  const asins = resolveAsins(catalog, raw.asin)
  const [sortKey, sortDir] = (raw.sort ?? '').split(':')

  return {
    raw,
    catalog,
    client: catalog.client.id,
    marketplace,
    mps,
    currency: marketplace === 'ALL' ? 'USD' : CURRENCY[marketplace],
    current,
    comparison: comparisonRange(current, compare, preset),
    lastYear: lastYearRange(current, preset),
    compare,
    preset,
    asins,
    page: Math.max(1, Number(raw.page) || 1),
    pageSize: Math.min(200, Math.max(1, Number(raw.pageSize) || 25)),
    sort: sortKey ? { key: sortKey, dir: sortDir === 'asc' ? 'asc' : 'desc' } : null,
    scope: { catalog, mps, asins, toUsd: mps.length > 1 },
  }
}

export function periodContext(q: ParsedQuery): PeriodContext {
  return {
    current: q.current,
    comparison: q.comparison,
    compare: q.compare,
    currency: q.currency,
    marketplace: q.marketplace,
  }
}

/* ───────────── Number helpers ───────────── */

export function round(n: number, decimals = 2): number {
  const f = 10 ** decimals
  return Math.round(n * f) / f
}

export function change(current: number, previous: number | null | undefined): number | null {
  if (previous === null || previous === undefined || previous === 0) return null
  return round((current - previous) / Math.abs(previous), 4)
}

export function metric(current: number, previous: number | null, decimals = 2): MetricValue {
  return {
    value: round(current, decimals),
    previous: previous === null ? null : round(previous, decimals),
    change: change(current, previous),
  }
}

type FactFn = (f: Facts) => number

/** Build a KPI (value, comparison, sparkline) from a facts accessor. */
export function kpi(
  fn: FactFn,
  cur: Facts,
  prev: Facts | null,
  daily: Map<string, Facts>,
  range: DateRange,
  decimals = 2,
): KpiMetric {
  const spark = eachDay(range).map((d) => {
    const f = daily.get(d)
    return f ? round(fn(f), decimals + 2) : 0
  })
  return { ...metric(fn(cur), prev ? fn(prev) : null, decimals), spark }
}

export const F = {
  sales: (f: Facts) => f.sales,
  units: (f: Facts) => f.units,
  orders: (f: Facts) => f.orders,
  sessions: (f: Facts) => f.sessions,
  adSpend: (f: Facts) => f.adSpend,
  adSales: (f: Facts) => f.adSales,
  ...derive,
} satisfies Record<string, FactFn>

/* ───────────── Lists ───────────── */

export function sortRows<T>(rows: T[], sort: ParsedQuery['sort'], fallback: keyof T): T[] {
  const key = (sort?.key ?? fallback) as keyof T
  const dir = sort?.dir === 'asc' ? 1 : -1
  return [...rows].sort((a, b) => {
    const av = a[key]
    const bv = b[key]
    if (typeof av === 'number' && typeof bv === 'number') return (av - bv) * dir
    return String(av ?? '').localeCompare(String(bv ?? '')) * dir
  })
}

export function paginate<T>(rows: T[], q: ParsedQuery): Paginated<T> {
  const start = (q.page - 1) * q.pageSize
  return {
    items: rows.slice(start, start + q.pageSize),
    total: rows.length,
    page: q.page,
    pageSize: q.pageSize,
  }
}

export function csvParam(v: string | undefined): string[] | null {
  if (!v || v === 'all') return null
  return v
    .split(',')
    .map((s) => s.trim())
    .filter(Boolean)
}
