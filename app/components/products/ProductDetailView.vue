<script setup lang="ts">
/** Product page body once the detail payload has loaded (the page owns loading/error states). */
import type { InventoryRow, ProductDetailResponse, ProductNote } from '~/types/api'
import type { DataColumn } from '~/utils/table'

const props = defineProps<{ detail: ProductDetailResponse }>()

const filters = useFiltersStore()
const toast = useToast()
const periodLabel = usePeriodLabel()
const compareLabel = useCompareLabel()

const p = computed(() => props.detail.product)
const asin = computed(() => p.value.asin)
const currency = computed(() => props.detail.period.currency)

/* Charts */
const days = computed(() => props.detail.daily)
const salesSeries = computed(() => [
  {
    name: 'Sales',
    role: 'current' as const,
    kind: 'area' as const,
    data: days.value.map((d) => d.sales),
  },
  { name: 'Sessions', data: days.value.map((d) => d.sessions), yAxis: 1 as const },
])
const adBars = computed(() => [
  { name: 'Ad spend', stack: 'spend', data: days.value.map((d) => d.adSpend) },
  { name: 'Ad sales', stack: 'sales', data: days.value.map((d) => d.adSales) },
])
const adLines = computed(() => [{ name: 'TACoS', data: days.value.map((d) => d.tacos) }])

const reviews = computed(() => props.detail.reviewsTrend)
const reviewSeries = computed(() => [
  { name: 'New reviews', kind: 'bar' as const, data: reviews.value.map((r) => r.newReviews) },
  {
    name: 'Average rating',
    data: reviews.value.map((r) => r.rating),
    yAxis: 1 as const,
    role: 'lastYear' as const,
  },
])

/* Inventory table */
const invColumns: DataColumn<InventoryRow>[] = [
  { key: 'marketplace', label: 'Marketplace', format: 'text' },
  { key: 'available', label: 'Available', format: 'number' },
  { key: 'inbound', label: 'Inbound', format: 'number' },
  { key: 'reserved', label: 'Reserved', format: 'number' },
  { key: 'velocity', label: 'Units/day', format: 'decimal', decimals: 1 },
  { key: 'daysOfCover', label: 'Days cover', format: 'number' },
  { key: 'projectedStockout', label: 'Stockout', format: 'date' },
  { key: 'suggestedRestock', label: 'Restock', format: 'number' },
  { key: 'status', label: 'Status', format: 'text' },
]

/* Notes */
const { addNote } = useProductNoteActions()
const noteDraft = ref('')
const savingNote = ref(false)
const localNotes = ref<ProductNote[]>([])
watch(
  () => props.detail,
  () => (localNotes.value = []),
)
const notes = computed(() => [...localNotes.value, ...props.detail.notes])

async function saveNote() {
  const body = noteDraft.value.trim()
  if (!body) return
  savingNote.value = true
  try {
    localNotes.value = [await addNote(asin.value, body), ...localNotes.value]
    noteDraft.value = ''
  } catch (e) {
    toast.add({
      title: 'Note not saved',
      description: friendlyError(e),
      color: 'error',
      icon: 'i-lucide-circle-x',
    })
  } finally {
    savingNote.value = false
  }
}
</script>

