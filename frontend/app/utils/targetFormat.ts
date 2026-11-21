import type { Currency, TargetMetricDef, TargetPeriodState, TargetStatus } from '~/types/api'

/** Status colors of the Target Planner: green ahead/achieved, blue on track, amber behind, red at risk */
export const TARGET_STATUS: Record<
  TargetStatus,
  {
    label: string
    color: 'success' | 'info' | 'warning' | 'error' | 'neutral'
    icon: string
    bar: string
  }
> = {
  achieved: {
    label: 'Achieved',
    color: 'success',
    icon: 'i-lucide-badge-check',
    bar: 'bg-success',
  },
  ahead: { label: 'Ahead', color: 'success', icon: 'i-lucide-trending-up', bar: 'bg-success' },
  on_track: { label: 'On track', color: 'info', icon: 'i-lucide-gauge', bar: 'bg-info' },
  behind: { label: 'Behind', color: 'warning', icon: 'i-lucide-trending-down', bar: 'bg-warning' },
  at_risk: { label: 'At risk', color: 'error', icon: 'i-lucide-octagon-alert', bar: 'bg-error' },
  not_started: { label: 'Not started', color: 'neutral', icon: 'i-lucide-clock', bar: 'bg-muted' },
  awaiting_data: {
    label: 'Awaiting data',
    color: 'neutral',
    icon: 'i-lucide-hourglass',
    bar: 'bg-muted',
  },
  no_target: {
    label: 'No target',
    color: 'neutral',
    icon: 'i-lucide-circle-dashed',
    bar: 'bg-muted',
  },
}

export const PERIOD_STATE_LABEL: Record<TargetPeriodState, string> = {
  upcoming: 'Upcoming',
  awaiting_data: 'Awaiting data',
  in_progress: 'In progress',
  completed: 'Completed',
}

/** A target or actual in its metric's unit: money, count or ratio (percent) */
export function formatTargetValue(
  def: Pick<TargetMetricDef, 'kind'>,
  value: number | null | undefined,
  currency: Currency,
  { compact = false, decimals }: { compact?: boolean; decimals?: number } = {},
): string {
  if (def.kind === 'ratio') return formatPercent(value, decimals ?? 1)
  if (def.kind === 'money') {
    return compact ? formatCompact(value, currency) : formatMoney(value, currency, decimals ?? 0)
  }
  return compact ? formatCompact(value) : formatNumber(value, decimals ?? 0)
}

/** Ratio variance in percentage points: +2.5 pts */
export function formatPoints(v: number | null | undefined): string {
  if (v === null || v === undefined || !Number.isFinite(v)) return '—'
  const pts = v * 100
  return `${pts > 0 ? '+' : ''}${pts.toFixed(1)} pts`
}

export function monthLabel(ym: string): string {
  return formatDate(`${ym}-01`, 'MMMM YYYY')
}
