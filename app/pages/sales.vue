<script setup lang="ts">
import type { Granularity, SalesAsinRow } from '~/types/api'
import type { DataColumn } from '~/utils/table'

useHead({ title: 'Sales' })

const filters = useFiltersStore()
const periodLabel = usePeriodLabel()
const compareLabel = useCompareLabel()

// Sensible bucket size for the period length; the user can still switch
const granularity = ref<Granularity>('day')
watch(
  () => rangeLength(filters.range),
  (days) => (granularity.value = days <= 45 ? 'day' : days <= 190 ? 'week' : 'month'),
  { immediate: true },
)

const sales = useSales(granularity)
const asins = useSalesAsins({ pageSize: 200 })

const data = computed(() => sales.data.value)
const currency = computed(() => data.value?.period.currency ?? 'USD')
const isEmpty = computed(
  () => !!data.value && data.value.kpis.sales.value === 0 && data.value.kpis.units.value === 0,
)

/* Table */
const sort = ref('sales:desc')
const columns: DataColumn<SalesAsinRow>[] = [
  {
    key: 'title',
    label: 'Product',
    format: 'text',
    width: 'min-w-72 max-w-md',
    csv: (r) => r.title,
  },
  { key: 'asin', label: 'ASIN', format: 'text' },
  { key: 'sku', label: 'SKU', format: 'text', hidden: true },
  { key: 'sales', label: 'Sales', format: 'money' },
  { key: 'salesChange', label: 'Δ Sales', format: 'delta' },
  { key: 'units', label: 'Units', format: 'number' },
  { key: 'unitsChange', label: 'Δ Units', format: 'delta', hidden: true },
  { key: 'orders', label: 'Orders', format: 'number', hidden: true },
  { key: 'sessions', label: 'Sessions', format: 'number' },
  { key: 'conversionRate', label: 'Conv. rate', format: 'percent', help: 'Orders ÷ sessions' },
  { key: 'buyBoxPct', label: 'Buy Box', format: 'percent' },
  { key: 'averageOrderValue', label: 'AOV', format: 'money', decimals: 2, hidden: true },
  { key: 'adSales', label: 'Ad sales', format: 'money', hidden: true },
  { key: 'tacos', label: 'TACoS', format: 'percent', help: 'Ad spend ÷ sales. Lower is better.' },
]

/* Drawer: child ASINs open the quick look; parents drill the whole page into that family */
const drawerAsin = ref<string | null>(null)
function onRow(row: SalesAsinRow) {
  if (row.isParent) filters.setAsins([row.asin])
  else drawerAsin.value = row.asin
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Sales" :subtitle="periodLabel" />

    <div v-if="sales.error.value && !data" class="card">
      <ErrorState
        :message="friendlyError(sales.error.value)"
        :retrying="sales.pending.value"
        @retry="sales.refresh()"
      />
    </div>

    <div v-else-if="isEmpty" class="card">
      <EmptyState
        icon="i-lucide-chart-no-axes-column"
        title="No sales in this period"
        description="Try a different period, marketplace or product selection."
      >
        <UButton
          color="neutral"
          variant="outline"
          size="sm"
          label="Clear product filter"
          @click="filters.setAsins([])"
        />
      </EmptyState>
    </div>

    <template v-else>
      <section
        data-present-section
        aria-label="Sales metrics"
        class="grid grid-cols-1 min-[420px]:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-6 gap-4"
      >
        <template v-if="data">
          <KpiCard
            label="Sales"
            :metric="data.kpis.sales"
            format="money"
            :currency="currency"
            :compare-label="compareLabel"
          />
          <KpiCard label="Units" :metric="data.kpis.units" :compare-label="compareLabel" />
          <KpiCard label="Sessions" :metric="data.kpis.sessions" :compare-label="compareLabel" />
          <KpiCard
            label="Conversion rate"
            :metric="data.kpis.conversionRate"
            format="percent"
            help="Orders ÷ sessions (unit session percentage)."
            :compare-label="compareLabel"
          />
          <KpiCard
            label="Buy Box %"
            :metric="data.kpis.buyBoxPct"
            format="percent"
            :target="{ value: 0.9, kind: 'min', label: 'Target' }"
            help="Share of sessions where you owned the Buy Box."
            :compare-label="compareLabel"
          />
          <KpiCard
            label="Avg order value"
            :metric="data.kpis.averageOrderValue"
            format="money"
            :decimals="2"
            :currency="currency"
            :compare-label="compareLabel"
          />
        </template>
        <template v-else>
          <SkeletonCard v-for="i in 6" :key="i" variant="kpi" />
        </template>
      </section>

      <SectionCard
        title="Trend"
        :description="`${periodLabel}`"
        :loading="sales.pending.value"
        :error="sales.error.value"
        :empty="!data?.trend.length"
        :skeleton-height="300"
        @retry="sales.refresh()"
      >
        <SalesTrendCard
          v-if="data"
          v-model:granularity="granularity"
          :trend="data.trend"
          :comparison-trend="data.comparisonTrend"
          :currency="currency"
          :compare="filters.compare"
        />
      </SectionCard>

      <SectionCard
        title="Sales by ASIN"
        description="Parent ASINs expand to their children. Click a child for a quick look, or a parent to filter the page to that family."
        flush
        skeleton="table"
        :loading="asins.pending.value"
        :error="asins.error.value"
        :empty="!asins.data.value?.items.length"
        @retry="asins.refresh()"
      >
        <DataTable
          v-model:sort="sort"
          :rows="asins.data.value?.items"
          :columns="columns"
          row-key="asin"
          children-key="children"
          :currency="currency"
          :page-size="25"
          export-name="sales-by-asin"
          storage-key="sales-asins"
          clickable
          @row-click="onRow"
        >
          <template #cell-title="{ row, depth }">
            <span
              class="block truncate max-w-md"
              :class="depth === 0 ? 'font-medium text-highlighted' : 'text-default'"
              :title="row.title"
            >
              {{ depth > 0 ? row.title.replace(/^.*?,\s*/, '') : row.title }}
            </span>
          </template>
          <template #cell-asin="{ row }">
            <span class="font-mono text-xs text-muted">{{ row.asin }}</span>
          </template>
          <template #cell-buyBoxPct="{ row }">
            <span :class="row.buyBoxPct < 0.9 ? 'text-(--metric-negative) font-medium' : ''">
              {{ formatPercent(row.buyBoxPct) }}
            </span>
          </template>
        </DataTable>
      </SectionCard>
    </template>

    <ProductDrawer v-model:asin="drawerAsin" />
  </div>
</template>
