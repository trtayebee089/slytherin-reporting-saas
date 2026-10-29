<script setup lang="ts">
/**
 * Component gallery (dev only): every shared component rendered against the mock API,
 * plus the loading / empty / error states. Not linked from the sidebar.
 */
import type { CampaignRow, Comment, SalesAsinRow } from '~/types/api'
import type { DataColumn } from '~/utils/table'
import type { ChartSeries } from '~/utils/chart'

definePageMeta({
  // Development aid only: 404 in production builds
  middleware: () => {
    if (!import.meta.dev)
      return abortNavigation(createError({ statusCode: 404, statusMessage: 'Page not found' }))
  },
})

useHead({ title: 'Component gallery' })

const ui = useUiStore()
const periodLabel = usePeriodLabel()

const overview = useOverview()
const sales = useSalesAsins({ pageSize: 50 })
const ads = useAdvertising()
const profit = useProfit()
const inventory = useInventory()
const forecast = useForecast()

const currency = computed(() => overview.data.value?.period.currency ?? 'USD')

/* KPIs */
const kpis = computed(() => overview.data.value?.kpis)

/* Trend: this period vs previous vs last year */
const trend = computed(() => {
  const d = overview.data.value?.daily ?? []
  const series: ChartSeries[] = [
    { name: 'This period', role: 'current', kind: 'area', data: d.map((x) => x.current) },
    {
      name: 'Previous period',
      role: 'previous',
      dashed: true,
      data: d.map((x) => x.previous),
      dates: d.map((x) => x.previousDate),
    },
    {
      name: 'Last year',
      role: 'lastYear',
      data: d.map((x) => x.lastYear),
      dates: d.map((x) => x.lastYearDate),
    },
  ]
  return { categories: d.map((x) => x.date), series }
})

/* Combo: spend by ad type vs ad sales */
const combo = computed(() => {
  const d = ads.data.value?.daily ?? []
  return {
    categories: d.map((x) => x.date),
    bars: (['SP', 'SB', 'SD'] as const).map((t) => ({
      name: `${t} spend`,
      data: d.map((x) => x.spend[t]),
    })),
    lines: [
      {
        name: 'Ad sales',
        data: d.map((x) => x.sales.SP + x.sales.SB + x.sales.SD),
      },
    ],
  }
})

/* Forecast band */
const fc = computed(() => {
  const s = forecast.data.value?.sales ?? []
  return {
    categories: s.map((x) => x.date),
    series: [
      { name: 'Actual', role: 'current' as const, data: s.map((x) => x.actual) },
      { name: 'Forecast', role: 'current' as const, dashed: true, data: s.map((x) => x.forecast) },
    ],
    band: { name: '80% interval', lower: s.map((x) => x.lower), upper: s.map((x) => x.upper) },
    today: forecast.data.value?.sales.find((x) => x.actual !== null && x.forecast !== null)?.date,
  }
})

/* Tables */
const salesColumns: DataColumn<SalesAsinRow>[] = [
  { key: 'title', label: 'Product', format: 'text', width: 'min-w-72' },
  { key: 'asin', label: 'ASIN', format: 'text' },
  { key: 'sales', label: 'Sales', format: 'money' },
  { key: 'salesChange', label: 'Δ Sales', format: 'delta' },
  { key: 'units', label: 'Units', format: 'number' },
  { key: 'sessions', label: 'Sessions', format: 'number' },
  { key: 'conversionRate', label: 'Conv. rate', format: 'percent' },
  { key: 'buyBoxPct', label: 'Buy Box', format: 'percent', hidden: true },
  { key: 'averageOrderValue', label: 'AOV', format: 'money', decimals: 2, hidden: true },
  {
    key: 'tacos',
    label: 'TACoS',
    format: 'percent',
    help: 'Ad spend ÷ total sales. Lower is better.',
  },
]
const salesSort = ref('sales:desc')

