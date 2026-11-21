/**
 * Mock mode for the Target Planner (NUXT_PUBLIC_TARGET_PLANNER_MOCK=true): an in-memory,
 * per-browser-session stand-in for the /targets endpoints with realistic sample actuals. It uses
 * the same calculations as the API (shared/utils/targets.ts), so screens behave identically.
 * Sign-in, clients and every other page still use the real API. Nothing is persisted.
 */
import type {
  CopyTargetsRequest,
  CreateTargetNoteRequest,
  CreateTargetPlanRequest,
  Currency,
  MarketplaceCode,
  MarketplaceFilter,
  MetricPerformance,
  PeriodPerformance,
  TargetAdditiveKey,
  TargetChange,
  TargetDailyRow,
  TargetHistoryResponse,
  TargetMetricDef,
  TargetMetricKey,
  TargetNote,
  TargetPerformanceResponse,
  TargetPlan,
  TargetPlanResponse,
  TargetPlanSummary,
  TargetSummaryResponse,
  TargetValueInput,
  UpdateTargetPlanRequest,
} from '~/types/api'
import { addDays } from '#shared/utils/period'
import {
  addMonths,
  additivePacing,
  inclusiveDays,
  monthlyRatioTarget,
  monthlySum,
  monthPeriods,
  overallStatus,
  parseMonth,
  periodState,
  ratioPacing,
} from '#shared/utils/targets'

export const TARGET_METRICS: TargetMetricDef[] = [
  {
    key: 'sales',
    label: 'Sales revenue',
    kind: 'money',
    aggregation: 'sum',
    direction: 'higher',
    numerator: null,
    denominator: null,
  },
  {
    key: 'units',
    label: 'Units sold',
    kind: 'count',
    aggregation: 'sum',
    direction: 'higher',
    numerator: null,
    denominator: null,
  },
  {
    key: 'orders',
    label: 'Orders',
    kind: 'count',
    aggregation: 'sum',
    direction: 'higher',
    numerator: null,
    denominator: null,
  },
  {
    key: 'adSpend',
    label: 'Ad spend',
    kind: 'money',
    aggregation: 'sum',
    direction: 'budget',
    numerator: null,
    denominator: null,
  },
  {
    key: 'adSales',
    label: 'Ad sales',
    kind: 'money',
    aggregation: 'sum',
    direction: 'higher',
    numerator: null,
    denominator: null,
  },
  {
    key: 'acos',
    label: 'ACOS',
    kind: 'ratio',
    aggregation: 'ratio',
    direction: 'lower',
    numerator: 'adSpend',
    denominator: 'adSales',
  },
  {
    key: 'tacos',
    label: 'TACoS',
    kind: 'ratio',
    aggregation: 'ratio',
    direction: 'lower',
    numerator: 'adSpend',
    denominator: 'sales',
  },
  {
    key: 'netProfit',
    label: 'Net profit',
    kind: 'money',
    aggregation: 'sum',
    direction: 'higher',
    numerator: null,
    denominator: null,
  },
]

const ADDITIVE: TargetAdditiveKey[] = [
  'sales',
  'units',
  'orders',
  'adSpend',
  'adSales',
  'netProfit',
]
const CURRENCY: Record<MarketplaceCode, Currency> = { US: 'USD', UK: 'GBP', CA: 'CAD', AU: 'AUD' }
const USD_RATE: Record<MarketplaceCode, number> = { US: 1, UK: 1.27, CA: 0.73, AU: 0.66 }
/** Typical daily sales per marketplace in local currency */
const BASE_SALES: Record<MarketplaceCode, number> = { US: 4200, UK: 1100, CA: 900, AU: 650 }

interface MockContext {
  client: string
  marketplaces: MarketplaceCode[]
  canSeeProfit: boolean
  canEdit: boolean
  user: string
  /** Today in the reporting timezone */
  today: string
}

interface StoredPlan extends TargetPlan {
  client: string
}

const plans = new Map<string, StoredPlan>()
const changes = new Map<number, TargetChange[]>()
const notes = new Map<number, TargetNote[]>()
let nextId = 1
let nextRow = 1

const key = (client: string, mp: string, month: string) => `${client}|${mp}|${month}`

function delay<T>(value: T): Promise<T> {
  return new Promise((resolve) => setTimeout(() => resolve(structuredClone(value)), 180))
}

function fail(statusCode: number, message: string): never {
  throw Object.assign(new Error(message), {
    statusCode,
    statusMessage: message,
    data: { statusCode, message },
  })
}

