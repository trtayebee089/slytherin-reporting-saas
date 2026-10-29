<script setup lang="ts">
/**
 * Waterfall: totals stand on the axis, decreases hang from the running total.
 * Built from an invisible "base" bar stacked under the visible delta bar.
 */
import type { EChartsOption } from 'echarts'
import type { Currency } from '~/types/api'

export interface WaterfallStepInput {
  label: string
  value: number
  kind: 'total' | 'decrease' | 'increase'
}

const props = withDefaults(
  defineProps<{
    steps: WaterfallStepInput[]
    currency?: Currency
    height?: number | string
    summary: string
    loading?: boolean
  }>(),
  { currency: 'USD', height: 320, loading: false },
)

const palette = useChartTheme()

const option = computed<EChartsOption>(() => {
  const p = palette.value
  const fmt = makeFormatter('money', props.currency)
  const base: number[] = []
  const delta: number[] = []
  const colors: string[] = []
  let running = 0
  props.steps.forEach((s, i) => {
    const isLast = i === props.steps.length - 1
    if (s.kind === 'total') {
      running = s.value
      base.push(Math.min(0, s.value))
      delta.push(Math.abs(s.value))
      colors.push(isLast ? (s.value >= 0 ? p.positive : p.negative) : p.primary)
    } else {
      const amount = Math.abs(s.value)
      const next = s.kind === 'decrease' ? running - amount : running + amount
      base.push(Math.min(running, next))
      delta.push(amount)
      colors.push(s.kind === 'decrease' ? p.negative : p.positive)
      running = next
    }
  })
  const revenue = props.steps[0]?.value || 1
  const b = baseChartOptions(p)
  const axis = axisStyle(p)

  return {
    ...b,
    legend: { show: false },
    grid: { ...b.grid, top: 24 },
    tooltip: {
      ...b.tooltip,
      axisPointer: { type: 'shadow' },
      formatter: (raw: unknown) => {
        const it = (Array.isArray(raw) ? raw : [raw]).find(
          (x: { seriesIndex: number }) => x.seriesIndex === 1,
        ) as { dataIndex: number } | undefined
        if (!it) return ''
        const s = props.steps[it.dataIndex]!
        const signed = s.kind === 'decrease' ? -Math.abs(s.value) : s.value
        return `<div style="font-weight:600;margin-bottom:4px">${esc(s.label)}</div>${tooltipRow(colors[it.dataIndex]!, 'Amount', fmt.full(signed))}${tooltipRow(colors[it.dataIndex]!, 'Share of revenue', formatPercent(Math.abs(s.value) / revenue))}`
      },
    },
    xAxis: {
      type: 'category',
      data: props.steps.map((s) => s.label),
      ...axis,
      splitLine: { show: false },
      axisLabel: {
        ...axis.axisLabel,
        interval: 0,
        fontSize: 10,
        lineHeight: 12,
        // One word per line keeps eight steps readable in a half-width card
        formatter: (v: string) => v.replace('Contribution', 'Contrib.').split(' ').join('\n'),
      },
    },
    yAxis: {
      type: 'value',
      ...axis,
      axisLine: { show: false },
      axisLabel: { ...axis.axisLabel, formatter: fmt.axis },
    },
    series: [
      {
        type: 'bar',
        stack: 'w',
        data: base,
        itemStyle: { color: 'transparent' },
        emphasis: { disabled: true },
        silent: true,
      },
      {
        type: 'bar',
        stack: 'w',
        barMaxWidth: 48,
        data: delta.map((v, i) => ({ value: v, itemStyle: { color: colors[i], borderRadius: 3 } })),
        label: {
          show: true,
          position: 'top',
          color: p.textMuted,
          fontSize: 11,
          formatter: (x: { dataIndex: number }) => {
            const s = props.steps[x.dataIndex]!
            return fmt.axis(s.kind === 'decrease' ? -Math.abs(s.value) : s.value)
          },
        },
      },
    ],
  }
})
</script>

<template>
  <BaseChart :option="option" :height="height" :summary="summary" :loading="loading" />
</template>