const campaignSort = ref('spend:desc')
const campaignPage = ref(1)
const campaigns = useAdTable('campaigns', () => ({
  sort: campaignSort.value,
  page: campaignPage.value,
  pageSize: 10,
}))
const campaignColumns: DataColumn<CampaignRow>[] = [
  { key: 'name', label: 'Campaign', format: 'text', width: 'min-w-64' },
  { key: 'type', label: 'Type', format: 'text' },
  { key: 'status', label: 'Status', format: 'text' },
  { key: 'marketplace', label: 'MP', format: 'text' },
  { key: 'spend', label: 'Spend', format: 'money' },
  { key: 'sales', label: 'Sales', format: 'money' },
  { key: 'acos', label: 'ACoS', format: 'percent' },
  { key: 'spendChange', label: 'Δ Spend', format: 'delta', invert: true },
  { key: 'roas', label: 'ROAS', format: 'decimal' },
]

/* States demo */
const demoState = ref<'ready' | 'loading' | 'empty' | 'error'>('ready')
const fakeError = computed(() =>
  demoState.value === 'error' ? new Error('Mock 503: upstream timed out') : null,
)

/* Side panel + comments */
const panelOpen = ref(false)
const clickedRow = ref<SalesAsinRow | null>(null)
function openRow(row: SalesAsinRow) {
  clickedRow.value = row
  panelOpen.value = true
}
const comments = ref<Comment[]>([
  {
    id: 'c1',
    author: 'Ayesha Rahman',
    body: 'Can we call out the suppression impact in the US note?',
    createdAt: new Date(Date.now() - 3 * 3600_000).toISOString(),
    resolved: false,
    replies: [
      {
        id: 'c1r',
        author: 'Tanvir Hasan',
        body: 'Added a sentence, take a look.',
        createdAt: new Date(Date.now() - 2 * 3600_000).toISOString(),
      },
    ],
  },
  {
    id: 'c2',
    author: 'Maria Lopez',
    body: 'TACoS line reads alarming. Mention Q4 ramp is planned.',
    createdAt: new Date(Date.now() - 26 * 3600_000).toISOString(),
    resolved: true,
    replies: [],
  },
])
function addComment(body: string) {
  comments.value.push({
    id: crypto.randomUUID(),
    author: 'Demo User',
    body,
    createdAt: new Date().toISOString(),
    resolved: false,
    replies: [],
  })
}
function reply(id: string, body: string) {
  comments.value
    .find((c) => c.id === id)
    ?.replies.push({
      id: crypto.randomUUID(),
      author: 'Demo User',
      body,
      createdAt: new Date().toISOString(),
    })
}
function resolve(id: string, resolved: boolean) {
  const c = comments.value.find((x) => x.id === id)
  if (c) c.resolved = resolved
}

