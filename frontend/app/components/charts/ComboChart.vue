<script setup lang="ts">
/**
 * Bars (optionally stacked) on the left axis with lines on the right axis,
 * e.g. ad spend by type (bars) vs ad sales or ACoS (line).
 */
import type { Currency } from '~/types/api'
import type { ChartSeries } from '~/utils/chart'

const props = withDefaults(
  defineProps<{
    categories: string[]
    bars: ChartSeries[]
    lines: ChartSeries[]
    barFormat?: ValueFormat
    lineFormat?: ValueFormat
    /** Put lines on their own right axis (default) or share the bar axis */
    lineAxis?: 'right' | 'left'
    currency?: Currency
    height?: number | string
    summary: string
    loading?: boolean
  }>(),
  {
    barFormat: 'money',
    lineFormat: 'money',
    lineAxis: 'right',
    currency: 'USD',
    height: 300,
    loading: false,
  },
)

const series = computed<ChartSeries[]>(() => [
  ...props.bars.map((b) => ({
    ...b,
    kind: 'bar' as const,
    stack: b.stack ?? 'bars',
    yAxis: 0 as const,
  })),
  ...props.lines.map((l) => ({
    ...l,
    kind: 'line' as const,
    yAxis: props.lineAxis === 'right' ? (1 as const) : (0 as const),
  })),
])
</script>

<template>
  <TrendChart
    :categories="categories"
    :series="series"
    :format="barFormat"
    :right-format="lineFormat"
    :currency="currency"
    :height="height"
    :summary="summary"
    :loading="loading"
  />
</template>
