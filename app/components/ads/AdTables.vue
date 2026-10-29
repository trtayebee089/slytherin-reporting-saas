<script setup lang="ts">
/**
 * Campaigns → Ad groups → Targets → Search terms. Server-side sorting, paging and filters
 * (status, type, min spend, search). Clicking a campaign drills into its ad groups.
 */
import { refDebounced } from '@vueuse/core'
import type { AdStatus, AdType, MarketplaceCode } from '~/types/api'
import { currencyFor } from '~/config/app'
import type { AdLevel } from '~/composables/useAdvertising'
import type { DataColumn } from '~/utils/table'

type Row = Record<string, unknown>

const filters = useFiltersStore()
const currency = computed(() => currencyFor(filters.marketplace))

const LEVELS: Array<{ value: AdLevel; label: string; icon: string }> = [
  { value: 'campaigns', label: 'Campaigns', icon: 'i-lucide-folder-kanban' },
  { value: 'ad-groups', label: 'Ad groups', icon: 'i-lucide-layers' },
  { value: 'targets', label: 'Targets', icon: 'i-lucide-crosshair' },
  { value: 'search-terms', label: 'Search terms', icon: 'i-lucide-search' },
]

const level = ref<AdLevel>('campaigns')
const sort = ref('spend:desc')
const page = ref(1)
const type = ref<AdType | 'all'>('all')
const status = ref<AdStatus | 'all'>('all')
const minSpend = ref<number | undefined>(undefined)
const searchInput = ref('')
const search = refDebounced(searchInput, 300)
const campaign = ref<{ id: string; name: string } | null>(null)

// Any filter change starts again from page 1
watch(
  [level, type, status, minSpend, search, campaign, () => filters.apiQuery],
  () => (page.value = 1),
)
watch(level, () => (sort.value = 'spend:desc'))

const params = computed(() => ({
  sort: sort.value,
  page: page.value,
  pageSize: 25,
  type: type.value,
  status: level.value === 'search-terms' ? undefined : status.value,
  minSpend: minSpend.value || undefined,
  search: search.value || undefined,
  campaignId: level.value === 'campaigns' ? undefined : campaign.value?.id,
}))

const { data, pending, error, refresh } = useAdTable(level, params)

const PERF: DataColumn<Row>[] = [
  { key: 'spend', label: 'Spend', format: 'money' },
  { key: 'sales', label: 'Sales', format: 'money' },
  { key: 'acos', label: 'ACoS', format: 'percent', help: 'Ad spend ÷ ad sales. Lower is better.' },
  { key: 'roas', label: 'ROAS', format: 'decimal' },
  { key: 'impressions', label: 'Impr.', format: 'number', hidden: true },
  { key: 'clicks', label: 'Clicks', format: 'number' },
  { key: 'ctr', label: 'CTR', format: 'percent', decimals: 2, hidden: true },
  { key: 'cpc', label: 'CPC', format: 'money', decimals: 2 },
  { key: 'orders', label: 'Orders', format: 'number', hidden: true },
  { key: 'conversionRate', label: 'CVR', format: 'percent', hidden: true },
  { key: 'spendChange', label: 'Δ Spend', format: 'delta', hidden: true },
  { key: 'salesChange', label: 'Δ Sales', format: 'delta' },
]

const COLUMNS: Record<AdLevel, DataColumn<Row>[]> = {
  campaigns: [
    { key: 'name', label: 'Campaign', format: 'text', width: 'min-w-64' },
    { key: 'type', label: 'Type', format: 'text' },
    { key: 'status', label: 'Status', format: 'text' },
    { key: 'marketplace', label: 'MP', format: 'text' },
    { key: 'dailyBudget', label: 'Daily budget', format: 'money', hidden: true },
    ...PERF,
  ],
  'ad-groups': [
    { key: 'name', label: 'Ad group', format: 'text', width: 'min-w-56' },
    { key: 'campaignName', label: 'Campaign', format: 'text', width: 'min-w-48' },
    { key: 'type', label: 'Type', format: 'text' },
    { key: 'status', label: 'Status', format: 'text' },
    { key: 'defaultBid', label: 'Default bid', format: 'money', decimals: 2, hidden: true },
    ...PERF,
  ],
  targets: [
    { key: 'text', label: 'Target', format: 'text', width: 'min-w-56' },
    { key: 'matchType', label: 'Match', format: 'text' },
    { key: 'campaignName', label: 'Campaign', format: 'text', width: 'min-w-48', hidden: true },
    { key: 'status', label: 'Status', format: 'text' },
    { key: 'bid', label: 'Bid', format: 'money', decimals: 2 },
    ...PERF,
  ],
  'search-terms': [
    { key: 'searchTerm', label: 'Search term', format: 'text', width: 'min-w-56' },
    { key: 'targetText', label: 'Matched target', format: 'text', width: 'min-w-44' },
    { key: 'campaignName', label: 'Campaign', format: 'text', width: 'min-w-48', hidden: true },
    { key: 'type', label: 'Type', format: 'text' },
    ...PERF,
  ],
}

