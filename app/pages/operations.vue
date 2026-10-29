<script setup lang="ts">
import type { InboundShipment, InventoryRow, StockHealth } from '~/types/api'
import type { DataColumn } from '~/utils/table'

useHead({ title: 'Inventory & Operations' })

const filters = useFiltersStore()
const { data, pending, error, refresh } = useInventory()

const subtitle = computed(() =>
  data.value
    ? `Snapshot as of ${formatDate(data.value.asOf)} · the period filter does not apply to stock levels`
    : 'Current stock snapshot',
)

/* Status chips double as a filter */
const STATUS_ORDER: StockHealth[] = ['critical', 'out_of_stock', 'low', 'healthy', 'overstock']
const statusFilter = ref<StockHealth | null>(null)
watch(
  () => filters.apiQuery,
  () => (statusFilter.value = null),
)

const rows = computed(() =>
  (data.value?.rows ?? []).filter((r) => !statusFilter.value || r.status === statusFilter.value),
)

const columns: DataColumn<InventoryRow>[] = [
  { key: 'title', label: 'Product', format: 'text', width: 'min-w-72' },
  { key: 'marketplace', label: 'MP', format: 'text' },
  { key: 'available', label: 'Available', format: 'number' },
  { key: 'inbound', label: 'Inbound', format: 'number' },
  { key: 'reserved', label: 'Reserved', format: 'number', hidden: true },
  {
    key: 'velocity',
    label: 'Units/day',
    format: 'decimal',
    decimals: 1,
    help: 'Average over the last 30 days',
  },
  { key: 'daysOfCover', label: 'Days of cover', format: 'number', width: 'min-w-36' },
  { key: 'projectedStockout', label: 'Stockout', format: 'date' },
  {
    key: 'suggestedRestock',
    label: 'Restock qty',
    format: 'number',
    help: '60 days of cover + 30-day lead time, minus stock and inbound, in case packs of 12',
  },
  { key: 'status', label: 'Status', format: 'text' },
]

const shipmentColumns: DataColumn<InboundShipment>[] = [
  { key: 'name', label: 'Shipment', format: 'text', width: 'min-w-56' },
  { key: 'id', label: 'ID', format: 'text' },
  { key: 'marketplace', label: 'MP', format: 'text' },
  { key: 'status', label: 'Status', format: 'text' },
  { key: 'units', label: 'Units', format: 'number' },
  { key: 'skus', label: 'SKUs', format: 'number' },
  { key: 'destination', label: 'FC', format: 'text' },
  { key: 'eta', label: 'ETA', format: 'date' },
]

