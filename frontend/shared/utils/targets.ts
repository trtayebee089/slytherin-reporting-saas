/**
 * Target Planner math shared by the page (editor totals, chart series) and mock mode.
 * Line-by-line port of the backend's App\Support\Targets\PeriodSchedule and Pacing, checked by
 * the same test vectors (tests/unit/targets.test.ts ↔ backend tests/Unit/TargetPacingTest.php).
 * Pure UTC calendar arithmetic on `YYYY-MM-DD` strings.
 */
import type {
  MetricPerformance,
  TargetMetricDef,
  TargetPeriod,
  TargetPeriodState,
  TargetStatus,
} from '../../app/types/api'
import { addDays, daysBetween } from './period'

export const DEFAULT_PERIOD_END_DAYS = [10, 20]

/** Mirrors backend config/targets.php › thresholds */
export const TARGET_THRESHOLDS = {
  ahead: 1.05,
  onTrack: 0.95,
  behind: 0.7,
  ratioAhead: 0.95,
  ratioBehind: 1.1,
  budgetOnTrack: 0.05,
  budgetBehind: 0.15,
}

export function daysInMonth(year: number, month: number): number {
  return new Date(Date.UTC(year, month, 0)).getUTCDate()
}

/** "2026-11" → [2026, 11] */
export function parseMonth(ym: string): [number, number] {
  return [Number(ym.slice(0, 4)), Number(ym.slice(5, 7))]
}

export function monthKey(year: number, month: number): string {
  return `${year}-${String(month).padStart(2, '0')}`
}

/** Shift a YYYY-MM key by whole months */
export function addMonths(ym: string, delta: number): string {
  const [y, m] = parseMonth(ym)
  const n = y * 12 + (m - 1) + delta
  return monthKey(Math.floor(n / 12), (n % 12) + 1)
}

/**
 * Split a month into periods: [10, 20] → 1–10, 11–20, 21–end, so 30 days are 10/10/10,
 * 31 days 10/10/11 and February 10/10/8 (or 9). The final period always ends on the last day.
 */
export function monthPeriods(
  year: number,
  month: number,
  endDays: number[] = DEFAULT_PERIOD_END_DAYS,
): TargetPeriod[] {
  let prev = 0
  for (const d of endDays) {
    if (!Number.isInteger(d) || d <= prev || d > 27) {
      throw new Error('Period end days must be increasing whole days between 1 and 27.')
    }
    prev = d
  }
  const last = daysInMonth(year, month)
  const first = `${monthKey(year, month)}-01`
  const out: TargetPeriod[] = []
  let start = 1
  ;[...endDays, last].forEach((end, i) => {
    out.push({
      number: i + 1,
      start: addDays(first, start - 1),
      end: addDays(first, end - 1),
      days: end - start + 1,
    })
    start = end + 1
  })
  return out
}

/** Whole days from `from` to `to` inclusive (0 when `to` is before `from`) */
export function inclusiveDays(from: string, to: string): number {
  return to < from ? 0 : daysBetween(from, to) + 1
}

export function periodState(days: number, elapsed: number, started: boolean): TargetPeriodState {
  if (elapsed >= days) return 'completed'
  if (elapsed > 0) return 'in_progress'
  return started ? 'awaiting_data' : 'upcoming'
}

type Perf = Omit<MetricPerformance, 'metric'>

/** Additive metric (sales, units, orders, ad spend, ad sales, net profit). See Pacing::additive. */
export function additivePacing(
  direction: 'higher' | 'budget',
  target: number | null,
  actual: number,
  days: number,
  elapsedIn: number,
  state: TargetPeriodState,
  expectedToDate: number | null = null,
): Perf {
  const elapsed = Math.max(0, Math.min(elapsedIn, days))
  const remainingDays = days - elapsed
  const currentDaily = elapsed > 0 ? actual / elapsed : null
  const projected = currentDaily !== null ? currentDaily * days : null
  const out: Perf = {
    target,
    actual,
    achievement: null,
    remaining: null,
    requiredDaily: null,
    currentDaily,
    projected,
    projectedAchievement: null,
    expectedToDate: null,
    variance: null,
    status: 'no_target',
  }
  if (target === null) return out

  const remaining = Math.max(target - actual, 0)
  const expected = expectedToDate ?? (days > 0 ? (target * elapsed) / days : 0)
  out.remaining = remaining
  out.requiredDaily = remainingDays > 0 ? remaining / remainingDays : null
  out.expectedToDate = expected
  out.variance = actual - expected
  if (target > 0) {
    out.achievement = actual / target
    out.projectedAchievement = projected !== null ? projected / target : null
  }
  out.status = additiveStatus(direction, target, actual, projected, state)
  return out
}

function additiveStatus(
  direction: 'higher' | 'budget',
  target: number,
  actual: number,
  projected: number | null,
  state: TargetPeriodState,
): TargetStatus {
  if (state === 'upcoming') return 'not_started'
  if (state === 'awaiting_data' || projected === null) return 'awaiting_data'
  const t = TARGET_THRESHOLDS
  const done = state === 'completed'
  const value = done ? actual : projected

  if (direction === 'budget') {
    if (target <= 0) return actual <= 0 ? (done ? 'achieved' : 'on_track') : 'at_risk'
    const deviation = Math.abs(value / target - 1)
    if (deviation <= t.budgetOnTrack) return done ? 'achieved' : 'on_track'
    return deviation <= t.budgetBehind ? 'behind' : 'at_risk'
  }
  if (target <= 0) {
    if (done) return actual >= target ? 'achieved' : 'at_risk'
    return value >= target ? 'on_track' : 'at_risk'
  }
  if (done || actual >= target) {
    const a = actual / target
    return a >= 1 ? 'achieved' : a >= t.behind ? 'behind' : 'at_risk'
  }
  const p = value / target
  if (p >= t.ahead) return 'ahead'
  if (p >= t.onTrack) return 'on_track'
  if (p >= t.behind) return 'behind'
  return 'at_risk'
}