/** Deterministic pseudo-random in [0, 1) from a string */
function noise(seed: string): number {
  let h = 2166136261
  for (let i = 0; i < seed.length; i++) h = Math.imul(h ^ seed.charCodeAt(i), 16777619)
  return ((h >>> 0) % 10000) / 10000
}

/** Sample daily facts of one marketplace (local currency) */
function dayFacts(
  client: string,
  mp: MarketplaceCode,
  date: string,
): Record<TargetAdditiveKey, number> {
  const dow = new Date(`${date}T00:00:00Z`).getUTCDay()
  const weekday = [0.92, 1.04, 1.02, 1.0, 1.05, 1.08, 0.96][dow]!
  const trend = 1 + (Number(date.slice(5, 7)) - 6) * 0.015
  const sales = BASE_SALES[mp] * weekday * trend * (0.82 + noise(`${client}${mp}${date}s`) * 0.36)
  const adSpend = sales * (0.11 + noise(`${client}${mp}${date}a`) * 0.06)
  const adSales = adSpend / (0.24 + noise(`${client}${mp}${date}c`) * 0.12)
  const units = Math.round(sales / 27)
  return {
    sales: +sales.toFixed(2),
    units,
    orders: Math.round(units * 0.9),
    adSpend: +adSpend.toFixed(2),
    adSales: +adSales.toFixed(2),
    netProfit: +(sales * 0.52 - adSpend - sales * 0.21).toFixed(2),
  }
}

function scopeOf(ctx: MockContext, mp: MarketplaceFilter) {
  const mps = mp === 'ALL' ? ctx.marketplaces : [mp as MarketplaceCode]
  const toUsd = mps.length > 1
  return { mps, toUsd, currency: (toUsd ? 'USD' : CURRENCY[mps[0] ?? 'US']) as Currency }
}

function scopeFacts(ctx: MockContext, mp: MarketplaceFilter, date: string) {
  const { mps, toUsd } = scopeOf(ctx, mp)
  const out = Object.fromEntries(ADDITIVE.map((k) => [k, 0])) as Record<TargetAdditiveKey, number>
  for (const m of mps) {
    const f = dayFacts(ctx.client, m, date)
    const rate = toUsd ? USD_RATE[m] : 1
    for (const k of ADDITIVE) out[k] += k === 'units' || k === 'orders' ? f[k] : f[k] * rate
  }
  return out
}

function visible(ctx: MockContext): TargetMetricDef[] {
  return TARGET_METRICS.filter((m) => m.key !== 'netProfit' || ctx.canSeeProfit)
}

function serialize(plan: StoredPlan, ctx: MockContext): TargetPlan {
  const keys = visible(ctx).map((m) => m.key)
  const { client: _client, ...rest } = plan
  return { ...rest, targets: rest.targets.filter((t) => keys.includes(t.metric)) }
}

function log(planId: number, ctx: MockContext, entry: Omit<TargetChange, 'id' | 'at' | 'user'>) {
  const list = changes.get(planId) ?? []
  list.unshift({ id: nextRow++, at: new Date().toISOString(), user: ctx.user, ...entry })
  changes.set(planId, list)
}

function apply(
  plan: StoredPlan,
  ctx: MockContext,
  items: TargetValueInput[],
  reason: string | null,
  createAction: TargetChange['action'] = 'created',
) {
  let changed = false
  for (const item of items) {
    const i = plan.targets.findIndex((t) => t.period === item.period && t.metric === item.metric)
    const old = i >= 0 ? plan.targets[i]!.value : null
    const next = item.value === null ? null : Math.round(item.value * 10000) / 10000
    if (next === old) continue
    if (next === null) plan.targets.splice(i, 1)
    else if (i >= 0) plan.targets[i]!.value = next
    else plan.targets.push({ period: item.period, metric: item.metric, value: next })
    const action = next === null ? 'removed' : i >= 0 ? 'updated' : createAction
    log(plan.id, ctx, {
      action,
      period: item.period,
      metric: item.metric,
      oldValue: old,
      newValue: next,
      reason,
    })
    changed = true
  }
  plan.targets.sort((a, b) => a.period - b.period || a.metric.localeCompare(b.metric))
  if (changed) {
    plan.updatedBy = ctx.user
    plan.updatedAt = new Date().toISOString()
  }
}

