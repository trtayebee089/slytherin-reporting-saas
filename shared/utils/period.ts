/**
 * Period math shared by the app (filters) and the mock server.
 * Pure UTC calendar arithmetic on `YYYY-MM-DD` strings: no timezone shifts, fast in loops.
 */
import type { CompareMode, DateRange, Granularity, PeriodPreset } from '../../app/types/api'

const DAY_MS = 86_400_000
/** Team weeks run Thursday → Wednesday */
const WEDNESDAY = 3

export function toDayNum(date: string): number {
  return Math.floor(Date.UTC(+date.slice(0, 4), +date.slice(5, 7) - 1, +date.slice(8, 10)) / DAY_MS)
}

export function fromDayNum(n: number): string {
  return new Date(n * DAY_MS).toISOString().slice(0, 10)
}

export function addDays(date: string, days: number): string {
  return fromDayNum(toDayNum(date) + days)
}

export function daysBetween(from: string, to: string): number {
  return toDayNum(to) - toDayNum(from)
}

/** Inclusive number of days in a range */
export function rangeLength(range: DateRange): number {
  return daysBetween(range.from, range.to) + 1
}

export function weekday(date: string): number {
  return new Date(toDayNum(date) * DAY_MS).getUTCDay()
}

export function eachDay(range: DateRange): string[] {
  const out: string[] = []
  const end = toDayNum(range.to)
  for (let n = toDayNum(range.from); n <= end; n++) out.push(fromDayNum(n))
  return out
}

function ymd(y: number, m: number, d: number): string {
  return new Date(Date.UTC(y, m, d)).toISOString().slice(0, 10)
}

function lastDayOfMonth(y: number, m: number): string {
  return ymd(y, m + 1, 0)
}

/** Most recent Wednesday on or before `date` */
function lastWednesday(date: string): string {
  const back = (weekday(date) - WEDNESDAY + 7) % 7
  return addDays(date, -back)
}

/**
 * Resolve a preset to concrete dates.
 * `anchor` is the latest date with complete data. `offset` steps back whole periods (0 = latest).
 * - biweek / week: latest complete Thu→Wed period
 * - month / quarter: latest complete calendar month / quarter
 * - ytd: Jan 1 → anchor (offset steps back whole years)
 */
export function resolvePeriod(
  preset: Exclude<PeriodPreset, 'custom'>,
  anchor: string,
  offset = 0,
): DateRange {
  const y = +anchor.slice(0, 4)
  const m = +anchor.slice(5, 7) - 1
  switch (preset) {
    case 'biweek':
    case 'week': {
      const len = preset === 'biweek' ? 14 : 7
      const to = addDays(lastWednesday(anchor), -offset * len)
      return { from: addDays(to, -(len - 1)), to }
    }
    case 'month': {
      const complete = anchor === lastDayOfMonth(y, m) ? m : m - 1
      const mm = complete - offset
      return { from: ymd(y, mm, 1), to: lastDayOfMonth(y, mm) }
    }
    case 'quarter': {
      const currentQ = Math.floor(m / 3)
      const qEnd = lastDayOfMonth(y, currentQ * 3 + 2)
      const complete = anchor === qEnd ? currentQ : currentQ - 1
      const startMonth = (complete - offset) * 3
      return { from: ymd(y, startMonth, 1), to: lastDayOfMonth(y, startMonth + 2) }
    }
    case 'ytd': {
      const year = y - offset
      const to = offset === 0 ? anchor : ymd(year, m, +anchor.slice(8, 10))
      return { from: ymd(year, 0, 1), to }
    }
  }
}

/**
 * Comparison range for a period.
 * - previous: the same number of days immediately before
 * - last_year: 364 days back for week-based periods (keeps weekdays aligned), calendar year otherwise
 */
export function comparisonRange(
  range: DateRange,
  compare: CompareMode,
  preset: PeriodPreset = 'custom',
): DateRange | null {
  if (compare === 'none') return null
  if (compare === 'previous') {
    const len = rangeLength(range)
    if (preset === 'month' || preset === 'quarter') {
      // Previous whole calendar month/quarter, even if lengths differ
      const months = preset === 'month' ? 1 : 3
      const y = +range.from.slice(0, 4)
      const mm = +range.from.slice(5, 7) - 1 - months
      return { from: ymd(y, mm, 1), to: lastDayOfMonth(y, mm + months - 1) }
    }
    return { from: addDays(range.from, -len), to: addDays(range.from, -1) }
  }
  return lastYearRange(range, preset)
}

export function lastYearRange(range: DateRange, preset: PeriodPreset = 'custom'): DateRange {
  if (preset === 'biweek' || preset === 'week' || preset === 'custom') {
    return { from: addDays(range.from, -364), to: addDays(range.to, -364) }
  }
  const shift = (d: string) => `${+d.slice(0, 4) - 1}${d.slice(4)}`.replace(/-02-29$/, '-02-28')
  return { from: shift(range.from), to: shift(range.to) }
}

/** Infer the preset that produced a range (used by the server when only from/to are sent). */
export function inferPreset(range: DateRange): PeriodPreset {
  const len = rangeLength(range)
  const startsMonth = range.from.endsWith('-01')
  const y = +range.to.slice(0, 4)
  const m = +range.to.slice(5, 7) - 1
  const endsMonth = range.to === lastDayOfMonth(y, m)
  if (startsMonth && endsMonth && len <= 31) return 'month'
  if (startsMonth && endsMonth && len >= 89 && len <= 92) return 'quarter'
  if (range.from.endsWith('-01-01')) return 'ytd'
  if (weekday(range.from) === 4 && (len === 7 || len === 14)) return len === 7 ? 'week' : 'biweek'
  return 'custom'
}

/** Bucket start for a date at a granularity (weeks start Thursday, matching team weeks). */
export function bucketStart(date: string, granularity: Granularity): string {
  if (granularity === 'day') return date
  if (granularity === 'month') return `${date.slice(0, 7)}-01`
  const back = (weekday(date) - 4 + 7) % 7
  return addDays(date, -back)
}
