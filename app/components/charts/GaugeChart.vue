<script setup lang="ts">
/**
 * Arc gauge for "used vs limit" style values (FBA capacity, budget pacing).
 * Color turns amber past `warnAt` and red past `dangerAt` (fractions of max).
 */
import type { EChartsOption } from 'echarts'
import type { Currency } from '~/types/api'

const props = withDefaults(
  defineProps<{
    value: number
    max: number
    label?: string
    format?: ValueFormat
    currency?: Currency
    warnAt?: number
    dangerAt?: number
    height?: number | string
    summary: string
  }>(),
  { label: '', format: 'number', currency: 'USD', warnAt: 0.8, dangerAt: 0.95, height: 180 },
)

const palette = useChartTheme()
const ratio = computed(() => (props.max ? props.value / props.max : 0))

const option = computed<EChartsOption>(() => {
  const p = palette.value
  const color =
    ratio.value >= props.dangerAt
      ? p.negative
      : ratio.value >= props.warnAt
        ? p.warning
        : p.positive
  return {
    series: [
      {
        type: 'gauge',
        startAngle: 210,
        endAngle: -30,
        min: 0,
        max: 100,
        radius: '100%',
        center: ['50%', '62%'],
        progress: { show: true, width: 12, roundCap: true, itemStyle: { color } },
        axisLine: { roundCap: true, lineStyle: { width: 12, color: [[1, p.grid]] } },
        axisTick: { show: false },
        splitLine: { show: false },
        axisLabel: { show: false },
        pointer: { show: false },
        anchor: { show: false },
        title: { show: !!props.label, offsetCenter: [0, '38%'], color: p.textMuted, fontSize: 11 },
        detail: {
          valueAnimation: true,
          offsetCenter: [0, '0%'],
          fontSize: 22,
          fontWeight: 600,
          color: p.text,
          formatter: () => formatPercent(ratio.value, 0),
        },
        data: [{ value: Math.min(100, ratio.value * 100), name: props.label }],
      },
    ],
  }
})

const caption = computed(() => {
  const f = (v: number) => formatValue(v, props.format, { currency: props.currency, compact: true })
  return `${f(props.value)} of ${f(props.max)}`
})
</script>

<template>
  <div class="flex flex-col items-center">
    <BaseChart :option="option" :height="height" :summary="`${summary}: ${caption}`" />
    <p class="-mt-4 text-xs text-muted num">{{ caption }}</p>
  </div>
</template>
