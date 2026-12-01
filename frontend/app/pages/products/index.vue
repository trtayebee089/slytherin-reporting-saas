<script setup lang="ts">
import { refDebounced, useLocalStorage } from '@vueuse/core'
import type { ProductCard, StockHealth } from '~/types/api'
import type { DataColumn } from '~/utils/table'

useHead({ title: 'Products' })

const filters = useFiltersStore()
const periodLabel = usePeriodLabel()
const canManage = useCan('feeder.products')
const canImport = useCan('feeder.import')
const addOpen = ref(false)
const importTo = { path: '/data-feeder/import', query: { type: 'products' } }
const TEMPLATE = '/templates/product-catalog-template.csv?v=2'

const view = useLocalStorage<'grid' | 'list'>('products:view', 'grid', { initOnMounted: true })
const searchInput = ref('')
const search = refDebounced(searchInput, 300)
const sort = ref('sales:desc')
const health = ref<StockHealth | 'all'>('all')
const page = ref(1)
const PAGE_SIZE = 24

const SORTS = [
  { value: 'sales:desc', label: 'Top sales' },
  { value: 'units:desc', label: 'Most units' },
  { value: 'margin:desc', label: 'Highest margin' },
  { value: 'margin:asc', label: 'Lowest margin' },
  { value: 'rating:desc', label: 'Best rated' },
  { value: 'bsr:asc', label: 'Best seller rank' },
  { value: 'price:desc', label: 'Highest price' },
]
const HEALTH = [
  { value: 'all', label: 'Any stock' },
  { value: 'critical', label: 'Critical' },
  { value: 'low', label: 'Low' },
  { value: 'healthy', label: 'Healthy' },
  { value: 'overstock', label: 'Overstock' },
  { value: 'out_of_stock', label: 'Out of stock' },
]

const { data, pending, error, refresh } = useProducts(() => ({
  search: search.value || undefined,
  sort: sort.value,
}))
const currency = computed(() => data.value?.period.currency ?? 'USD')

const items = computed(() =>
  (data.value?.items ?? []).filter((p) => health.value === 'all' || p.stockHealth === health.value),
)
watch([search, sort, health, () => filters.apiQuery], () => (page.value = 1))
const pageItems = computed(() =>
  items.value.slice((page.value - 1) * PAGE_SIZE, page.value * PAGE_SIZE),
)

const linkTo = (asin: string) => ({ path: `/products/${asin}`, query: filters.urlQuery })

