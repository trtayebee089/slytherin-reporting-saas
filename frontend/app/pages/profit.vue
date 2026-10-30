<script setup lang="ts">
import type { ProfitAsinRow } from '~/types/api'
import type { DataColumn } from '~/utils/table'

useHead({ title: 'Profit' })

const filters = useFiltersStore()
const periodLabel = usePeriodLabel()
const compareLabel = useCompareLabel()
const { data, pending, error, refresh } = useProfit()

const currency = computed(() => data.value?.period.currency ?? 'USD')
const step = (key: string) => data.value?.waterfall.find((w) => w.key === key)?.value ?? 0
const isEmpty = computed(() => !!data.value && step('revenue') === 0)
const canFeed = useCan('feeder.cogs')
/** Units sold without any COGS (no cost in the Data Feeder and none reported by the source) */
const missingCogs = computed(() => data.value?.cogsCoverage?.missingUnits ?? 0)

/** Headline tiles: each cost bucket as a share of revenue */
const tiles = computed(() => {
  const revenue = step('revenue') || 1
  const fees = step('referral_fees') + step('fba_fees') + step('storage')
  return [
    {
      label: 'Revenue',
      value: formatMoney(step('revenue'), currency.value, 0),
      sub: 'Gross product sales',
    },
    {
      label: 'Contribution margin',
      value: formatMoney(step('contribution_margin'), currency.value, 0),
      sub: 'After fees, ads, refunds and COGS',
    },
    {
      label: 'Amazon fees',
      value: formatPercent(fees / revenue),
      sub: `${formatMoney(fees, currency.value, 0)} referral, FBA and storage`,
    },
    {
      label: 'Ad spend',
      value: formatPercent(step('ad_spend') / revenue),
      sub: `${formatMoney(step('ad_spend'), currency.value, 0)} of revenue`,
    },
    {
      label: 'COGS',
      value: formatPercent(step('cogs') / revenue),
      sub: `${formatMoney(step('cogs'), currency.value, 0)} landed cost`,
    },
  ]
})

const columns: DataColumn<ProfitAsinRow>[] = [
  { key: 'title', label: 'Product', format: 'text', width: 'min-w-72' },
  { key: 'units', label: 'Units', format: 'number' },
  { key: 'revenue', label: 'Revenue', format: 'money' },
  { key: 'referralFees', label: 'Referral', format: 'money', hidden: true },
  { key: 'fbaFees', label: 'FBA fees', format: 'money' },
  { key: 'storage', label: 'Storage', format: 'money', hidden: true },
  { key: 'adSpend', label: 'Ad spend', format: 'money' },
  { key: 'refunds', label: 'Refunds', format: 'money', hidden: true },
  { key: 'cogs', label: 'COGS', format: 'money' },
  { key: 'contributionMargin', label: 'Contribution', format: 'money' },
  { key: 'marginPct', label: 'Margin %', format: 'percent', width: 'min-w-28' },
  {
    key: 'marginPctChange',
    label: 'Δ Margin (pts)',
    format: 'number',
    help: 'Change in margin percentage points vs the comparison period',
    csv: (r) => r.marginPctChange,
  },
]

/** Heat colour for margin %: red below 5 %, amber to 15 %, then increasingly green */
function heat(m: number) {
  if (m < 0) return 'bg-error/25 text-(--metric-negative)'
  if (m < 0.05) return 'bg-error/15 text-(--metric-negative)'
  if (m < 0.15) return 'bg-warning/15 text-highlighted'
  if (m < 0.25) return 'bg-success/10 text-highlighted'
  if (m < 0.35) return 'bg-success/20 text-highlighted'
  return 'bg-success/30 text-highlighted'
}

