<script setup lang="ts">
import type { ChartSeries } from '~/utils/chart'

useHead({ title: 'Forecasting' })

const filters = useFiltersStore()
const { data, pending, error, refresh } = useForecast()

const currency = computed(() => data.value?.period.currency ?? 'USD')
const lastActual = computed(() => data.value?.sales.findLast((p) => p.actual !== null)?.date)

const subtitle = computed(() =>
  lastActual.value
    ? `Next ${data.value!.horizonDays} days from ${formatDate(lastActual.value)}, based on the last 28 days and seasonality`
    : 'Next 90 days',
)

/* Sales forecast */
const sales = computed(() => data.value?.sales ?? [])
const salesSeries = computed<ChartSeries[]>(() => [
  { name: 'Actual', role: 'current', data: sales.value.map((p) => p.actual) },
  { name: 'Forecast', role: 'current', dashed: true, data: sales.value.map((p) => p.forecast) },
])
const band = computed(() => ({
  name: '80% range',
  lower: sales.value.map((p) => p.lower),
  upper: sales.value.map((p) => p.upper),
}))

const horizons = computed(() => {
  const future = sales.value.filter((p) => p.actual === null)
  const sum = (n: number, key: 'forecast' | 'lower' | 'upper') =>
    future.slice(0, n).reduce((s, p) => s + (p[key] ?? 0), 0)
  return [30, 60, 90].map((n) => ({
    days: n,
    value: sum(n, 'forecast'),
    lower: sum(n, 'lower'),
    upper: sum(n, 'upper'),
  }))
})

/* Inventory runway */
const runway = computed(() => (data.value?.runway ?? []).slice(0, 6))
const runwaySeries = computed<ChartSeries[]>(() =>
  runway.value.map((r) => ({
    name: `${r.title} (${r.marketplace})`,
    data: r.points.map((p) => p.units),
  })),
)
const runwayDates = computed(() => runway.value[0]?.points.map((p) => p.date) ?? [])

function stockoutLabel(r: (typeof runway.value)[number]) {
  if (r.points[0]?.units === 0) return 'Out of stock now'
  if (!r.stockoutDate) return 'No stockout in 90 days'
  return `Out ${formatDate(r.stockoutDate, 'MMM D')} (${daysUntil(r.stockoutDate)}d)`
}

function daysUntil(date: string | null) {
  if (!date || !lastActual.value) return null
  return daysBetween(lastActual.value, date)
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Forecasting" :subtitle="subtitle" />

    <div v-if="error && !data" class="card">
      <ErrorState :message="friendlyError(error)" :retrying="pending" @retry="refresh()" />
    </div>

    <template v-else>
      <section
        data-present-section
        aria-label="Forecast totals"
        class="grid grid-cols-1 sm:grid-cols-3 gap-4"
      >
        <template v-if="data">
          <div v-for="h in horizons" :key="h.days" class="card p-4">
            <p class="text-sm text-muted">Next {{ h.days }} days</p>
            <p class="mt-1 text-2xl font-semibold text-highlighted num">
              {{ formatMoney(h.value, currency, 0) }}
            </p>
            <p class="mt-1 text-xs text-muted num">
              Likely range {{ formatCompact(h.lower, currency) }} –
              {{ formatCompact(h.upper, currency) }}
            </p>
          </div>
        </template>
        <template v-else>
          <SkeletonCard v-for="i in 3" :key="i" variant="text" :rows="3" />
        </template>
      </section>

      <SectionCard
        title="Sales forecast"
        description="Last 90 days of actual sales and the next 90 days with an 80% confidence range. Q4 peaks come from last year’s seasonality."
        :loading="pending"
        :error="error"
        :empty="!sales.length"
        :skeleton-height="320"
        @retry="refresh()"
      >
        <TrendChart
          :categories="sales.map((p) => p.date)"
          :series="salesSeries"
          :band="band"
          :mark-x="lastActual ? [{ value: lastActual, label: 'Today' }] : []"
          format="money"
          :currency="currency"
          :height="320"
          zoom
          summary="Daily sales for the last 90 days and the forecast for the next 90 days with an 80 percent range"
        />
      </SectionCard>

      <div class="grid grid-cols-1 xl:grid-cols-3 gap-6">
        <SectionCard
          title="Inventory runway"
          description="Projected units on hand for the ASINs closest to stocking out (inbound arrives in ~3 weeks)"
          class="xl:col-span-2"
          :loading="pending"
          :error="error"
          :empty="!runway.length"
          empty-title="No stockout risk"
          empty-description="Every ASIN in this selection has more than 90 days of cover."
          @retry="refresh()"
        >
          <TrendChart
            :categories="runwayDates"
            :series="runwaySeries"
            format="number"
            :height="280"
            summary="Projected units on hand per ASIN over the next 90 days"
          />
          <ul
            class="mt-4 grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-2 border-t border-default pt-4"
          >
            <li
              v-for="r in runway"
              :key="`${r.asin}|${r.marketplace}`"
              class="flex items-center justify-between gap-2 text-sm"
            >
              <NuxtLink
                :to="{ path: `/products/${r.asin}`, query: filters.urlQuery }"
                class="flex items-center gap-1.5 min-w-0 hover:text-primary"
              >
                <MarketplaceFlag :code="r.marketplace" />
                <span class="truncate">{{ r.title }}</span>
              </NuxtLink>
              <span
                class="shrink-0 text-xs num"
                :class="
                  (daysUntil(r.stockoutDate) ?? 999) < 21
                    ? 'text-(--metric-negative) font-medium'
                    : 'text-muted'
                "
              >
                {{ stockoutLabel(r) }}
              </span>
            </li>
          </ul>
        </SectionCard>

        <SectionCard
          title="Ad budget scenario"
          description="Projected next 30 days if the ad budget changes"
          :loading="pending"
          :error="error"
          :empty="!data"
          skeleton="list"
          @retry="refresh()"
        >
          <AdScenario v-if="data" :baseline="data.scenario" :currency="currency" />
        </SectionCard>
      </div>
    </template>
  </div>
</template>