const coverTone = (d: number | null) =>
  d === null
    ? 'bg-(--metric-neutral)'
    : d < 14
      ? 'bg-(--metric-negative)'
      : d < 30
        ? 'bg-(--metric-warning)'
        : d > 120
          ? 'bg-info'
          : 'bg-(--metric-positive)'
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Inventory & Operations" :subtitle="subtitle" />

    <div v-if="error && !data" class="card">
      <ErrorState :message="friendlyError(error)" :retrying="pending" @retry="refresh()" />
    </div>

    <template v-else>
      <!-- Stock health summary (click to filter the table) -->
      <section
        data-present-section
        aria-label="Stock health"
        class="grid grid-cols-2 sm:grid-cols-3 xl:grid-cols-5 gap-3"
      >
        <template v-if="data">
          <button
            v-for="s in STATUS_ORDER"
            :key="s"
            type="button"
            class="card p-4 text-left transition-shadow hover:ring-1 hover:ring-primary/30 aria-pressed:ring-2 aria-pressed:ring-primary"
            :aria-pressed="statusFilter === s"
            @click="statusFilter = statusFilter === s ? null : s"
          >
            <StatusChip :status="s" size="xs" />
            <p class="mt-2 text-2xl font-semibold text-highlighted num">{{ data.summary[s] }}</p>
            <p class="text-xs text-muted">ASIN × marketplace</p>
          </button>
        </template>
        <template v-else>
          <SkeletonCard v-for="i in 5" :key="i" variant="text" :rows="2" />
        </template>
      </section>

      <SectionCard
        title="Stock by ASIN"
        :description="
          statusFilter
            ? `Showing ${statusFilter.replace('_', ' ')} only · sorted by days of cover`
            : 'Sorted by days of cover, lowest first'
        "
        flush
        skeleton="table"
        :loading="pending"
        :error="error"
        :empty="!rows.length"
        empty-title="No products with this status"
        @retry="refresh()"
      >
        <template v-if="statusFilter" #actions>
          <UButton
            size="xs"
            color="neutral"
            variant="ghost"
            icon="i-lucide-x"
            label="Clear filter"
            @click="statusFilter = null"
          />
        </template>
        <DataTable
          :rows="rows"
          :columns="columns"
          :row-key="(r: InventoryRow) => `${r.asin}|${r.marketplace}`"
          :page-size="20"
          export-name="inventory"
          storage-key="inventory"
          sort="daysOfCover:asc"
        >
          <template #cell-title="{ row }">
            <NuxtLink
              :to="{ path: `/products/${row.asin}`, query: filters.urlQuery }"
              class="flex flex-col min-w-0 hover:text-primary"
            >
              <span class="truncate max-w-md font-medium text-highlighted" :title="row.title">{{
                row.title
              }}</span>
              <span class="font-mono text-xs text-muted">{{ row.asin }} · {{ row.sku }}</span>
            </NuxtLink>
          </template>
          <template #cell-marketplace="{ row }">
            <span class="inline-flex items-center gap-1.5"
              ><MarketplaceFlag :code="row.marketplace" />{{ row.marketplace }}</span
            >
          </template>
          <template #cell-daysOfCover="{ row }">
            <span class="flex items-center justify-end gap-2">
              <span class="h-1.5 w-16 rounded-full bg-elevated overflow-hidden" aria-hidden="true">
                <span
                  class="block h-full rounded-full"
                  :class="coverTone(row.daysOfCover)"
                  :style="{ width: `${Math.min(100, ((row.daysOfCover ?? 0) / 120) * 100)}%` }"
                />
              </span>
              <span class="w-10 text-right">{{
                row.daysOfCover === null ? '—' : Math.round(row.daysOfCover)
              }}</span>
            </span>
          </template>
          <template #cell-suggestedRestock="{ row }">
            <span :class="row.suggestedRestock ? 'font-medium text-highlighted' : 'text-dimmed'">
              {{ row.suggestedRestock ? formatNumber(row.suggestedRestock) : '—' }}
            </span>
          </template>
          <template #cell-status="{ row }">
            <StatusChip :status="row.status" size="xs" />
          </template>
        </DataTable>
      </SectionCard>

      <SectionCard
        title="FBA capacity"
        description="Storage used vs limit (cubic feet), with upcoming monthly limits"
        :loading="pending"
        :error="error"
        :empty="!data?.capacity.length"
        skeleton="kpi"
        @retry="refresh()"
      >
        <div class="grid grid-cols-1 min-[480px]:grid-cols-2 xl:grid-cols-4 gap-6">
          <CapacityCard v-for="c in data?.capacity ?? []" :key="c.marketplace" :capacity="c" />
        </div>
      </SectionCard>

      <div class="grid grid-cols-1 xl:grid-cols-5 gap-6">
        <SectionCard
          title="Inbound shipments"
          description="Open FBA shipments, soonest ETA first"
          class="xl:col-span-3"
          flush
          skeleton="table"
          :loading="pending"
          :error="error"
          :empty="!data?.shipments.length"
          empty-title="No inbound shipments"
          @retry="refresh()"
        >
          <DataTable
            :rows="data?.shipments"
            :columns="shipmentColumns"
            row-key="id"
            :toolbar="false"
            :page-size="10"
            export-name="shipments"
          >
            <template #cell-id="{ row }">
              <span class="font-mono text-xs text-muted">{{ row.id }}</span>
            </template>
            <template #cell-marketplace="{ row }">
              <span class="inline-flex items-center gap-1.5"
                ><MarketplaceFlag :code="row.marketplace" />{{ row.marketplace }}</span
              >
            </template>
            <template #cell-status="{ row }">
              <StatusChip :status="row.status" size="xs" />
            </template>
          </DataTable>
        </SectionCard>

        <section
          class="xl:col-span-2 flex flex-col gap-3"
          aria-label="Account health"
          data-present-section
        >
          <h2 class="text-sm font-semibold text-highlighted">Account health</h2>
          <div v-if="data" class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <AccountHealthTile v-for="h in data.accountHealth" :key="h.marketplace" :health="h" />
          </div>
          <SkeletonCard v-else variant="list" :rows="3" />
        </section>
      </div>
    </template>
  </div>
</template>
