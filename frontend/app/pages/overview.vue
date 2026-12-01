<script setup lang="ts">
import type { MarketplaceCode } from '~/config/app'

useHead({ title: 'Overview' })

/** "Needs attention" and "Ready for Thursday" are hidden for now (client request, 12 Nov 2026) */
const SHOW_ATTENTION_CARDS = false

const filters = useFiltersStore()
const ui = useUiStore()
const periodLabel = usePeriodLabel()
/** 10-day report period picked in the report (any day in it); null = the upcoming period */
const tenDay = ref<string | null>(null)
watch(
  () => [filters.client, filters.marketplace],
  () => (tenDay.value = null),
)
const { data, pending, error, refresh } = useOverview(tenDay)

// 10-day report: period picker, active parent list, Sellerboard import
const tenDayOptions = computed(() =>
  (data.value?.tenDay?.options ?? []).map((r, i) => ({
    value: r.from,
    label: `${formatPeriod(r.from, r.to)}${i === 0 ? ' (upcoming)' : ''}`,
  })),
)
const tenDayValue = computed(() => data.value?.tenDay?.ranges.current.from ?? '')
const tenDayDescription = computed(() => {
  const n = data.value?.tenDay?.activeParents ?? 0
  return `Previous 10 days · prediction · actual 10 days · same period last year. WoW and YoY use the prediction until the actual period is complete. ${
    n ? `Active parents only (${n}).` : 'All products (no active parent list).'
  }`
})
const { data: parents, refresh: refreshParents } = useReportParents()
const parentsOpen = ref(false)
const importOpen = ref(false)
const canImport = useCan('feeder.import')
const canEditParents = useCan('feeder.products')
const activeParentsLabel = computed(() => {
  const n = parents.value?.items.length ?? 0
  return n ? `Active parents (${n})` : 'Active parents'
})
function onParentsChanged() {
  refreshParents()
  refresh()
}
const clientMarketplaces = computed(() => ui.activeClient.marketplaces as MarketplaceCode[])
const defaultMarketplace = computed<MarketplaceCode>(() =>
  filters.marketplace !== 'ALL'
    ? (filters.marketplace as MarketplaceCode)
    : ((clientMarketplaces.value.includes('US' as MarketplaceCode)
        ? 'US'
        : clientMarketplaces.value[0]) as MarketplaceCode),
)
/** The scorecard's Shopify block only: the Amazon blocks are replaced by the 10-day report */
const shopifyScorecard = computed(() => {
  const s = data.value?.scorecard
  const blocks = s?.blocks.filter((b) => b.channel === 'shopify') ?? []
  return s && blocks.length ? { ...s, blocks } : null
})

const currency = computed(() => data.value?.period.currency ?? 'USD')
const kpis = computed(() => data.value?.kpis)

const compareLabel = useCompareLabel()
const canAsk = useCan('ask.view')

/** No sales and no units: e.g. a product filter before its launch date */
const isEmpty = computed(
  () => !!data.value && data.value.kpis.sales.value === 0 && data.value.kpis.units.value === 0,
)
const firstLoad = computed(() => pending.value && !data.value)

