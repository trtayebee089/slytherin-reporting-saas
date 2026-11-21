<script setup lang="ts">
/**
 * Charts for the selected metric:
 * 1. cumulative actual vs the plan line (each period's target spread over its days) and the
 *    projection at the current daily pace; ratios show the cumulative ratio vs the ceiling;
 * 2. target vs actual vs projected for each period.
 */
import type { TargetAdditiveKey, TargetMetricDef, TargetPerformanceResponse } from '~/types/api'
import type { ChartSeries } from '~/utils/chart'
import type { ValueFormat } from '~/utils/format'
import { addDays } from '#shared/utils/period'
import { expectedCumulative } from '#shared/utils/targets'

const props = defineProps<{ data: TargetPerformanceResponse; def: TargetMetricDef }>()

const format = computed<ValueFormat>(() =>
  props.def.kind === 'ratio' ? 'percent' : props.def.kind === 'money' ? 'money' : 'number',
)
const periods = computed(() => props.data.periods.map((p) => p.period))
const targetOf = (period: number) =>
  props.data.plan?.targets.find((t) => t.period === period && t.metric === props.def.key)?.value ??
  null

const days = computed(() => {
  const first = periods.value[0]
  const last = periods.value[periods.value.length - 1]
  if (!first || !last) return []
  const out: string[] = []
  for (let d = first.start; d <= last.end; d = addDays(d, 1)) out.push(d)
  return out
})

const cumulative = computed(() => {
  const byDate = new Map(props.data.daily.map((r) => [r.date, r]))
  const pick = (k: TargetAdditiveKey | null, date: string) => (k ? (byDate.get(date)?.[k] ?? 0) : 0)
  const asOf = props.data.asOf
  const series: ChartSeries[] = []

  if (props.def.kind === 'ratio') {
    let num = 0
    let den = 0
    const actual = days.value.map((d) => {
      if (!asOf || d > asOf) return null
      num += pick(props.def.numerator as TargetAdditiveKey, d)
      den += pick(props.def.denominator as TargetAdditiveKey, d)
      return den > 0 ? num / den : null
    })
    const ceiling = days.value.map((d) => {
      const p = periods.value.find((x) => d >= x.start && d <= x.end)
      return p ? targetOf(p.number) : null
    })
    series.push({ name: `${props.def.label} to date`, data: actual, role: 'current' })
    if (ceiling.some((v) => v !== null)) {
      series.push({ name: 'Target ceiling', data: ceiling, role: 'previous', dashed: true })
    }
    return series
  }

  const key = props.def.key as TargetAdditiveKey
  let run = 0
  let lastActual: number | null = null
  const actual = days.value.map((d) => {
    if (!asOf || d > asOf) return null
    run += pick(key, d)
    lastActual = run
    return run
  })
  const plan = expectedCumulative(periods.value, targetOf)
  series.push({ name: 'Actual (cumulative)', data: actual, role: 'current', kind: 'area' })
  if (plan.some((p) => p.value !== null)) {
    series.push({ name: 'On plan', data: plan.map((p) => p.value), role: 'previous', dashed: true })
  }
  // Projection at the month's current daily pace, starting from the last actual day
  const monthDaily = props.data.summary.metrics.find((m) => m.metric === key)?.currentDaily ?? null
  if (asOf && monthDaily !== null && lastActual !== null && asOf < (days.value.at(-1) ?? '')) {
    const start = lastActual as number
    series.push({
      name: 'Projected',
      data: days.value.map((d) =>
        d < asOf
          ? null
          : start + monthDaily * Math.max(0, days.value.indexOf(d) - days.value.indexOf(asOf)),
      ),
      dashed: true,
    })
  }
  return series
})

const periodLabels = computed(() => periods.value.map((p) => `Period ${p.number}`))
const comparison = computed<ChartSeries[]>(() => {
  const metric = (i: number) =>
    props.data.periods[i]?.metrics.find((m) => m.metric === props.def.key)
  const idx = props.data.periods.map((_, i) => i)
  const out: ChartSeries[] = [
    {
      name: 'Target',
      data: idx.map((i) => metric(i)?.target ?? null),
      kind: 'bar',
      role: 'previous',
    },
    {
      name: 'Actual',
      data: idx.map((i) => metric(i)?.actual ?? null),
      kind: 'bar',
      role: 'current',
    },
  ]
  if (props.def.kind !== 'ratio') {
    out.push({
      name: 'Projected',
      data: idx.map((i) =>
        props.data.periods[i]?.state === 'in_progress' ? (metric(i)?.projected ?? null) : null,
      ),
      kind: 'bar',
    })
  }
  return out
})

const markX = computed(() =>
  props.data.asOf && days.value.includes(props.data.asOf)
    ? [{ value: props.data.asOf, label: 'Data through' }]
    : [],
)
</script>

<template>
  <div class="grid grid-cols-1 2xl:grid-cols-5 gap-4">
    <SectionCard
      class="2xl:col-span-3"
      :title="
        def.kind === 'ratio'
          ? `${def.label} to date vs target`
          : `Cumulative ${def.label.toLowerCase()} vs plan`
      "
      :description="
        def.kind === 'ratio'
          ? 'Running ratio from summed ad spend and sales; the dashed line is the period ceiling'
          : 'Actual to date, the plan line (each period\'s target spread over its days) and the projection at the current daily pace'
      "
    >
      <TrendChart
        :categories="days"
        :series="cumulative"
        :format="format"
        :currency="data.currency"
        :mark-x="markX"
        :height="300"
        :summary="`${def.label}: cumulative actual against the plan for ${monthLabel(data.month)}`"
      />
    </SectionCard>
    <SectionCard
      class="2xl:col-span-2"
      title="Periods compared"
      :description="
        def.kind === 'ratio'
          ? 'Target ceiling vs actual ratio per period'
          : 'Target, actual to date and projected final per period'
      "
    >
      <TrendChart
        :categories="periodLabels"
        :series="comparison"
        :format="format"
        :currency="data.currency"
        :height="300"
        :summary="`${def.label}: target versus actual and projection for each period`"
      />
    </SectionCard>
  </div>
</template>