const sort = ref('contributionMargin:desc')
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Profit" :subtitle="periodLabel" />

    <UAlert
      v-if="missingCogs"
      color="warning"
      variant="subtle"
      icon="i-lucide-triangle-alert"
      :title="`${formatNumber(missingCogs)} units sold have no cost of goods`"
      :description="`COGS for ${data!.cogsCoverage.missingAsins.length} products is missing and counted as 0, so margin is overstated: ${data!.cogsCoverage.missingAsins.slice(0, 5).join(', ')}${data!.cogsCoverage.missingAsins.length > 5 ? '…' : ''}`"
    >
      <template v-if="canFeed" #actions>
        <UButton
          size="xs"
          color="warning"
          variant="outline"
          label="Set costs"
          to="/data-feeder/cogs?status=unconfigured"
        />
      </template>
    </UAlert>

    <div v-if="error && !data" class="card">
      <ErrorState :message="friendlyError(error)" :retrying="pending" @retry="refresh()" />
    </div>

    <div v-else-if="isEmpty" class="card">
      <EmptyState
        icon="i-lucide-wallet"
        title="No revenue in this period"
        description="Try a different period or clear the product filter."
      />
    </div>

    <template v-else>
      <section
        data-present-section
        aria-label="Profit summary"
        class="grid grid-cols-1 min-[420px]:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-6 gap-4"
      >
        <template v-if="data">
          <KpiCard
            label="Margin %"
            :metric="data.marginPct"
            format="percent"
            :target="{ value: 0.22, kind: 'min', label: 'Target' }"
            help="Contribution margin ÷ revenue"
            :compare-label="compareLabel"
          />
          <div v-for="t in tiles" :key="t.label" class="card p-4 flex flex-col gap-1">
            <p class="text-sm text-muted">{{ t.label }}</p>
            <p class="text-2xl font-semibold text-highlighted num tracking-tight">{{ t.value }}</p>
            <p class="text-xs text-muted">{{ t.sub }}</p>
          </div>
        </template>
        <template v-else>
          <SkeletonCard v-for="i in 6" :key="i" variant="kpi" />
        </template>
      </section>

      <SectionCard
        title="Revenue to contribution margin"
        description="Where each sale goes: Amazon fees, advertising, refunds and cost of goods"
        :loading="pending"
        :error="error"
        :empty="!data?.waterfall.length"
        :skeleton-height="340"
        @retry="refresh()"
      >
        <WaterfallChart
          v-if="data"
          :steps="data.waterfall"
          :currency="currency"
          :height="340"
          summary="Waterfall from revenue through fees, ad spend, refunds and COGS to contribution margin"
        />
      </SectionCard>

      <SectionCard
        title="P&L by ASIN"
        description="Margin % is shaded from red (under 5%) to green (over 35%)"
        flush
        skeleton="table"
        :loading="pending"
        :error="error"
        :empty="!data?.rows.length"
        @retry="refresh()"
      >
        <DataTable
          v-model:sort="sort"
          :rows="data?.rows"
          :columns="columns"
          row-key="asin"
          :currency="currency"
          :page-size="20"
          export-name="profit-by-asin"
          storage-key="profit"
        >
          <template #cell-title="{ row }">
            <NuxtLink
              :to="{ path: `/products/${row.asin}`, query: filters.urlQuery }"
              class="flex flex-col min-w-0 hover:text-primary"
            >
              <span class="truncate max-w-md font-medium text-highlighted" :title="row.title">{{
                row.title
              }}</span>
              <span class="font-mono text-xs text-muted">{{ row.asin }}</span>
            </NuxtLink>
          </template>
          <template #cell-contributionMargin="{ row }">
            <span :class="row.contributionMargin < 0 ? 'text-(--metric-negative) font-medium' : ''">
              {{ formatMoney(row.contributionMargin, currency, 0) }}
            </span>
          </template>
          <template #cell-marginPct="{ row }">
            <span
              class="inline-block min-w-16 rounded px-2 py-0.5 text-right font-medium"
              :class="heat(row.marginPct)"
            >
              {{ formatPercent(row.marginPct) }}
            </span>
          </template>
          <template #cell-marginPctChange="{ row }">
            <span
              v-if="row.marginPctChange !== null"
              class="inline-flex items-center gap-0.5"
              :class="
                row.marginPctChange >= 0 ? 'text-(--metric-positive)' : 'text-(--metric-negative)'
              "
            >
              <UIcon
                :name="
                  row.marginPctChange >= 0 ? 'i-lucide-arrow-up-right' : 'i-lucide-arrow-down-right'
                "
                class="size-3.5"
              />
              {{ (Math.abs(row.marginPctChange) * 100).toFixed(1) }} pts
            </span>
            <span v-else class="text-dimmed">—</span>
          </template>
        </DataTable>
      </SectionCard>
    </template>
  </div>
</template>
