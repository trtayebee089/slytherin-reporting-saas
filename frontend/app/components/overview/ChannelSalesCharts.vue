<script setup lang="ts">
/**
 * The bi-weekly sheet's "Current Period, Previous Period and Last Year Sales Comparison" charts:
 * one per sales channel (Amazon, Shopify), day by day. Each line's total sits above its chart.
 */
import type { ChannelDailySales } from '~/types/api'
import type { ChartSeries } from '~/utils/chart'

const props = defineProps<{ channels: ChannelDailySales[] }>()

const sum = (vals: Array<number | null>) =>
  vals.some((v) => v !== null) ? vals.reduce<number>((s, v) => s + (v ?? 0), 0) : null

const charts = computed(() =>
  props.channels.map((c) => {
    const cur = sum(c.daily.map((d) => d.current))
    const prev = sum(c.daily.map((d) => d.previous))
    const ly = sum(c.daily.map((d) => d.lastYear))
    const change = (base: number | null) => (cur !== null && base ? (cur - base) / base : null)
    const series: ChartSeries[] = [
      { name: 'Current period', role: 'current', data: c.daily.map((d) => d.current) },
      {
        name: 'Previous period',
        role: 'previous',
        data: c.daily.map((d) => d.previous),
        dates: c.daily.map((d) => d.previousDate),
      },
      {
        name: 'Last year',
        role: 'lastYear',
        data: c.daily.map((d) => d.lastYear),
        dates: c.daily.map((d) => d.lastYearDate),
      },
    ]
    const totals = [
      { label: 'Current period', value: cur, change: null, swatch: 'bg-(--chart-current)' },
      {
        label: 'Previous period',
        value: prev,
        change: change(prev),
        swatch: 'bg-(--chart-previous)',
      },
      { label: 'Last year', value: ly, change: change(ly), swatch: 'bg-(--chart-last-year)' },
    ]
    return {
      ...c,
      series,
      totals,
      summary: `${c.label} daily sales. ${totals
        .map(
          (t) =>
            `${t.label}: ${t.value === null ? 'no data' : formatMoney(t.value, c.currency, 0)}`,
        )
        .join('. ')}.`,
    }
  }),
)
</script>

<template>
  <div class="grid grid-cols-1 gap-4" :class="channels.length > 1 ? '2xl:grid-cols-2' : ''">
    <article
      v-for="c in charts"
      :key="c.key"
      class="overflow-hidden rounded-lg ring ring-default bg-default"
    >
      <header
        class="border-b px-4 py-2 text-center font-semibold text-highlighted"
        :class="
          c.key === 'shopify'
            ? 'border-emerald-300/60 bg-emerald-100 dark:border-emerald-400/20 dark:bg-emerald-400/10'
            : 'border-amber-300/60 bg-amber-100 dark:border-amber-400/20 dark:bg-amber-400/10'
        "
      >
        {{ c.label }}
      </header>
      <div class="flex flex-col gap-4 p-4">
        <dl class="flex flex-wrap gap-x-8 gap-y-3">
          <div v-for="t in c.totals" :key="t.label" class="min-w-0">
            <dt class="flex items-center gap-1.5 text-xs text-muted">
              <span class="size-2 rounded-sm" :class="t.swatch" aria-hidden="true" />
              {{ t.label }}
            </dt>
            <dd class="flex items-baseline gap-2">
              <span class="text-lg font-semibold text-highlighted num">{{
                t.value === null ? '—' : formatMoney(t.value, c.currency, 0)
              }}</span>
              <DeltaBadge
                v-if="t.change !== null"
                :change="t.change"
                size="xs"
                variant="text"
                :context="`current period vs ${t.label.toLowerCase()}`"
              />
            </dd>
          </div>
        </dl>
        <TrendChart
          :categories="c.daily.map((d) => d.date)"
          :series="c.series"
          format="money"
          :currency="c.currency"
          :height="300"
          :summary="c.summary"
        />
      </div>
    </article>
  </div>
</template>
