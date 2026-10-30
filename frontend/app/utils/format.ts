import dayjs from 'dayjs'
import utc from 'dayjs/plugin/utc'
import timezone from 'dayjs/plugin/timezone'
import isoWeek from 'dayjs/plugin/isoWeek'
import { APP_CONFIG } from '~/config/app'
import type { Currency } from '~/types/api'

dayjs.extend(utc)
dayjs.extend(timezone)
dayjs.extend(isoWeek)

export { dayjs }

/* ───────── User timezone ───────── */

/** Client-side copy of the user's timezone, kept in sync by plugins/preferences.ts */
let clientTimezone: string | null = null

export function setClientTimezone(tz: string | null) {
  clientTimezone = tz
}

/**
 * The signed-in user's timezone (Settings › Profile). Read per request on the server so the
 * server render and the client hydrate with identical dates.
 */
export function currentTimezone(): string {
  const fromApp = tryUseNuxtApp()?.$userTimezone?.()
  return fromApp || (import.meta.client ? clientTimezone : null) || APP_CONFIG.defaultTimezone
}

/** Today (plus an optional offset) as YYYY-MM-DD in the user's timezone */
export function todayIso(offsetDays = 0): string {
  return dayjs().tz(currentTimezone()).add(offsetDays, 'day').format('YYYY-MM-DD')
}

const CURRENCY_LOCALE: Record<Currency, string> = {
  USD: 'en-US',
  GBP: 'en-GB',
  CAD: 'en-CA',
  AUD: 'en-AU',
}

const nfCache = new Map<string, Intl.NumberFormat>()
function nf(locale: string, options: Intl.NumberFormatOptions) {
  const key = locale + JSON.stringify(options)
  let f = nfCache.get(key)
  if (!f) {
    f = new Intl.NumberFormat(locale, options)
    nfCache.set(key, f)
  }
  return f
}

const DASH = '—'

function isNum(v: number | null | undefined): v is number {
  return typeof v === 'number' && Number.isFinite(v)
}

/** $1,234.56 — pass `decimals: 0` for whole amounts */
export function formatMoney(
  value: number | null | undefined,
  currency: Currency = 'USD',
  decimals = 2,
): string {
  if (!isNum(value)) return DASH
  return nf(CURRENCY_LOCALE[currency], {
    style: 'currency',
    currency,
    minimumFractionDigits: decimals,
    maximumFractionDigits: decimals,
  }).format(value)
}

/** $359.7K, 1.2M. Pass a currency for money, omit it for plain counts. */
export function formatCompact(value: number | null | undefined, currency?: Currency): string {
  if (!isNum(value)) return DASH
  const opts: Intl.NumberFormatOptions = {
    notation: 'compact',
    maximumFractionDigits: Math.abs(value) < 1000 ? 0 : 1,
  }
  if (currency) Object.assign(opts, { style: 'currency', currency })
  return nf(currency ? CURRENCY_LOCALE[currency] : 'en-US', opts).format(value)
}

/** Ratio in, percent out: 0.165 → "16.5%" */
export function formatPercent(
  ratio: number | null | undefined,
  decimals = 1,
  { signed = false }: { signed?: boolean } = {},
): string {
  if (!isNum(ratio)) return DASH
  return nf('en-US', {
    style: 'percent',
    minimumFractionDigits: decimals,
    maximumFractionDigits: decimals,
    signDisplay: signed ? 'exceptZero' : 'auto',
  }).format(ratio)
}

export function formatNumber(value: number | null | undefined, decimals = 0): string {
  if (!isNum(value)) return DASH
  return nf('en-US', {
    minimumFractionDigits: decimals,
    maximumFractionDigits: decimals,
  }).format(value)
}

/**
 * Format a date or timestamp. Date-only strings (YYYY-MM-DD) are calendar dates and are
 * not shifted; timestamps are shown in the user's timezone.
 */
export function formatDate(
  value: string | Date,
  format = 'MMM D, YYYY',
  tz: string = currentTimezone(),
): string {
  if (typeof value === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(value)) {
    return dayjs(value).format(format)
  }
  return dayjs(value).tz(tz).format(format)
}

/** "Oct 8 – Oct 21, 2026", or "Dec 28, 2025 – Jan 10, 2026" across years */
export function formatPeriod(from: string, to: string): string {
  const a = dayjs(from)
  const b = dayjs(to)
  if (a.year() === b.year()) return `${a.format('MMM D')} – ${b.format('MMM D, YYYY')}`
  return `${a.format('MMM D, YYYY')} – ${b.format('MMM D, YYYY')}`
}

export type ValueFormat = 'money' | 'number' | 'percent' | 'decimal'

/** One entry point for every metric: chooses the formatter from a `format` tag. */
export function formatValue(
  value: number | null | undefined,
  format: ValueFormat,
  {
    currency = 'USD',
    compact = false,
    decimals,
  }: { currency?: Currency; compact?: boolean; decimals?: number } = {},
): string {
  switch (format) {
    case 'money':
      return compact ? formatCompact(value, currency) : formatMoney(value, currency, decimals ?? 0)
    case 'percent':
      return formatPercent(value, decimals ?? 1)
    case 'decimal':
      return formatNumber(value, decimals ?? 2)
    default:
      return compact ? formatCompact(value) : formatNumber(value, decimals ?? 0)
  }
}

/** "just now", "12m ago", "3h ago", "2d ago", then a short date */
export function formatRelative(iso: string, now: number = Date.now()): string {
  const mins = Math.round((now - Date.parse(iso)) / 60000)
  if (mins < 1) return 'just now'
  if (mins < 60) return `${mins}m ago`
  const h = Math.round(mins / 60)
  if (h < 24) return `${h}h ago`
  const d = Math.round(h / 24)
  if (d < 7) return `${d}d ago`
  return formatDate(iso, 'MMM D')
}

/** "1 row", "3 rows" (count formatted with thousands separators) */
export function plural(count: number, one: string, many = `${one}s`): string {
  return `${formatNumber(count)} ${count === 1 ? one : many}`
}
