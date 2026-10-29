<script setup lang="ts">
/**
 * Time-series chart: lines, areas or bars, optional confidence band and target lines.
 * Legend items toggle series; the tooltip lists every visible series for the hovered point.
 */
import type { EChartsOption, SeriesOption } from 'echarts'
import type { Currency } from '~/types/api'
import type { ChartSeries, MarkLineDef } from '~/utils/chart'

const props = withDefaults(
  defineProps<{
    categories: string[]
    series: ChartSeries[]
    format?: ValueFormat
    rightFormat?: ValueFormat
    currency?: Currency
    height?: number | string
    summary: string
    band?: { name: string; lower: Array<number | null>; upper: Array<number | null> }
    markLines?: MarkLineDef[]
    /** Vertical marker lines on the x axis, e.g. "Today" or launch milestones */
    markX?: Array<{ value: string; label: string }>
    monthly?: boolean
    legend?: boolean
    loading?: boolean
    zoom?: boolean
  }>(),
  {
    format: 'number',
    rightFormat: undefined,
    currency: 'USD',
    height: 280,
    band: undefined,
    markLines: () => [],
    markX: () => [],
    monthly: false,
    legend: true,
    loading: false,
    zoom: false,
  },
)

const palette = useChartTheme()

const option = computed<EChartsOption>(() => {
  const p = palette.value
  const left = makeFormatter(props.format, props.currency)
  const right = makeFormatter(props.rightFormat ?? props.format, props.currency)
  const roleColor = { current: p.current, previous: p.previous, lastYear: p.lastYear }
  const colorOf = (s: ChartSeries, i: number) =>
    s.color ?? (s.role ? roleColor[s.role] : p.series[i % p.series.length]!)
  const base = baseChartOptions(p)
  const axis = axisStyle(p)
  const hasRight = props.series.some((s) => s.yAxis === 1)

  const series: SeriesOption[] = props.series.map((s, i) => {
    const color = colorOf(s, i)
    const common = {
      name: s.name,
      data: s.data,
      yAxisIndex: s.yAxis ?? 0,
      itemStyle: { color },
      emphasis: { focus: 'series' as const },
    }
    if (s.kind === 'bar') {
      return {
        ...common,
        type: 'bar',
        stack: s.stack,
        barMaxWidth: 28,
        itemStyle: { color, borderRadius: s.stack ? 0 : [3, 3, 0, 0] },
      }
    }
    return {
      ...common,
      type: 'line',
      stack: s.stack,
      smooth: 0.25,
      showSymbol: false,
      symbolSize: 6,
      connectNulls: false,
      lineStyle: {
        width: s.role === 'current' || !s.role ? 2.25 : 1.75,
        type: s.dashed ? 'dashed' : 'solid',
        color,
      },
      areaStyle: s.kind === 'area' ? { color, opacity: 0.12 } : undefined,
    }
  })

  // Confidence band: transparent lower series + stacked (upper − lower) area
  if (props.band) {
    const { lower, upper, name } = props.band
    series.push(
      {
        name: `${name} low`,
        type: 'line',
        data: lower,
        stack: 'band',
        lineStyle: { opacity: 0 },
        showSymbol: false,
        silent: true,
        tooltip: { show: false },
      },
      {
        name,
        type: 'line',
        data: upper.map((u, i) =>
          u === null || lower[i] === null ? null : u - (lower[i] as number),
        ),
        stack: 'band',
        lineStyle: { opacity: 0 },
        showSymbol: false,
        silent: true,
        areaStyle: { color: p.primary, opacity: 0.12 },
        itemStyle: { color: p.primary },
      },
    )
  }

  const first = series[0] as Record<string, unknown> | undefined
  if (first && (props.markLines.length || props.markX.length)) {
    first.markLine = {
      symbol: 'none',
      silent: true,
      label: { color: p.textMuted, fontSize: 11, position: 'insideEndTop' },
      data: [
        ...props.markLines.map((m) => ({
          yAxis: m.value,
          name: m.label,
          label: { formatter: m.label },
          lineStyle: { color: m.color ?? p.warning, type: 'dashed', width: 1.5 },
        })),
        ...props.markX.map((m) => ({
          xAxis: m.value,
          label: { formatter: m.label, position: 'insideEndTop' },
          lineStyle: { color: p.axis, type: 'dotted', width: 1 },
        })),
      ],
    }
  }

  const hiddenSelected = Object.fromEntries(
    props.series.filter((s) => s.hidden).map((s) => [s.name, false]),
  )

  return {
    ...base,
    grid: { ...base.grid, top: props.legend ? 36 : 12, bottom: props.zoom ? 40 : 8 },
    legend: props.legend
      ? {
          ...base.legend,
          data: props.series.map((s) => s.name).concat(props.band ? [props.band.name] : []),
          selected: hiddenSelected,
        }
      : { show: false },
    tooltip: {
      ...base.tooltip,
      formatter: (raw: unknown) => {
        const items = (Array.isArray(raw) ? raw : [raw]) as Array<{
          seriesName: string
          seriesIndex: number
          dataIndex: number
          axisValue: string
          value: number | null
          color: string
        }>
        if (!items.length) return ''
        const idx = items[0]!.dataIndex
        let html = `<div style="font-weight:600;margin-bottom:4px">${esc(tooltipDate(items[0]!.axisValue))}</div>`
        for (const it of items) {
          const def = props.series[it.seriesIndex]
          if (!def) continue
          const fmt = def.yAxis === 1 ? right.full : left.full
          const date = def.dates?.[idx]
          html += tooltipRow(
            colorOf(def, it.seriesIndex),
            it.seriesName,
            fmt(it.value),
            date ? axisDateLabel(date) : null,
          )
        }
        if (props.band) {
          const lo = props.band.lower[idx]
          const hi = props.band.upper[idx]
          if (lo !== null && lo !== undefined && hi !== null && hi !== undefined) {
            html += tooltipRow(p.primary, props.band.name, `${left.full(lo)} – ${left.full(hi)}`)
          }
        }
        return html
      },
    },
    xAxis: {
      type: 'category',
      data: props.categories,
      boundaryGap: props.series.some((s) => s.kind === 'bar'),
      ...axis,
      splitLine: { show: false },
      axisLabel: {
        ...axis.axisLabel,
        hideOverlap: true,
        formatter: (v: string) => axisDateLabel(v, props.monthly),
      },
    },
    yAxis: [
      {
        type: 'value',
        ...axis,
        axisLine: { show: false },
        axisLabel: { ...axis.axisLabel, formatter: left.axis },
      },
      ...(hasRight
        ? [
            {
              type: 'value' as const,
              ...axis,
              axisLine: { show: false },
              splitLine: { show: false },
              axisLabel: { ...axis.axisLabel, formatter: right.axis },
            },
          ]
        : []),
    ],
    dataZoom: props.zoom
      ? [
          { type: 'inside' },
          {
            type: 'slider',
            height: 18,
            bottom: 6,
            borderColor: p.grid,
            textStyle: { color: p.axis },
          },
        ]
      : [],
    series,
  }
})
</script>

<template>
  <BaseChart :option="option" :height="height" :summary="summary" :loading="loading" />
</template>