const totalsLine = computed(() => {
  const k = kpis.value
  if (!k) return ''
  return [
    `${formatMoney(k.sales.value, currency.value, 0)} sales`,
    `${formatNumber(k.units.value)} units`,
    `TACoS ${formatPercent(k.tacos.value)}`,
    `margin ${formatPercent(k.sales.value ? k.contributionMargin.value / k.sales.value : null)}`,
  ].join(' · ')
})
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Overview" :subtitle="periodLabel">
      <template #actions>
        <UButton
          :to="{ path: '/reviews/weekly', query: filters.urlQuery }"
          color="neutral"
          variant="outline"
          size="sm"
          icon="i-lucide-file-pen-line"
          label="Weekly review"
        />
      </template>
    </PageHeader>

    <!-- Ask the Data: answers come from the same stored data, scoped to this client -->
    <AskPanel v-if="canAsk" />

    <!-- Whole-page error: nothing else can render without the overview payload -->
    <div v-if="error && !data" class="card">
      <ErrorState :message="friendlyError(error)" :retrying="pending" @retry="refresh()" />
    </div>

    <div v-else-if="isEmpty" class="card">
      <EmptyState
        icon="i-lucide-chart-no-axes-column"
        title="No sales in this period"
        description="Nothing sold for the selected marketplace and products between these dates. Try a different period or clear the product filter."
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
      <!-- KPIs -->
      <section
        data-present-section
        aria-label="Key metrics"
        class="grid grid-cols-1 min-[420px]:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-6 gap-4"
      >
        <template v-if="kpis">
          <KpiCard
            label="Total sales"
            :metric="kpis.sales"
            format="money"
            :currency="currency"
            :compare-label="compareLabel"
          />
          <KpiCard label="Units" :metric="kpis.units" :compare-label="compareLabel" />
          <KpiCard label="Orders" :metric="kpis.orders" :compare-label="compareLabel" />
          <KpiCard
            label="TACoS"
            :metric="kpis.tacos"
            format="percent"
            invert
            :target="{ value: data!.tacosTarget, kind: 'max' }"
            help="Total advertising cost of sales: ad spend ÷ total sales. Lower is better."
            :compare-label="compareLabel"
          />
          <KpiCard
            label="Ad sales share"
            :metric="kpis.adSalesShare"
            format="percent"
            help="Share of sales attributed to ads. Rising share can mean weaker organic rank."
            :compare-label="compareLabel"
          />
          <KpiCard
            label="Contribution margin"
            :metric="kpis.contributionMargin"
            format="money"
            :currency="currency"
            help="Sales minus Amazon fees, storage, ad spend, refunds and COGS."
            :compare-label="compareLabel"
          />
        </template>
        <template v-else>
          <SkeletonCard v-for="i in 6" :key="i" variant="kpi" />
        </template>
      </section>

      <!-- 10-day report (Amazon): previous · prediction · actual · WoW · YoY · last year -->
      <SectionCard
        title="Period report"
        :description="tenDayDescription"
        :loading="pending"
        :empty="!data?.tenDay?.blocks.length"
        :error="error"
        skeleton="table"
        :skeleton-height="520"
        @retry="refresh()"
      >
        <template #actions>
          <div class="flex flex-wrap items-center justify-end gap-2">
            <USelect
              v-if="data?.tenDay"
              :model-value="tenDayValue"
              :items="tenDayOptions"
              size="sm"
              class="w-52"
              aria-label="10-day period"
              @update:model-value="
                (v: string) => (tenDay = v === tenDayOptions[0]?.value ? null : v)
              "
            />
            <UButton
              color="neutral"
              variant="outline"
              size="sm"
              icon="i-lucide-list-filter"
              :label="activeParentsLabel"
              @click="parentsOpen = true"
            />
            <UButton
              v-if="canImport"
              color="neutral"
              variant="outline"
              size="sm"
              icon="i-lucide-upload"
              label="Import Sellerboard"
              @click="importOpen = true"
            />
          </div>
        </template>
        <TenDayReport v-if="data?.tenDay" :report="data.tenDay" />
        <!-- The Shopify store keeps its own block for the selected period -->
        <div v-if="shopifyScorecard" class="mt-4">
          <ReportScorecard :scorecard="shopifyScorecard" />
        </div>
      </SectionCard>
      <ActiveParentsModal
        v-model:open="parentsOpen"
        :parents="parents?.items ?? []"
        :can-edit="canEditParents"
        @saved="onParentsChanged"
      />
      <SellerboardParentImportModal
        v-if="canImport"
        v-model:open="importOpen"
        :marketplaces="clientMarketplaces"
        :default-marketplace="defaultMarketplace"
        @imported="refresh()"
      />

      <!-- The bi-weekly sheet's charts: daily sales per channel, then period trends -->
      <SectionCard
        title="Sales comparison"
        description="Current period, previous period and same dates last year, day by day, per channel"
        :loading="pending"
        :empty="!data?.channels?.length"
        :error="error"
        skeleton="chart"
        :skeleton-height="360"
        @retry="refresh()"
      >
        <ChannelSalesCharts v-if="data?.channels" :channels="data.channels" />
      </SectionCard>

      <SectionCard
        title="Period trends (Amazon)"
        description="Last five periods of this length, current year vs same dates last year"
        :loading="pending"
        :empty="!data?.periodTrends?.length"
        :error="error"
        skeleton="chart"
        :skeleton-height="280"
        @retry="refresh()"
      >
        <PeriodTrendCharts v-if="data?.periodTrends" :points="data.periodTrends" />
      </SectionCard>

      <!-- Trend + goals -->
      <div class="grid grid-cols-1 xl:grid-cols-3 gap-6">
        <SectionCard
          title="Daily sales"
          :description="
            filters.compare === 'previous'
              ? 'This period vs previous period vs same period last year'
              : 'This period vs same period last year'
          "
          class="xl:col-span-2"
          :loading="pending"
          :empty="!data?.daily.length"
          :error="error"
          skeleton="chart"
          :skeleton-height="300"
          @retry="refresh()"
        >
          <SalesComparisonChart
            v-if="data"
            :daily="data.daily"
            :currency="currency"
            :compare="filters.compare"
          />
        </SectionCard>

        <SectionCard
          title="Goal pacing"
          description="Monthly targets set in Settings › Goals"
          :loading="pending"
          :empty="!data?.goals.length"
          empty-title="No goals set"
          empty-description="Add monthly targets in Settings › Goals."
          :error="error"
          skeleton="list"
          @retry="refresh()"
        >
          <GoalPacingCard v-if="data" :goals="data.goals" :currency="currency" />
          <template #footer>
            <NuxtLink to="/settings?tab=goals" class="text-xs text-muted hover:text-primary"
              >Edit goals →</NuxtLink
            >
          </template>
        </SectionCard>
      </div>

      <!-- Attention + checklist: hidden on request (12 Nov 2026); set SHOW_ATTENTION_CARDS to bring back -->
      <div v-if="SHOW_ATTENTION_CARDS" class="grid grid-cols-1 xl:grid-cols-3 gap-6">
        <SectionCard
          title="Needs attention"
          description="Open alerts across inventory, ads, compliance and ClickUp"
          class="xl:col-span-2"
          :loading="pending"
          :empty="!data"
          :error="error"
          skeleton="list"
          @retry="refresh()"
        >
          <AttentionPanel v-if="data" :alerts="data.attention" @changed="refresh()" />
          <template #footer>
            <NuxtLink
              :to="{ path: '/alerts', query: filters.urlQuery }"
              class="text-xs text-muted hover:text-primary"
            >
              View all alerts →
            </NuxtLink>
          </template>
        </SectionCard>

        <SectionCard
          title="Ready for Thursday"
          description="Review inputs per marketplace"
          :loading="pending"
          :empty="!data?.checklist.length"
          :error="error"
          skeleton="list"
          @retry="refresh()"
        >
          <ThursdayChecklist v-if="data" :items="data.checklist" />
        </SectionCard>
      </div>

      <!-- Marketplace table -->
      <SectionCard
        title="Marketplace breakdown"
        :description="
          data && data.marketplaces.length > 1
            ? 'Click a marketplace to drill in. Local currency, plus USD for comparison.'
            : 'Selected marketplace'
        "
        flush
        skeleton="table"
        :loading="pending"
        :empty="!data?.marketplaces.length"
        :error="error"
        @retry="refresh()"
      >
        <MarketplaceBreakdown
          v-if="data"
          :rows="data.marketplaces"
          :tacos-target="data.tacosTarget"
        />
        <template v-if="data && data.marketplaces.length > 1" #footer>
          <p class="text-xs text-muted num">Total ({{ currency }}): {{ totalsLine }}</p>
        </template>
      </SectionCard>
    </template>

    <p v-if="firstLoad" class="sr-only" aria-live="polite">Loading overview…</p>
  </div>
</template>
