<script setup lang="ts">
/**
 * One row per marketplace in its own currency (plus USD when all are shown).
 * Clicking a row drills into that marketplace via the global filter.
 */
import type { MarketplaceBreakdownRow } from '~/types/api'
import { MARKETPLACES } from '~/config/app'
import type { DataColumn } from '~/utils/table'

const props = defineProps<{ rows: MarketplaceBreakdownRow[]; tacosTarget: number }>()
const filters = useFiltersStore()

const showUsd = computed(() => props.rows.length > 1)

const columns = computed<DataColumn<MarketplaceBreakdownRow>[]>(() => [
  {
    key: 'marketplace',
    label: 'Marketplace',
    format: 'text',
    width: 'min-w-44',
    csv: (r) => r.marketplace,
  },
  { key: 'sales', label: 'Sales (local)', format: 'money', csv: (r) => r.sales },
  ...(showUsd.value
    ? [{ key: 'salesUsd' as const, label: 'Sales (USD)', format: 'money' as const }]
    : []),
  { key: 'salesChange', label: 'Δ Sales', format: 'delta' },
  { key: 'units', label: 'Units', format: 'number' },
  { key: 'unitsChange', label: 'Δ Units', format: 'delta' },
  {
    key: 'tacos',
    label: 'TACoS',
    format: 'percent',
    help: `Ad spend ÷ sales. Ceiling ${formatPercent(props.tacosTarget)}.`,
  },
  {
    key: 'margin',
    label: 'Margin',
    format: 'percent',
    help: 'Contribution margin after fees, ads, refunds and COGS.',
  },
])

const nameOf = (code: string) => MARKETPLACES.find((m) => m.code === code)?.name ?? code
</script>

<template>
  <DataTable
    :rows="rows"
    :columns="columns"
    row-key="marketplace"
    sort="salesUsd:desc"
    :page-size="10"
    export-name="marketplace-breakdown"
    :clickable="rows.length > 1"
    @row-click="(r) => filters.setMarketplace(r.marketplace)"
  >
    <template #cell-marketplace="{ row }">
      <span class="flex items-center gap-2">
        <MarketplaceFlag :code="row.marketplace" size="md" />
        <span class="font-medium text-highlighted">{{ row.marketplace }}</span>
        <span class="text-xs text-muted hidden md:inline">{{ nameOf(row.marketplace) }}</span>
      </span>
    </template>
    <template #cell-sales="{ row }">
      {{ formatMoney(row.sales, row.currency, 0) }}
    </template>
    <template #cell-tacos="{ row }">
      <span
        class="inline-flex items-center gap-1"
        :class="row.tacos > tacosTarget ? 'text-(--metric-negative) font-medium' : ''"
      >
        <UIcon v-if="row.tacos > tacosTarget" name="i-lucide-circle-alert" class="size-3.5" />
        <span v-if="row.tacos > tacosTarget" class="sr-only">Above ceiling:</span>
        {{ formatPercent(row.tacos) }}
      </span>
    </template>
  </DataTable>
</template>
