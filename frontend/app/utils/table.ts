import type { Currency } from '~/types/api'
import type { ValueFormat } from './format'

export type ColumnFormat = ValueFormat | 'text' | 'delta' | 'date'

export interface DataColumn<T> {
  /** Property of the row (also the sort key sent to the API) */
  key: keyof T & string
  label: string
  format?: ColumnFormat
  align?: 'left' | 'right' | 'center'
  sortable?: boolean
  /** For `delta`: lower is better */
  invert?: boolean
  decimals?: number
  /** Hidden until switched on in the column chooser */
  hidden?: boolean
  /** Can be hidden in the column chooser (first column never) */
  hideable?: boolean
  /** Tailwind min-width class, e.g. 'min-w-64' */
  width?: string
  /** Custom CSV value; defaults to the raw value */
  csv?: (row: T) => string | number | null
  /** false: left out of CSV exports (e.g. a row-actions column) */
  exportable?: boolean
  /** Short explanation shown as a header tooltip */
  help?: string
}

export interface SortState {
  key: string
  dir: 'asc' | 'desc'
}

export function parseSort(sort: string | undefined | null): SortState | null {
  if (!sort) return null
  const [key, dir] = sort.split(':')
  return key ? { key, dir: dir === 'asc' ? 'asc' : 'desc' } : null
}

export function formatCell(
  value: unknown,
  format: ColumnFormat,
  currency: Currency,
  decimals?: number,
): string {
  if (value === null || value === undefined || value === '') return '—'
  switch (format) {
    case 'text':
      return String(value)
    case 'date':
      return formatDate(String(value), 'MMM D, YYYY')
    case 'delta':
      return formatPercent(Number(value), 1, { signed: true })
    default:
      return formatValue(Number(value), format, { currency, decimals })
  }
}

/** Sort rows (and nested children) by a key; nulls always last. */
export function sortTree<T>(rows: T[], sort: SortState | null, childrenKey?: keyof T): T[] {
  if (!sort) return rows
  const dir = sort.dir === 'asc' ? 1 : -1
  const k = sort.key as keyof T
  const sorted = [...rows].sort((a, b) => {
    const av = a[k] as unknown
    const bv = b[k] as unknown
    if (av === null || av === undefined) return 1
    if (bv === null || bv === undefined) return -1
    if (typeof av === 'number' && typeof bv === 'number') return (av - bv) * dir
    return String(av).localeCompare(String(bv)) * dir
  })
  if (!childrenKey) return sorted
  return sorted.map((r) => {
    const children = r[childrenKey] as unknown
    return Array.isArray(children)
      ? { ...r, [childrenKey]: sortTree(children as T[], sort, childrenKey) }
      : r
  })
}

/**
 * Text that a spreadsheet would run as a formula (=, +, -, @, tab, CR) gets a leading apostrophe.
 * Numbers are written as numbers, so negative values stay numeric.
 */
export function csvEscape(v: unknown): string {
  if (v === null || v === undefined) return ''
  let s = String(v)
  if (typeof v !== 'number' && /^[=+\-@\t\r]/.test(s)) s = `'${s}`
  return /[",\n\r]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s
}

/** Build and download a CSV of the given columns; child rows follow their parent. */
export function downloadCsv<T>(
  filename: string,
  columns: DataColumn<T>[],
  rows: T[],
  childrenKey?: keyof T,
) {
  const lines = [columns.map((c) => csvEscape(c.label)).join(',')]
  const walk = (list: T[], depth: number) => {
    for (const r of list) {
      lines.push(
        columns
          .map((c, i) => {
            const raw = c.csv ? c.csv(r) : (r[c.key] as unknown)
            return csvEscape(i === 0 && depth ? `${'  '.repeat(depth)}${raw ?? ''}` : raw)
          })
          .join(','),
      )
      const children = childrenKey ? (r[childrenKey] as unknown) : null
      if (Array.isArray(children)) walk(children as T[], depth + 1)
    }
  }
  walk(rows, 0)
  // BOM so Excel opens UTF-8 correctly
  const blob = new Blob(['﻿', lines.join('\n')], { type: 'text/csv;charset=utf-8' })
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = filename.endsWith('.csv') ? filename : `${filename}.csv`
  document.body.appendChild(a)
  a.click()
  a.remove()
  setTimeout(() => URL.revokeObjectURL(url), 1000)
}