function makePlan(ctx: MockContext, req: CreateTargetPlanRequest): StoredPlan {
  const [y, m] = parseMonth(req.month)
  const endDays = req.periodEndDays ?? [10, 20]
  const now = new Date().toISOString()
  const plan: StoredPlan = {
    id: nextId++,
    client: ctx.client,
    marketplace: req.marketplace,
    month: req.month,
    currency: scopeOf(ctx, req.marketplace).currency,
    periodEndDays: endDays,
    periods: monthPeriods(y, m, endDays),
    targets: [],
    notes: req.notes ?? null,
    createdBy: ctx.user,
    updatedBy: ctx.user,
    createdAt: now,
    updatedAt: now,
  }
  plans.set(key(ctx.client, req.marketplace, req.month), plan)
  log(plan.id, ctx, {
    action: 'plan_created',
    period: null,
    metric: null,
    oldValue: null,
    newValue: null,
    reason: req.reason ?? null,
  })
  apply(plan, ctx, req.targets ?? [], req.reason ?? null)
  return plan
}

/** Sample plans for this month and last month, so a fresh session has something to show */
function ensureSeed(ctx: MockContext, mp: MarketplaceFilter) {
  const month = ctx.today.slice(0, 7)
  for (const m of [addMonths(month, -1), month]) {
    if (plans.has(key(ctx.client, mp, m))) continue
    const [y, mo] = parseMonth(m)
    const periods = monthPeriods(y, mo)
    const targets: TargetValueInput[] = []
    periods.forEach((p, i) => {
      // Sample targets: average daily actual Ã— days, with a growth step per period
      const sums = Object.fromEntries(ADDITIVE.map((k) => [k, 0])) as Record<
        TargetAdditiveKey,
        number
      >
      for (let d = 0; d < p.days; d++) {
        const f = scopeFacts(ctx, mp, addDays(p.start, d))
        for (const k of ADDITIVE) sums[k] += f[k]
      }
      const lift = [1.0, 1.08, 1.14][i] ?? 1.1
      for (const k of ADDITIVE) {
        const v = sums[k] * lift
        targets.push({
          period: p.number,
          metric: k,
          value:
            k === 'units' || k === 'orders' ? Math.round(v / 10) * 10 : Math.round(v / 100) * 100,
        })
      }
      targets.push(
        { period: p.number, metric: 'acos', value: 0.3 },
        { period: p.number, metric: 'tacos', value: 0.13 },
      )
    })
    makePlan(
      { ...ctx, user: 'Sample data' },
      {
        marketplace: mp,
        month: m,
        targets,
        reason: 'Sample targets (mock mode)',
        notes: 'Sample plan generated in mock mode.',
      },
    )
  }
}

function metricPerf(
  def: TargetMetricDef,
  target: number | null,
  facts: Record<TargetAdditiveKey, number>,
  days: number,
  elapsed: number,
  state: PeriodPerformance['state'],
  expected: number | null = null,
): MetricPerformance {
  const r2 = (v: number | null | undefined, d: number) =>
    v === null || v === undefined ? (v ?? null) : Math.round(v * 10 ** d) / 10 ** d
  if (def.aggregation === 'ratio') {
    const r = ratioPacing(
      target,
      facts[def.numerator as TargetAdditiveKey],
      facts[def.denominator as TargetAdditiveKey],
      days,
      elapsed,
      state,
    )
    return {
      metric: def.key,
      ...r,
      actual: r2(r.actual, 4),
      projected: r2(r.projected, 4),
      variance: r2(r.variance, 4),
      requiredRatio: r2(r.requiredRatio, 4),
    }
  }
  const r = additivePacing(
    def.direction === 'budget' ? 'budget' : 'higher',
    target,
    facts[def.key as TargetAdditiveKey],
    days,
    elapsed,
    state,
    expected,
  )
  return {
    metric: def.key,
    ...r,
    actual: r2(r.actual, 2),
    currentDaily: r2(r.currentDaily, 2),
    projected: r2(r.projected, 2),
    remaining: r2(r.remaining, 2),
    requiredDaily: r2(r.requiredDaily, 2),
    expectedToDate: r2(r.expectedToDate, 2),
    variance: r2(r.variance, 2),
    achievement: r2(r.achievement, 4),
    projectedAchievement: r2(r.projectedAchievement, 4),
  }
}

