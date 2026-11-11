<script setup lang="ts">
/**
 * The bi-weekly sheet's period trend charts (Amazon): Ads Sales % of Total Sales, PPC CVR and
 * TACoS over the last five periods, current year against the same dates last year.
 */
import type { PeriodTrendPoint, PeriodTrendValues } from '~/types/api'
import type { ChartSeries } from '~/utils/chart'

const props = defineProps<{ points: PeriodTrendPoint[] }>()

const METRICS: Array<{ key: keyof PeriodTrendValues; title: string; help: string }> = [
  { key: 'adShare', title: 'Ads Sales % of Total Sales', help: 'Ad sales ÷ total sales' },
  { key: 'cvr', title: 'PPC CVR', help: 'Ad orders ÷ ad clicks' },
  { key: 'tacos', title: 'TACoS', help: 'Ad spend ÷ total sales' },
]

const categories = computed(() =>
  props.points.map(
    (p) => `${formatDate(p.current.from, 'MMM D')} – ${formatDate(p.current.to, 'MMM D')}`,
  ),
)

const charts = computed(() =>
  METRICS.map((m) => {
    const series: ChartSeries[] = [
      {
        name: 'Current year',
        role: 'current',
        data: props.points.map((p) => p.values?.[m.key] ?? null),
      },
      {
        name: 'Last year',
        role: 'lastYear',
        data: props.points.map((p) => p.lastYearValues?.[m.key] ?? null),
        dates: props.points.map((p) => `${p.lastYear.from} – ${p.lastYear.to}`),
      },
    ]
    return {
      ...m,
      series,
      summary: `${m.title} by period. ${categories.value
        .map(
          (c, i) =>
            `${c}: ${formatPercent(series[0]!.data[i] ?? null)} vs ${formatPercent(series[1]!.data[i] ?? null)} last year`,
        )
        .join('. ')}.`,
    }
  }),
)
</script>

<template>
  <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
    <article
      v-for="c in charts"
      :key="c.key"
      class="flex flex-col gap-2 rounded-lg p-4 ring ring-default bg-default"
    >
      <header>
        <h3 class="text-sm font-semibold text-highlighted">{{ c.title }}</h3>
        <p class="text-xs text-muted">{{ c.help }}</p>
      </header>
      <TrendChart
        :categories="categories"
        :series="c.series"
        format="percent"
        :height="240"
        :summary="c.summary"
      />
    </article>
  </div>
</template>