const STATUSES = [
  'healthy',
  'low',
  'critical',
  'overstock',
  'out_of_stock',
  'missing',
  'draft',
  'ready',
  'in_review',
  'approved',
  'open',
  'snoozed',
  'resolved',
  'connected',
  'error',
  'not_connected',
  'on_track',
  'at_risk',
  'behind',
  'enabled',
  'paused',
]
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Component gallery" :subtitle="`Dev only · live mock data · ${periodLabel}`">
      <template #actions>
        <UButton
          icon="i-lucide-presentation"
          label="Try present mode"
          @click="ui.presentMode = true"
        />
      </template>
    </PageHeader>

    <!-- KPI cards -->
    <section
      data-present-section
      class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-6 gap-4"
      aria-label="KPI cards"
    >
      <template v-if="kpis">
        <KpiCard label="Total sales" :metric="kpis.sales" format="money" :currency="currency" />
        <KpiCard label="Units" :metric="kpis.units" />
        <KpiCard label="Orders" :metric="kpis.orders" />
        <KpiCard
          label="TACoS"
          :metric="kpis.tacos"
          format="percent"
          invert
          :target="{ value: overview.data.value!.tacosTarget, kind: 'max' }"
          help="Total advertising cost of sales: ad spend ÷ total sales."
        />
        <KpiCard label="Ad sales share" :metric="kpis.adSalesShare" format="percent" />
        <KpiCard
          label="Contribution margin"
          :metric="kpis.contributionMargin"
          format="money"
          :currency="currency"
        />
      </template>
      <template v-else>
        <SkeletonCard v-for="i in 6" :key="i" variant="kpi" />
      </template>
    </section>

    <!-- Badges -->
    <SectionCard
      title="DeltaBadge · StatusChip · SeverityDot"
      description="Arrow + sign + color; inverted metrics flip good/bad."
    >
      <div class="flex flex-col gap-4">
        <div class="flex flex-wrap items-center gap-2">
          <DeltaBadge :change="0.124" />
          <DeltaBadge :change="-0.083" />
          <DeltaBadge :change="0.051" invert context="TACoS vs previous" />
          <DeltaBadge :change="-0.051" invert />
          <DeltaBadge :change="0" />
          <DeltaBadge :change="null" />
          <DeltaBadge :change="0.2" variant="text" />
          <DeltaBadge :change="-0.2" size="md" />
        </div>
        <div class="flex flex-wrap gap-2">
          <StatusChip v-for="s in STATUSES" :key="s" :status="s" />
        </div>
        <div class="flex flex-wrap gap-4">
          <SeverityDot
            v-for="s in ['critical', 'high', 'medium', 'low'] as const"
            :key="s"
            :severity="s"
            show-label
          />
        </div>
      </div>
    </SectionCard>

    <!-- Trend -->
    <SectionCard
      title="TrendChart"
      description="This period vs previous vs last year. Click legend items to toggle."
      :loading="overview.pending.value"
      :error="overview.error.value"
      :empty="!trend.categories.length"
      @retry="overview.refresh()"
    >
      <TrendChart
        :categories="trend.categories"
        :series="trend.series"
        format="money"
        :currency="currency"
        summary="Daily sales this period compared with the previous period and last year"
      />
    </SectionCard>

    <div class="grid grid-cols-1 xl:grid-cols-2 gap-6">
      <SectionCard
        title="ComboChart"
        description="Spend by ad type (bars) vs ad sales (line, right axis)"
        :loading="ads.pending.value"
        :error="ads.error.value"
        :empty="!combo.categories.length"
        @retry="ads.refresh()"
      >
        <ComboChart
          :categories="combo.categories"
          :bars="combo.bars"
          :lines="combo.lines"
          :currency="currency"
          summary="Daily ad spend by campaign type and ad sales"
        />
      </SectionCard>

      <SectionCard
        title="WaterfallChart"
        description="Revenue to contribution margin"
        :loading="profit.pending.value"
        :error="profit.error.value"
        :empty="!profit.data.value?.waterfall.length"
        @retry="profit.refresh()"
      >
        <WaterfallChart
          :steps="profit.data.value?.waterfall ?? []"
          :currency="currency"
          summary="Profit waterfall from revenue to contribution margin"
        />
      </SectionCard>
    </div>

    <div class="grid grid-cols-1 xl:grid-cols-3 gap-6">
      <SectionCard
        title="TrendChart with confidence band"
        description="90-day forecast"
        class="xl:col-span-2"
        :loading="forecast.pending.value"
        :error="forecast.error.value"
        :empty="!fc.categories.length"
        @retry="forecast.refresh()"
      >
        <TrendChart
          :categories="fc.categories"
          :series="fc.series"
          :band="fc.band"
          :mark-x="fc.today ? [{ value: fc.today, label: 'Today' }] : []"
          format="money"
          :currency="currency"
          summary="Sales history and 90-day forecast with an 80% confidence interval"
        />
      </SectionCard>

      <SectionCard
        title="GaugeChart"
        description="FBA capacity used vs limit"
        :loading="inventory.pending.value"
        :error="inventory.error.value"
        :empty="!inventory.data.value?.capacity.length"
        skeleton="kpi"
        @retry="inventory.refresh()"
      >
        <div class="grid grid-cols-2 gap-2">
          <GaugeChart
            v-for="c in inventory.data.value?.capacity ?? []"
            :key="c.marketplace"
            :value="c.used"
            :max="c.limit"
            :label="c.marketplace"
            :height="150"
            :summary="`FBA capacity ${c.marketplace}`"
          />
        </div>
      </SectionCard>
    </div>

    <!-- Tables -->
    <SectionCard
      title="DataTable · client mode"
      description="Expandable parent → child ASINs, sortable, column chooser (2 hidden), CSV export, sticky first column"
      flush
      skeleton="table"
      :loading="sales.pending.value"
      :error="sales.error.value"
      :empty="!sales.data.value?.items.length"
      @retry="sales.refresh()"
    >
      <DataTable
        v-model:sort="salesSort"
        :rows="sales.data.value?.items"
        :columns="salesColumns"
        row-key="asin"
        children-key="children"
        :currency="currency"
        :page-size="8"
        export-name="sales-by-asin"
        storage-key="gallery-sales"
        clickable
        @row-click="openRow"
      >
        <template #cell-asin="{ value }">
          <span class="font-mono text-xs text-muted">{{ value }}</span>
        </template>
      </DataTable>
    </SectionCard>

    <SectionCard
      title="DataTable · server mode"
      description="Sorting and paging requested from GET /advertising/campaigns"
      flush
      skeleton="table"
      :loading="campaigns.pending.value"
      :error="campaigns.error.value"
      :empty="!campaigns.data.value?.items.length"
      @retry="campaigns.refresh()"
    >
      <DataTable
        v-model:sort="campaignSort"
        v-model:page="campaignPage"
        manual
        :total="campaigns.data.value?.total"
        :page-size="10"
        :rows="campaigns.data.value?.items"
        :columns="campaignColumns"
        row-key="id"
        :currency="currency"
        :loading="campaigns.pending.value"
        export-name="campaigns"
      >
        <template #cell-status="{ value }">
          <StatusChip :status="String(value)" size="xs" />
        </template>
        <template #cell-type="{ value }">
          <UBadge :label="String(value)" variant="outline" color="neutral" size="sm" />
        </template>
      </DataTable>
    </SectionCard>

    <!-- States -->
    <SectionCard
      title="SectionCard states"
      description="Every data section gets the same skeleton, empty and error treatment"
      :loading="demoState === 'loading'"
      :empty="demoState === 'empty' || demoState === 'loading'"
      :error="fakeError"
      @retry="demoState = 'ready'"
    >
      <template #actions>
        <UFieldGroup size="xs">
          <UButton
            v-for="s in ['ready', 'loading', 'empty', 'error'] as const"
            :key="s"
            :label="s"
            color="neutral"
            :variant="demoState === s ? 'solid' : 'outline'"
            @click="demoState = s"
          />
        </UFieldGroup>
      </template>
      <p class="text-sm text-default">Content renders here when data is ready.</p>
    </SectionCard>

    <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
      <SkeletonCard variant="kpi" />
      <SkeletonCard variant="list" :rows="3" />
      <SkeletonCard variant="text" :rows="4" />
    </div>

    <SectionCard title="SidePanel · CommentThread">
      <UButton
        icon="i-lucide-panel-right-open"
        label="Open side panel"
        color="neutral"
        variant="outline"
        @click="panelOpen = true"
      />
    </SectionCard>

    <SidePanel
      v-model:open="panelOpen"
      :title="clickedRow ? clickedRow.title : 'Comments'"
      :description="clickedRow ? `Row clicked · ${clickedRow.asin}` : 'Weekly review · US section'"
    >
      <CommentThread :comments="comments" @add="addComment" @reply="reply" @resolve="resolve" />
      <template #footer>
        <UButton color="neutral" variant="ghost" label="Close" @click="panelOpen = false" />
      </template>
    </SidePanel>
  </div>
</template>
