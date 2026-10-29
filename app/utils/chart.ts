import type { Currency } from '~/types/api'
import type { ValueFormat } from './format'

export type SeriesRole = 'current' | 'previous' | 'lastYear'

export interface ChartSeries {
  name: string
  data: Array<number | null>
  /** Explicit color; otherwise taken from `role` or the categorical palette */
  color?: string
  role?: SeriesRole
  kind?: 'line' | 'area' | 'bar'
  dashed?: boolean
  stack?: string
  /** 0 = left axis, 1 = right axis */
  yAxis?: 0 | 1
  /** Per-point dates shown in the tooltip (e.g. the matching previous-period day) */
  dates?: Array<string | null>
  /** Hidden in the legend initially */
  hidden?: boolean
}

export interface MarkLineDef {
  value: number
  label: string
  color?: string
  yAxis?: 0 | 1
}

/** Short axis labels: "Oct 8", "Oct '26" for monthly buckets, plain text otherwise */
export function axisDateLabel(value: string, monthly = false): string {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return value
  return monthly ? formatDate(value, "MMM 'YY") : formatDate(value, 'MMM D')
}

export function tooltipDate(value: string): string {
  return /^\d{4}-\d{2}-\d{2}$/.test(value) ? formatDate(value, 'ddd, MMM D, YYYY') : value
}

export function makeFormatter(format: ValueFormat, currency: Currency) {
  return {
    full: (v: number | null | undefined) =>
      formatValue(v, format, { currency, decimals: format === 'money' ? 0 : undefined }),
    axis: (v: number) =>
      formatValue(v, format, {
        currency,
        compact: true,
        decimals: format === 'percent' ? 0 : undefined,
      }),
  }
}

/** Escape text placed into tooltip HTML */
export function esc(s: string): string {
  return s.replace(/[&<>"']/g, (c) => `&#${c.charCodeAt(0)};`)
}

export function tooltipRow(color: string, label: string, value: string, sub?: string | null) {
  return `<div style="display:flex;align-items:center;gap:8px;min-width:180px;line-height:1.7">
    <span style="width:8px;height:8px;border-radius:2px;background:${color};flex:none"></span>
    <span style="flex:1;opacity:.8">${esc(label)}${sub ? ` <span style="opacity:.6">· ${esc(sub)}</span>` : ''}</span>
    <span style="font-weight:600;font-variant-numeric:tabular-nums">${esc(value)}</span>
  </div>`
}