<template>
  <div class="contents">
    <!-- Header -->
    <header class="card p-4 sm:p-5 flex flex-col sm:flex-row gap-5" data-present-section>
      <ProductImage :src="p.imageUrl" :category="p.category" :title="p.title" size="lg" />
      <div class="flex flex-col gap-3 min-w-0 flex-1">
        <div>
          <h1 class="text-xl font-semibold text-highlighted tracking-tight">{{ p.title }}</h1>
          <p class="mt-0.5 text-sm text-muted">{{ periodLabel }}</p>
        </div>
        <div class="flex flex-wrap items-center gap-x-4 gap-y-2 text-sm">
          <span class="text-lg font-semibold text-highlighted num">{{
            formatMoney(p.price, currency, 2)
          }}</span>
          <RatingStars :rating="p.rating" :count="p.reviewCount" />
          <StatusChip :status="p.stockHealth" size="sm" />
          <span v-if="p.bsr" class="text-muted num"
            >BSR #{{ formatNumber(p.bsr) }} in {{ p.bsrCategory }}</span
          >
        </div>
        <dl class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-x-6 gap-y-2 text-sm">
          <div>
            <dt class="text-xs text-muted">ASIN</dt>
            <dd class="font-mono">{{ p.asin }}</dd>
          </div>
          <div>
            <dt class="text-xs text-muted">Parent</dt>
            <dd class="font-mono">{{ p.parentAsin ?? '—' }}</dd>
          </div>
          <div>
            <dt class="text-xs text-muted">SKU</dt>
            <dd class="font-mono">{{ p.sku ?? '—' }}</dd>
          </div>
          <div>
            <dt class="text-xs text-muted">Brand</dt>
            <dd>{{ p.brand }}</dd>
          </div>
          <div>
            <dt class="text-xs text-muted">Launched</dt>
            <dd>{{ formatDate(p.launchDate) }}</dd>
          </div>
          <div>
            <dt class="text-xs text-muted">Listing</dt>
            <dd>{{ p.imageCount }} images · {{ p.hasAplus ? 'A+ content' : 'No A+' }}</dd>
          </div>
        </dl>
        <div v-if="p.variations.length > 1" class="flex flex-wrap items-center gap-1.5">
          <span class="text-xs text-muted me-1">Variations</span>
          <UButton
            v-for="v in p.variations"
            :key="v.asin"
            :to="{ path: `/products/${v.asin}`, query: filters.urlQuery }"
            size="xs"
            :color="v.asin === p.asin ? 'primary' : 'neutral'"
            :variant="v.asin === p.asin ? 'soft' : 'outline'"
            :label="v.title"
            :aria-current="v.asin === p.asin ? 'page' : undefined"
          />
        </div>
      </div>
      <div class="flex sm:flex-col gap-2 shrink-0">
        <UButton
          color="neutral"
          variant="outline"
          size="sm"
          icon="i-lucide-filter"
          label="Filter dashboard"
          @click="filters.setAsins([asin])"
        />
        <UButton
          :to="`https://www.amazon.com/dp/${p.asin}`"
          target="_blank"
          rel="noopener"
          color="neutral"
          variant="ghost"
          size="sm"
          icon="i-lucide-external-link"
          label="View on Amazon"
        />
      </div>
    </header>

    <!-- KPIs -->
    <section
      aria-label="Product metrics"
      data-present-section
      class="grid grid-cols-1 min-[420px]:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-6 gap-4"
    >
      <KpiCard
        label="Sales"
        :metric="detail.kpis.sales"
        format="money"
        :currency="currency"
        :compare-label="compareLabel"
      />
      <KpiCard label="Units" :metric="detail.kpis.units" :compare-label="compareLabel" />
      <KpiCard label="Sessions" :metric="detail.kpis.sessions" :compare-label="compareLabel" />
      <KpiCard
        label="Conversion"
        :metric="detail.kpis.conversionRate"
        format="percent"
        :compare-label="compareLabel"
      />
      <KpiCard
        label="Ad spend"
        :metric="detail.kpis.adSpend"
        format="money"
        :currency="currency"
        invert
        :compare-label="compareLabel"
      />
      <KpiCard
        label="TACoS"
        :metric="detail.kpis.tacos"
        format="percent"
        invert
        :target="{ value: 0.165, kind: 'max' }"
        :compare-label="compareLabel"
      />
    </section>

    <div class="grid grid-cols-1 xl:grid-cols-2 gap-6">
      <SectionCard title="Sales & traffic" description="Daily sales (left) and sessions (right)">
        <TrendChart
          :categories="days.map((d) => d.date)"
          :series="salesSeries"
          format="money"
          right-format="number"
          :currency="currency"
          summary="Daily sales and sessions for this product"
        />
      </SectionCard>
      <SectionCard title="Advertising" description="Ad spend and ad sales (bars), TACoS (line)">
        <ComboChart
          :categories="days.map((d) => d.date)"
          :bars="adBars"
          :lines="adLines"
          line-format="percent"
          :currency="currency"
          summary="Daily ad spend and ad sales with TACoS for this product"
        />
      </SectionCard>
    </div>

    <SectionCard
      title="Inventory"
      description="Snapshot as of the last data day"
      flush
      :empty="!detail.inventory.length"
      empty-title="Not stocked in this marketplace"
    >
      <DataTable
        :rows="detail.inventory"
        :columns="invColumns"
        row-key="marketplace"
        :toolbar="false"
        export-name="inventory"
      >
        <template #cell-marketplace="{ row }">
          <span class="inline-flex items-center gap-1.5"
            ><MarketplaceFlag :code="row.marketplace" />{{ row.marketplace }}</span
          >
        </template>
        <template #cell-daysOfCover="{ row }">
          {{ row.daysOfCover === null ? '—' : Math.round(row.daysOfCover) }}
        </template>
        <template #cell-status="{ row }">
          <StatusChip :status="row.status" size="xs" />
        </template>
      </DataTable>
    </SectionCard>

    <div class="grid grid-cols-1 xl:grid-cols-3 gap-6">
      <SectionCard
        title="Reviews"
        description="New reviews per month and average rating (right)"
        class="xl:col-span-2"
      >
        <TrendChart
          :categories="reviews.map((r) => `${r.month}-01`)"
          :series="reviewSeries"
          format="number"
          right-format="decimal"
          monthly
          :height="260"
          summary="New reviews per month and average star rating"
        />
      </SectionCard>

      <SectionCard
        title="Listing issues"
        :description="
          detail.listingIssues.length ? `${detail.listingIssues.length} open` : 'Nothing to fix'
        "
        :empty="!detail.listingIssues.length"
        empty-icon="i-lucide-badge-check"
        empty-title="Listing looks healthy"
        empty-description="No suppressions, missing content or compliance flags."
      >
        <ul class="flex flex-col gap-3">
          <li v-for="i in detail.listingIssues" :key="i.id" class="flex gap-3">
            <SeverityDot :severity="i.severity" class="mt-1.5" />
            <div class="min-w-0">
              <p class="text-sm font-medium text-highlighted">{{ i.title }}</p>
              <p class="text-xs text-muted">{{ i.detail }}</p>
              <p class="text-xs text-dimmed mt-0.5">
                Detected {{ formatDate(i.detectedAt, 'MMM D') }}
              </p>
            </div>
          </li>
        </ul>
      </SectionCard>
    </div>

    <SectionCard title="Notes" description="Team notes on this product">
      <form class="flex flex-col sm:flex-row gap-2 mb-4" @submit.prevent="saveNote">
        <UTextarea
          v-model="noteDraft"
          :rows="1"
          autoresize
          placeholder="Add a note for the team…"
          class="flex-1"
          aria-label="New note"
        />
        <UButton
          type="submit"
          icon="i-lucide-plus"
          label="Add note"
          :loading="savingNote"
          :disabled="!noteDraft.trim()"
          class="self-start"
        />
      </form>
      <ul class="flex flex-col divide-y divide-default">
        <li v-for="n in notes" :key="n.id" class="py-3 first:pt-0">
          <p class="text-sm text-default whitespace-pre-line">{{ n.body }}</p>
          <p class="mt-1 text-xs text-muted">{{ n.author }} · {{ formatRelative(n.createdAt) }}</p>
        </li>
      </ul>
    </SectionCard>
  </div>
</template>