function performance(
  ctx: MockContext,
  mp: MarketplaceFilter,
  month: string,
): TargetPerformanceResponse {
  ensureSeed(ctx, mp)
  const plan = plans.get(key(ctx.client, mp, month)) ?? null
  const [y, m] = parseMonth(month)
  const periods = plan?.periods ?? monthPeriods(y, m)
  const defs = visible(ctx)
  const yesterday = addDays(ctx.today, -1)
  const asOf = yesterday
  const monthStart = periods[0]!.start
  const monthEnd = periods[periods.length - 1]!.end
  const lastDay = asOf < monthEnd ? asOf : monthEnd
  const target = (p: number, k: TargetMetricKey) =>
    plan?.targets.find((t) => t.period === p && t.metric === k)?.value ?? null

  const daily: TargetDailyRow[] = []
  for (let d = monthStart; d <= lastDay; d = addDays(d, 1)) {
    const f = scopeFacts(ctx, mp, d)
    const row: TargetDailyRow = { date: d, hasData: true }
    for (const k of ADDITIVE)
      if (k !== 'netProfit' || ctx.canSeeProfit) row[k] = Math.round(f[k] * 100) / 100
    daily.push(row)
  }
  const sum = (from: string, to: string) => {
    const s = Object.fromEntries(ADDITIVE.map((k) => [k, 0])) as Record<TargetAdditiveKey, number>
    for (const r of daily)
      if (r.date >= from && r.date <= to) for (const k of ADDITIVE) s[k] += r[k] ?? 0
    return s
  }

  let monthElapsed = 0
  const periodOut: PeriodPerformance[] = periods.map((p) => {
    const elapsed = inclusiveDays(p.start, p.end < lastDay ? p.end : lastDay)
    monthElapsed += elapsed
    const state = periodState(p.days, elapsed, yesterday >= p.start)
    const facts = sum(p.start, p.end)
    const metrics = defs.map((def) =>
      metricPerf(def, target(p.number, def.key), facts, p.days, elapsed, state),
    )
    return {
      period: p,
      state,
      elapsedDays: elapsed,
      remainingDays: p.days - elapsed,
      status: overallStatus(metrics),
      metrics,
    }
  })
  const monthDays = inclusiveDays(monthStart, monthEnd)
  const monthState = periodState(monthDays, monthElapsed, yesterday >= monthStart)
  const monthFacts = sum(monthStart, monthEnd)
  const monthMetrics = defs.map((def) => {
    const list = periods.map((p) => target(p.number, def.key))
    if (def.aggregation === 'ratio') {
      const t = monthlyRatioTarget(
        list,
        periods.map((p) => target(p.number, def.denominator!)),
        periods.map((p) => p.days),
      )
      return metricPerf(def, t, monthFacts, monthDays, monthElapsed, monthState)
    }
    const t = monthlySum(list)
    const expected =
      t === null
        ? null
        : periodOut.reduce((s, po, i) => s + (list[i]! * po.elapsedDays) / po.period.days, 0)
    return metricPerf(def, t, monthFacts, monthDays, monthElapsed, monthState, expected)
  })

  return {
    marketplace: mp,
    month,
    currency: scopeOf(ctx, mp).currency,
    currencyMismatch: false,
    asOf: lastDay >= monthStart ? asOf : asOf,
    today: ctx.today,
    timezone: 'Mock data',
    dataThrough: yesterday,
    lastUpdatedAt: new Date(Date.now() - 2 * 3600_000).toISOString(),
    metrics: defs,
    plan: plan ? serialize(plan, ctx) : null,
    summary: {
      days: monthDays,
      elapsedDays: monthElapsed,
      remainingDays: monthDays - monthElapsed,
      state: monthState,
      status: overallStatus(monthMetrics),
      metrics: monthMetrics,
    },
    periods: periodOut,
    daily,
    canEdit: ctx.canEdit,
  }
}