/** Lower-is-better ratio (ACOS, TACoS) from its summed parts. See Pacing::ratio. */
export function ratioPacing(
  target: number | null,
  numerator: number,
  denominator: number,
  days: number,
  elapsedIn: number,
  state: TargetPeriodState,
): Perf {
  const elapsed = Math.max(0, Math.min(elapsedIn, days))
  const remainingDays = days - elapsed
  const actual = denominator > 0 ? numerator / denominator : null
  let required: number | null = null
  if (target !== null) {
    if (elapsed === 0) required = target
    else if (remainingDays > 0 && denominator > 0) {
      const finalDen = (denominator / elapsed) * days
      required = Math.max((target * finalDen - numerator) / (finalDen - denominator), 0)
    }
  }
  return {
    target,
    actual,
    achievement: null,
    remaining: null,
    requiredDaily: null,
    requiredRatio: required,
    currentDaily: null,
    projected: elapsed > 0 ? actual : null,
    projectedAchievement: null,
    expectedToDate: null,
    variance: target !== null && actual !== null ? actual - target : null,
    numerator,
    denominator,
    status: target === null ? 'no_target' : ratioStatus(target, actual, numerator, state),
  }
}

function ratioStatus(
  target: number,
  actual: number | null,
  numerator: number,
  state: TargetPeriodState,
): TargetStatus {
  if (state === 'upcoming') return 'not_started'
  if (state === 'awaiting_data') return 'awaiting_data'
  const done = state === 'completed'
  if (actual === null) return numerator > 0 ? 'at_risk' : done ? 'achieved' : 'on_track'
  const t = TARGET_THRESHOLDS
  if (done)
    return actual <= target ? 'achieved' : actual <= target * t.ratioBehind ? 'behind' : 'at_risk'
  if (actual <= target * t.ratioAhead) return 'ahead'
  if (actual <= target) return 'on_track'
  if (actual <= target * t.ratioBehind) return 'behind'
  return 'at_risk'
}

/** Sum of the period targets, or null unless every period has one */
export function monthlySum(periodTargets: Array<number | null>): number | null {
  return periodTargets.some((t) => t === null)
    ? null
    : (periodTargets as number[]).reduce((a, b) => a + b, 0)
}

/**
 * Monthly ratio target: weighted by the denominator's period targets when all exist (30 % ACOS on
 * $10k ad sales and 20 % on $30k → 22.5 %), else by period length. Null unless every period has one.
 */
export function monthlyRatioTarget(
  ratioTargets: Array<number | null>,
  denominatorTargets: Array<number | null>,
  days: number[],
): number | null {
  if (ratioTargets.some((t) => t === null)) return null
  const useDen =
    !denominatorTargets.some((t) => t === null) &&
    (denominatorTargets as number[]).reduce((a, b) => a + b, 0) > 0
  const weights = useDen ? (denominatorTargets as number[]) : days
  const total = weights.reduce((a, b) => a + b, 0)
  if (total <= 0) return null
  return (ratioTargets as number[]).reduce((s, t, i) => s + t * weights[i]!, 0) / total
}

const STATUS_RANK: Record<TargetStatus, number> = {
  at_risk: 0,
  behind: 1,
  on_track: 2,
  ahead: 3,
  achieved: 4,
  awaiting_data: 5,
  not_started: 6,
  no_target: 7,
}

/** Sales status when sales has a target, else the worst metric status */
export function overallStatus(
  metrics: Array<Pick<MetricPerformance, 'metric' | 'status'>>,
): TargetStatus {
  const sales = metrics.find((m) => m.metric === 'sales')
  if (sales && sales.status !== 'no_target') return sales.status
  return metrics.reduce<TargetStatus>(
    (worst, m) => (STATUS_RANK[m.status] < STATUS_RANK[worst] ? m.status : worst),
    'no_target',
  )
}

/** Monthly target of a metric from its period targets (sum, or the weighted ratio) */
export function monthlyTarget(
  def: TargetMetricDef,
  periods: TargetPeriod[],
  valueOf: (period: number, metric: string) => number | null,
): number | null {
  const list = periods.map((p) => valueOf(p.number, def.key))
  if (def.aggregation === 'sum') return monthlySum(list)
  const den = periods.map((p) => (def.denominator ? valueOf(p.number, def.denominator) : null))
  return monthlyRatioTarget(
    list,
    den,
    periods.map((p) => p.days),
  )
}

/**
 * Expected cumulative value for every day of a month: each period's target spread evenly over
 * its days (the "on plan" line of the cumulative chart). Null where a period has no target.
 */
export function expectedCumulative(
  periods: TargetPeriod[],
  targetOf: (period: number) => number | null,
): Array<{ date: string; value: number | null }> {
  const out: Array<{ date: string; value: number | null }> = []
  let base = 0
  let broken = false
  for (const p of periods) {
    const t = targetOf(p.number)
    if (t === null) broken = true
    for (let i = 0; i < p.days; i++) {
      out.push({
        date: addDays(p.start, i),
        value: broken ? null : base + ((t as number) * (i + 1)) / p.days,
      })
    }
    if (!broken) base += t as number
  }
  return out
}