const TYPES = [
  { value: 'all', label: 'All types' },
  { value: 'SP', label: 'Sponsored Products' },
  { value: 'SB', label: 'Sponsored Brands' },
  { value: 'SD', label: 'Sponsored Display' },
]
const STATUSES = [
  { value: 'all', label: 'Any status' },
  { value: 'enabled', label: 'Enabled' },
  { value: 'paused', label: 'Paused' },
  { value: 'archived', label: 'Archived' },
]

function onRow(row: Row) {
  if (level.value !== 'campaigns') return
  campaign.value = { id: String(row.id), name: String(row.name) }
  level.value = 'ad-groups'
}

const noSales = (row: Row) => Number(row.spend) > 0 && Number(row.sales) === 0
</script>

<template>
  <div class="flex flex-col">
    <div class="px-4 pt-1 border-b border-default">
      <UTabs
        v-model="level"
        :items="LEVELS"
        :content="false"
        variant="link"
        size="sm"
        class="-mb-px"
      />
    </div>

    <div class="flex flex-wrap items-center gap-2 px-4 py-2.5 border-b border-default">
      <UInput
        v-model="searchInput"
        icon="i-lucide-search"
        size="sm"
        placeholder="Search…"
        class="w-full sm:w-56"
        aria-label="Search this table"
      />
      <USelect
        v-model="type"
        :items="TYPES"
        value-key="value"
        size="sm"
        class="w-44"
        aria-label="Ad type"
      />
      <USelect
        v-if="level !== 'search-terms'"
        v-model="status"
        :items="STATUSES"
        value-key="value"
        size="sm"
        class="w-36"
        aria-label="Status"
      />
      <UInput
        v-model.number="minSpend"
        type="number"
        min="0"
        size="sm"
        placeholder="Min spend"
        class="w-32"
        aria-label="Minimum spend"
      >
        <template #leading><span class="text-xs text-dimmed">≥</span></template>
      </UInput>
      <UBadge
        v-if="campaign && level !== 'campaigns'"
        color="primary"
        variant="subtle"
        class="gap-1 max-w-full"
      >
        <UIcon name="i-lucide-folder-kanban" class="size-3.5 shrink-0" />
        <span class="truncate">{{ campaign.name }}</span>
        <UButton
          size="xs"
          variant="link"
          color="primary"
          icon="i-lucide-x"
          class="p-0"
          aria-label="Clear campaign filter"
          @click="campaign = null"
        />
      </UBadge>
    </div>

    <ErrorState
      v-if="error && !data"
      compact
      :message="friendlyError(error)"
      :retrying="pending"
      @retry="refresh()"
    />
    <SkeletonCard v-else-if="!data" variant="table" :framed="false" class="p-4" />
    <DataTable
      v-else
      :key="level"
      v-model:sort="sort"
      v-model:page="page"
      manual
      :total="data.total"
      :page-size="25"
      :rows="data.items as unknown as Row[]"
      :columns="COLUMNS[level]"
      row-key="id"
      :currency="currency"
      :loading="pending"
      :export-name="`ads-${level}`"
      :storage-key="`ads-${level}`"
      :clickable="level === 'campaigns'"
      empty-text="Nothing matches these filters."
      @row-click="onRow"
    >
      <template #cell-type="{ value }">
        <UBadge :label="String(value)" size="sm" variant="outline" color="neutral" />
      </template>
      <template #cell-status="{ value }">
        <StatusChip :status="String(value)" size="xs" />
      </template>
      <template #cell-marketplace="{ value }">
        <span class="inline-flex items-center gap-1.5"
          ><MarketplaceFlag :code="value as MarketplaceCode" />{{ value }}</span
        >
      </template>
      <template #cell-matchType="{ value }">
        <span class="text-xs text-muted capitalize">{{ value }}</span>
      </template>
      <template #cell-sales="{ row }">
        <span :class="noSales(row) ? 'text-(--metric-negative) font-medium' : ''">
          {{ formatMoney(Number(row.sales), currency, 0) }}
          <span v-if="noSales(row)" class="sr-only">(no sales)</span>
        </span>
      </template>
      <template #cell-acos="{ row }">
        <span :class="Number(row.acos) > 0.4 ? 'text-(--metric-negative)' : ''">
          {{ Number(row.sales) ? formatPercent(Number(row.acos)) : '—' }}
        </span>
      </template>
    </DataTable>
  </div>
</template>