export function createTargetsMock(ctx: MockContext) {
  const find = (id: number) => {
    const plan = [...plans.values()].find((p) => p.id === id && p.client === ctx.client)
    return plan ?? fail(404, 'Target plan not found')
  }
  const guard = () => {
    if (!ctx.canEdit) fail(403, 'Your role does not allow this action.')
  }

  return {
    performance: async (mp: MarketplaceFilter, month: string) => delay(performance(ctx, mp, month)),

    async plan(mp: MarketplaceFilter, month: string): Promise<TargetPlanResponse> {
      ensureSeed(ctx, mp)
      const plan = plans.get(key(ctx.client, mp, month))
      const prevKey = addMonths(month, -1)
      const prev = plans.get(key(ctx.client, mp, prevKey))
      const [y, m] = parseMonth(month)
      return delay({
        plan: plan ? serialize(plan, ctx) : null,
        periods: plan?.periods ?? monthPeriods(y, m),
        currency: scopeOf(ctx, mp).currency,
        metrics: visible(ctx),
        canEdit: ctx.canEdit,
        previousMonth: { month: prevKey, hasTargets: !!prev?.targets.length },
      })
    },

    async list(mp?: MarketplaceFilter): Promise<TargetPlanSummary[]> {
      const keys = visible(ctx).map((d) => d.key)
      return delay(
        [...plans.values()]
          .filter((p) => p.client === ctx.client && (!mp || p.marketplace === mp))
          .sort((a, b) => b.month.localeCompare(a.month))
          .map((p) => ({
            id: p.id,
            marketplace: p.marketplace,
            month: p.month,
            currency: p.currency,
            targetCount: p.targets.filter((t) => keys.includes(t.metric)).length,
            updatedBy: p.updatedBy,
            updatedAt: p.updatedAt,
          })),
      )
    },

    async create(req: CreateTargetPlanRequest): Promise<TargetPlan> {
      guard()
      if (plans.has(key(ctx.client, req.marketplace, req.month)))
        fail(409, 'Targets for this month and marketplace already exist. Edit them instead.')
      return delay(serialize(makePlan(ctx, req), ctx))
    },

    async update(id: number, req: UpdateTargetPlanRequest): Promise<TargetPlan> {
      guard()
      const plan = find(id)
      apply(plan, ctx, req.targets ?? [], req.reason ?? null)
      if (req.notes !== undefined) plan.notes = req.notes
      return delay(serialize(plan, ctx))
    },

    async copy(req: CopyTargetsRequest): Promise<TargetPlan> {
      guard()
      const prevMonth = addMonths(req.month, -1)
      const source = plans.get(key(ctx.client, req.marketplace, prevMonth))
      if (!source?.targets.length) fail(404, `There are no targets for ${prevMonth} to copy.`)
      let plan = plans.get(key(ctx.client, req.marketplace, req.month))
      if (plan?.targets.length)
        fail(409, 'This month already has targets. Clear them or edit them instead of copying.')
      plan ??= makePlan(ctx, {
        marketplace: req.marketplace,
        month: req.month,
        periodEndDays: source!.periodEndDays,
      })
      const items = source!.targets.flatMap((t) => {
        const from = source!.periods.find((p) => p.number === t.period)
        const to = plan!.periods.find((p) => p.number === t.period)
        if (!from || !to) return []
        const def = TARGET_METRICS.find((d) => d.key === t.metric)!
        let value = t.value
        if (req.prorate && def.kind !== 'ratio') {
          value = (value * to.days) / from.days
          value = def.kind === 'count' ? Math.round(value) : Math.round(value * 100) / 100
        }
        return [{ period: t.period, metric: t.metric, value }]
      })
      apply(
        plan,
        ctx,
        items,
        `Copied from ${prevMonth}${req.prorate ? ' (prorated by period length)' : ''}`,
        'copied',
      )
      return delay(serialize(plan, ctx))
    },

    async history(id: number): Promise<TargetHistoryResponse> {
      find(id)
      const keys = visible(ctx).map((d) => d.key as string)
      const ok = (m: string | null) => m === null || keys.includes(m)
      return delay({
        changes: (changes.get(id) ?? []).filter((c) => ok(c.metric)),
        notes: (notes.get(id) ?? []).filter((n) => ok(n.metric)),
      })
    },

    async addNote(id: number, req: CreateTargetNoteRequest): Promise<TargetNote> {
      guard()
      find(id)
      const note: TargetNote = {
        id: nextRow++,
        at: new Date().toISOString(),
        user: ctx.user,
        period: req.period ?? null,
        metric: req.metric ?? null,
        body: req.body,
      }
      notes.set(id, [note, ...(notes.get(id) ?? [])])
      return delay(note)
    },

    async summary(mp: MarketplaceFilter, year: number): Promise<TargetSummaryResponse> {
      ensureSeed(ctx, mp)
      const months = [...plans.values()]
        .filter(
          (p) => p.client === ctx.client && p.marketplace === mp && p.month.startsWith(`${year}-`),
        )
        .sort((a, b) => a.month.localeCompare(b.month))
        .map((p) => {
          const perf = performance(ctx, mp, p.month)
          const pick = (k: TargetMetricKey) =>
            perf.summary.metrics.find((x) => x.metric === k) ?? null
          return {
            month: p.month,
            planId: p.id,
            state: perf.summary.state,
            status: perf.summary.status,
            sales: pick('sales'),
            netProfit: pick('netProfit'),
          }
        })
      return delay({ marketplace: mp, year, currency: scopeOf(ctx, mp).currency, months })
    },
  }
}

export type TargetsMock = ReturnType<typeof createTargetsMock>