const columns: DataColumn<ProductCard>[] = [
  { key: 'title', label: 'Product', format: 'text', width: 'min-w-80' },
  { key: 'asin', label: 'ASIN', format: 'text' },
  { key: 'price', label: 'Price', format: 'money', decimals: 2 },
  { key: 'rating', label: 'Rating', format: 'decimal', decimals: 1 },
  { key: 'reviewCount', label: 'Reviews', format: 'number' },
  {
    key: 'bsr',
    label: 'BSR',
    format: 'number',
    help: 'Best Seller Rank in its main category (lower is better)',
  },
  { key: 'sales', label: 'Sales', format: 'money' },
  { key: 'salesChange', label: 'Δ Sales', format: 'delta' },
  { key: 'units', label: 'Units', format: 'number', hidden: true },
  { key: 'marginPct', label: 'Margin', format: 'percent' },
  { key: 'daysOfCover', label: 'Days cover', format: 'number', hidden: true },
  { key: 'stockHealth', label: 'Stock', format: 'text' },
]
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Products" :subtitle="periodLabel">
      <template v-if="canManage || canImport" #actions>
        <UButton
          v-if="canImport"
          :to="importTo"
          color="neutral"
          variant="outline"
          icon="i-lucide-file-up"
          label="Import products"
        />
        <UButton
          v-if="canManage"
          icon="i-lucide-plus"
          label="Add product"
          @click="addOpen = true"
        />
      </template>
    </PageHeader>
    <ProductFormModal v-if="canManage" v-model:open="addOpen" @saved="refresh()" />

    <div class="flex flex-wrap items-center gap-2">
      <UInput
        v-model="searchInput"
        icon="i-lucide-search"
        placeholder="Search title or ASIN…"
        class="w-full sm:w-72"
        aria-label="Search products"
      />
      <USelect
        v-model="sort"
        :items="SORTS"
        value-key="value"
        class="w-44"
        aria-label="Sort products"
      />
      <USelect
        v-model="health"
        :items="HEALTH"
        value-key="value"
        class="w-36"
        aria-label="Stock health"
      />
      <span class="ms-auto text-sm text-muted num" aria-live="polite"
        >{{ items.length }} products</span
      >
      <UFieldGroup role="radiogroup" aria-label="View">
        <UButton
          icon="i-lucide-layout-grid"
          color="neutral"
          :variant="view === 'grid' ? 'solid' : 'outline'"
          role="radio"
          :aria-checked="view === 'grid'"
          aria-label="Grid view"
          @click="view = 'grid'"
        />
        <UButton
          icon="i-lucide-list"
          color="neutral"
          :variant="view === 'list' ? 'solid' : 'outline'"
          role="radio"
          :aria-checked="view === 'list'"
          aria-label="List view"
          @click="view = 'list'"
        />
      </UFieldGroup>
    </div>

    <div v-if="error && !data" class="card">
      <ErrorState :message="friendlyError(error)" :retrying="pending" @retry="refresh()" />
    </div>

    <template v-else-if="!data">
      <div
        class="grid grid-cols-1 min-[480px]:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 2xl:grid-cols-5 gap-4"
      >
        <SkeletonCard v-for="i in 8" :key="i" variant="kpi" />
      </div>
    </template>

    <div v-else-if="!data.items.length && !search" class="card">
      <EmptyState
        icon="i-lucide-package-plus"
        title="No products in this catalog yet"
        :description="
          canManage || canImport
            ? 'Until the Amazon catalog is connected, add products by hand or import a CSV/XLSX catalog (ASIN, title, SKU, parent ASIN, marketplace, price…).'
            : 'Products appear here once the agency adds this client\'s catalog.'
        "
      >
        <div class="flex flex-wrap justify-center gap-2">
          <UButton
            v-if="canImport"
            :href="TEMPLATE"
            external
            download="product-catalog-template.csv"
            color="neutral"
            variant="ghost"
            size="sm"
            icon="i-lucide-download"
            label="Download template"
          />
          <UButton
            v-if="canImport"
            :to="importTo"
            color="neutral"
            variant="outline"
            size="sm"
            icon="i-lucide-file-up"
            label="Import products"
          />
          <UButton
            v-if="canManage"
            size="sm"
            icon="i-lucide-plus"
            label="Add product"
            @click="addOpen = true"
          />
        </div>
      </EmptyState>
    </div>

    <div v-else-if="!items.length" class="card">
      <EmptyState
        icon="i-lucide-package-search"
        title="No products match"
        description="Try another search term or stock filter."
      >
        <UButton
          color="neutral"
          variant="outline"
          size="sm"
          label="Clear search"
          @click="((searchInput = ''), (health = 'all'))"
        />
      </EmptyState>
    </div>

    <template v-else-if="view === 'grid'">
      <section
        data-present-section
        aria-label="Products"
        class="grid grid-cols-1 min-[480px]:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 2xl:grid-cols-5 gap-4"
        :class="pending ? 'opacity-70 transition-opacity' : ''"
      >
        <ProductTile
          v-for="p in pageItems"
          :key="p.asin"
          :product="p"
          :currency="currency"
          :to="linkTo(p.asin)"
        />
      </section>
      <div v-if="items.length > PAGE_SIZE" class="flex justify-center">
        <UPagination v-model:page="page" :items-per-page="PAGE_SIZE" :total="items.length" />
      </div>
    </template>

    <section v-else class="card" data-present-section aria-label="Products">
      <DataTable
        :rows="items"
        :columns="columns"
        row-key="asin"
        :currency="currency"
        :page-size="25"
        :loading="pending"
        export-name="products"
        storage-key="products-list"
        clickable
        @row-click="(p) => navigateTo(linkTo(p.asin))"
      >
        <template #cell-title="{ row }">
          <span class="flex items-center gap-3 min-w-0">
            <ProductImage
              :src="row.imageUrl"
              :category="row.category"
              :title="row.title"
              size="sm"
            />
            <span class="truncate max-w-sm font-medium text-highlighted" :title="row.title">{{
              row.title
            }}</span>
          </span>
        </template>
        <template #cell-asin="{ row }">
          <span class="font-mono text-xs text-muted">{{ row.asin }}</span>
        </template>
        <template #cell-rating="{ row }">
          <RatingStars :rating="row.rating" size="xs" />
        </template>
        <template #cell-bsr="{ row }">
          {{ row.bsr ? `#${formatNumber(row.bsr)}` : '—' }}
        </template>
        <template #cell-stockHealth="{ row }">
          <StatusChip :status="row.stockHealth" size="xs" />
        </template>
      </DataTable>
    </section>
  </div>
</template>
