<script setup lang="ts">
/**
 * Daily sales: this period vs previous period vs same period last year.
 * Totals for each line sit above the chart; legend items toggle lines.
 */
import type { CompareMode, Currency, DailyComparisonPoint } from '~/types/api'
import type { ChartSeries } from '~/utils/chart'

const props = defineProps<{
  daily: DailyComparisonPoint[]
  currency: Currency
  compare: CompareMode
}>()

const sum = (vals: Array<number | null>) => vals.reduce<number>((s, v) => s + (v ?? 0), 0)

const totals = computed(() => {
  const cur = sum(props.daily.map((d) => d.current))
  const prev = props.compare === 'previous' ? sum(props.daily.map((d) => d.previous)) : null
  const ly = sum(props.daily.map((d) => d.lastYear))
  return [
    { label: 'This period', value: cur, change: null, swatch: 'bg-(--chart-current)' },
    ...(prev !== null
      ? [
          {
            label: 'Previous period',
            value: prev,
            change: prev ? (cur - prev) / prev : null,
            swatch: 'bg-(--chart-previous)',
          },
        ]
      : []),
    {
      label: 'Last year',
      value: ly,
      change: ly ? (cur - ly) / ly : null,
      swatch: 'bg-(--chart-last-year)',
    },
  ]
})

// With "compare to last year" the previous line would duplicate the last-year line
const series = computed<ChartSeries[]>(() => [
  { name: 'This period', role: 'current', kind: 'area', data: props.daily.map((d) => d.current) },
  ...(props.compare === 'previous'
    ? [
        {
          name: 'Previous period',
          role: 'previous' as const,
          dashed: true,
          data: props.daily.map((d) => d.previous),
          dates: props.daily.map((d) => d.previousDate),
        },
      ]
    : []),
  {
    name: 'Last year',
    role: 'lastYear',
    data: props.daily.map((d) => d.lastYear),
    dates: props.daily.map((d) => d.lastYearDate),
  },
])

const summary = computed(
  () =>
    `Daily sales. ${totals.value.map((t) => `${t.label}: ${formatMoney(t.value, props.currency, 0)}`).join('. ')}.`,
)
</script>

<template>
  <div class="flex flex-col gap-4">
    <dl class="flex flex-wrap gap-x-8 gap-y-3">
      <div v-for="t in totals" :key="t.label" class="min-w-0">
        <dt class="flex items-center gap-1.5 text-xs text-muted">
          <span class="size-2 rounded-sm" :class="t.swatch" aria-hidden="true" />
          {{ t.label }}
        </dt>
        <dd class="flex items-baseline gap-2">
          <span class="text-lg font-semibold text-highlighted num">{{
            formatMoney(t.value, currency, 0)
          }}</span>
          <DeltaBadge
            v-if="t.change !== null"
            :change="t.change"
            size="xs"
            variant="text"
            :context="`this period vs ${t.label.toLowerCase()}`"
          />
        </dd>
      </div>
    </dl>
    <TrendChart
      :categories="daily.map((d) => d.date)"
      :series="series"
      format="money"
      :currency="currency"
      :height="300"
      :summary="summary"
    />
  </div>
</template>
