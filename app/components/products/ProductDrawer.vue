<script setup lang="ts">
/**
 * Quick look at one ASIN without leaving the page: headline KPIs, daily sales and sessions,
 * stock per marketplace, and links to the full product page or to filter by it.
 */
const asin = defineModel<string | null>('asin', { required: true })

const filters = useFiltersStore()
const compareLabel = useCompareLabel()
const { data, pending, error, refresh } = useProductDetail(asin)

const open = computed({
  get: () => !!asin.value,
  set: (v: boolean) => {
    if (!v) asin.value = null
  },
})

// Avoid showing the previous product while the next one loads
const detail = computed(() => (data.value?.product.asin === asin.value ? data.value : null))
const currency = computed(() => detail.value?.period.currency ?? 'USD')

const chart = computed(() => {
  const d = detail.value?.daily ?? []
  return {
    categories: d.map((x) => x.date),
    series: [
      {
        name: 'Sales',
        role: 'current' as const,
        kind: 'area' as const,
        data: d.map((x) => x.sales),
      },
      { name: 'Sessions', data: d.map((x) => x.sessions), yAxis: 1 as const, color: undefined },
    ],
  }
})

function filterToProduct() {
  if (!asin.value) return
  filters.setAsins([asin.value])
  asin.value = null
}
</script>

<template>
  <SidePanel
    v-model:open="open"
    :title="detail?.product.title ?? 'Product'"
    :description="detail ? `${detail.product.asin} · ${detail.product.sku ?? ''}` : (asin ?? '')"
    size="lg"
  >
    <ErrorState
      v-if="error && !detail"
      compact
      :message="friendlyError(error)"
      :retrying="pending"
      @retry="refresh()"
    />
    <SkeletonCard v-else-if="!detail" variant="chart" :height="180" />
    <template v-else>
      <div class="flex items-start gap-4">
        <ProductImage :category="detail.product.category" :title="detail.product.title" size="md" />
        <div class="flex flex-col gap-1.5 min-w-0">
          <div class="flex flex-wrap items-center gap-2">
            <span class="text-lg font-semibold text-highlighted num">
              {{ formatMoney(detail.product.price, currency, 2) }}
            </span>
            <StatusChip :status="detail.product.stockHealth" size="xs" />
          </div>
          <RatingStars :rating="detail.product.rating" :count="detail.product.reviewCount" />
          <p v-if="detail.product.bsr" class="text-xs text-muted num">
            BSR #{{ formatNumber(detail.product.bsr) }} in {{ detail.product.bsrCategory }}
          </p>
        </div>
      </div>

      <div class="grid grid-cols-2 gap-3">
        <KpiCard
          label="Sales"
          :metric="detail.kpis.sales"
          format="money"
          :currency="currency"
          :compare-label="compareLabel"
        />
        <KpiCard label="Units" :metric="detail.kpis.units" :compare-label="compareLabel" />
        <KpiCard
          label="Conversion"
          :metric="detail.kpis.conversionRate"
          format="percent"
          :compare-label="compareLabel"
        />
        <KpiCard
          label="TACoS"
          :metric="detail.kpis.tacos"
          format="percent"
          invert
          :compare-label="compareLabel"
        />
      </div>

      <div class="card p-4">
        <p class="text-sm font-semibold text-highlighted mb-2">Sales & sessions</p>
        <TrendChart
          :categories="chart.categories"
          :series="chart.series"
          format="money"
          right-format="number"
          :currency="currency"
          :height="220"
          summary="Daily sales and sessions for this product"
        />
      </div>

      <div v-if="detail.inventory.length" class="card divide-y divide-default">
        <p class="px-4 py-2.5 text-sm font-semibold text-highlighted">Stock by marketplace</p>
        <div
          v-for="row in detail.inventory"
          :key="row.marketplace"
          class="flex items-center justify-between gap-3 px-4 py-2 text-sm"
        >
          <span class="flex items-center gap-2"
            ><MarketplaceFlag :code="row.marketplace" />{{ row.marketplace }}</span
          >
          <span class="text-muted num">{{ formatNumber(row.available) }} available</span>
          <span class="text-muted num hidden sm:inline">
            {{ row.daysOfCover !== null ? `${Math.round(row.daysOfCover)} days cover` : '—' }}
          </span>
          <StatusChip :status="row.status" size="xs" />
        </div>
      </div>
    </template>

    <template #footer>
      <UButton
        color="neutral"
        variant="ghost"
        label="Filter dashboard to this product"
        icon="i-lucide-filter"
        :disabled="!detail"
        @click="filterToProduct"
      />
      <UButton
        :to="asin ? { path: `/products/${asin}`, query: filters.urlQuery } : undefined"
        :disabled="!detail"
        icon="i-lucide-arrow-up-right"
        label="Open product page"
      />
    </template>
  </SidePanel>
</template>
