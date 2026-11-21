<script setup lang="ts">
/**
 * Money Back page for one Sellerboard report (Returns or Lost & Damaged): summary cards, the case
 * pipeline, where the money is (by product and by month), and the claim list with case tracking.
 */
import type { EChartsOption } from 'echarts'
import { refDebounced } from '@vueuse/core'
import type { MoneyBackCaseStatus, MoneyBackItem, MoneyBackType, MoneyBackView } from '~/types/api'

const props = defineProps<{ type: MoneyBackType }>()

const ui = useUiStore()
const filters = useFiltersStore()
const canImport = useCan('feeder.import')
const isReturns = computed(() => props.type === 'returns')
const title = computed(() =>
  isReturns.value ? 'Money Back · Returns' : 'Money Back · Lost & Damaged',
)

const {
  data: summary,
  pending: sPending,
  error: sError,
  refresh: refreshSummary,
} = useMoneyBackSummary(props.type)

/* ── Claim list filters ── */
const view = ref<MoneyBackView>('open')
const caseStatus = ref<MoneyBackCaseStatus | 'any'>('any')
const unmatched = ref(false)
const asin = ref<string | null>(null)
const searchInput = ref('')
const search = refDebounced(searchInput, 300)
const sort = ref('value')
const page = ref(1)
watch(
  [
    view,
    caseStatus,
    unmatched,
    asin,
    search,
    sort,
    () => filters.marketplace,
    () => filters.client,
  ],
  () => (page.value = 1),
)

const {
  data: list,
  pending: lPending,
  error: lError,
  refresh: refreshList,
} = useMoneyBackItems(props.type, () => ({
  view: view.value,
  caseStatus: caseStatus.value === 'any' ? '' : caseStatus.value,
  unmatched: unmatched.value,
  asin: asin.value,
  search: search.value,
  sort: sort.value,
  page: page.value,
}))

const VIEWS = computed(() => [
  { value: 'open', label: 'Open', icon: 'i-lucide-inbox' },
  { value: 'claimable', label: 'Ready to claim', icon: 'i-lucide-hand-coins' },
  ...(isReturns.value
    ? [{ value: 'waiting', label: 'In return window', icon: 'i-lucide-hourglass' }]
    : []),
  { value: 'closed', label: 'Closed', icon: 'i-lucide-archive' },
  { value: 'lapsed', label: 'Dropped from report', icon: 'i-lucide-clock-alert' },
  { value: 'all', label: 'All', icon: 'i-lucide-list' },
])
const STATUS_FILTER = [
  { value: 'any', label: 'Any case status' },
  ...CASE_STATUS_ORDER.map((s) => ({ value: s, label: CASE_STATUS[s].label })),
]
const SORTS = [
  { value: 'value', label: 'Highest amount' },
  { value: 'date', label: 'Newest first' },
  { value: 'oldest', label: 'Oldest first' },
  { value: 'updated', label: 'Recently updated' },
]

function show(
  v: MoneyBackView,
  opts: {
    status?: MoneyBackCaseStatus
    product?: string | null
    unmatchedOnly?: boolean
  } = {},
) {
  view.value = v
  caseStatus.value = opts.status ?? 'any'
  asin.value = opts.product ?? null
  unmatched.value = opts.unmatchedOnly ?? false
  nextTick(() =>
    document.getElementById('mb-claims')?.scrollIntoView({ behavior: 'smooth', block: 'start' }),
  )
}

/* ── Import and case drawer ── */
const importOpen = ref(false)
const drawerOpen = ref(false)
const current = ref<MoneyBackItem | null>(null)
function openItem(i: MoneyBackItem) {
  current.value = i
  drawerOpen.value = true
}
async function refreshAll() {
  await Promise.all([refreshSummary(), refreshList()])
}

/* ── Bulk actions: select claims on the page, then set one case status for all ── */
const actions = useMoneyBackActions()
const toast = useToast()
const selected = ref<Set<number>>(new Set())
// A new page, view or filter clears the selection so nothing hidden stays selected
watch(
  () => list.value?.items,
  () => (selected.value = new Set()),
)
const pageIds = computed(() => (list.value?.items ?? []).map((i) => i.id))
const allSelected = computed(
  () => pageIds.value.length > 0 && pageIds.value.every((id) => selected.value.has(id)),
)
const someSelected = computed(() => selected.value.size > 0 && !allSelected.value)
function toggle(id: number) {
  const s = new Set(selected.value)
  if (s.has(id)) s.delete(id)
  else s.add(id)
  selected.value = s
}
function toggleAll() {
  selected.value = allSelected.value ? new Set() : new Set(pageIds.value)
}
const selectedValue = computed(() =>
  (list.value?.items ?? [])
    .filter((i) => selected.value.has(i.id))
    .reduce((a, i) => a + (i.estimatedAmount ?? i.refundedAmount ?? 0), 0),
)

const bulkOpen = ref(false)
const bulkSaving = ref(false)
const bulkError = ref('')
const bulk = reactive({
  caseStatus: 'case_opened' as MoneyBackCaseStatus,
  caseId: '',
  comments: '',
})
const BULK_STATUS_ITEMS = CASE_STATUS_ORDER.map((s) => ({
  value: s,
  label: CASE_STATUS[s].label,
  icon: CASE_STATUS[s].icon,
}))
function openBulk(status: MoneyBackCaseStatus) {
  Object.assign(bulk, { caseStatus: status, caseId: '', comments: '' })
  bulkError.value = ''
  bulkOpen.value = true
}
async function applyBulk() {
  if (bulkSaving.value || !selected.value.size) return
  bulkSaving.value = true
  bulkError.value = ''
  try {
    const { updated } = await actions.bulkUpdate({
      ids: [...selected.value],
      caseStatus: bulk.caseStatus,
      caseId: bulk.caseId.trim() || null,
      comments: bulk.comments.trim() || null,
    })
    toast.add({
      title: `${plural(updated, 'claim')} marked "${CASE_STATUS[bulk.caseStatus].label}"`,
      color: 'success',
      icon: 'i-lucide-check',
    })
    bulkOpen.value = false
    selected.value = new Set()
    await refreshAll()
  } catch (e) {
    bulkError.value = apiError(e).message
  } finally {
    bulkSaving.value = false
  }
}

/* ── Cards ── */
const usd = (v: number | null | undefined, d = 0) => formatMoney(v ?? 0, 'USD', d)
const cards = computed(() => {
  const s = summary.value
  if (!s) return []
  const out = [
    {
      key: 'claimable',
      label: 'Ready to claim',
      value: usd(s.claimable.value),
      sub: `${plural(s.claimable.count, isReturns.value ? 'order' : 'product')} · ${plural(s.claimable.units, 'unit')}`,
      icon: 'i-lucide-hand-coins',
      tone: 'primary',
      action: () => show('claimable'),
      help: 'Estimated by Sellerboard, not filed yet, still in the latest report',
    },
    isReturns.value
      ? {
          key: 'watching',
          label: 'In return window',
          value: usd(s.watching.value),
          sub: `${plural(s.watching.count, 'refund')} the buyer may still return`,
          icon: 'i-lucide-hourglass',
          tone: 'neutral',
          action: () => show('waiting'),
          help: 'Refunded less than 45 days ago ("Waiting"): claimable if the item never arrives',
        }
      : {
          key: 'units',
          label: 'Units missing',
          value: formatNumber(s.units?.missing ?? 0),
          sub: `${s.units?.lost ?? 0} lost · ${s.units?.damaged ?? 0} damaged · ${s.units?.found ?? 0} found · ${s.units?.reimbursed ?? 0} reimbursed`,
          icon: 'i-lucide-package-x',
          tone: 'neutral',
          action: () => show('open'),
          help: 'Lost + damaged − found − reimbursed, in the latest report',
        },
    {
      key: 'inCase',
      label: 'Cases open',
      value: usd(s.inCase.value),
      sub: plural(s.inCase.count, 'case'),
      icon: 'i-lucide-send',
      tone: 'info',
      action: () => show('all', { status: 'case_opened' }),
      help: 'Filed with Seller Support, waiting for Amazon',
    },
    {
      key: 'recovered',
      label: 'Recovered',
      value: usd(s.recovered.value),
      sub:
        s.recoveryRate !== null
          ? `${formatPercent(s.recoveryRate, 0)} of closed claims · ${s.denied.count} denied`
          : plural(s.recovered.count, 'claim'),
      icon: 'i-lucide-badge-check',
      tone: 'success',
      action: () => show('closed'),
      help: 'Amounts entered on reimbursed cases (recovery rate = recovered ÷ value of reimbursed and denied claims)',
    },
    {
      key: 'lapsed',
      label: 'Dropped without a case',
      value: usd(s.lapsed.value),
      sub: plural(s.lapsed.count, 'claim'),
      icon: 'i-lucide-clock-alert',
      tone: s.lapsed.count ? 'warning' : 'neutral',
      action: () => show('lapsed'),
      help: 'Left the Sellerboard report while still "To file": money likely lost',
    },
  ]
  return out
})
const TONE: Record<string, string> = {
  primary: 'bg-primary/10 text-primary',
  info: 'bg-info/10 text-info',
  success: 'bg-success/10 text-success',
  warning: 'bg-warning/10 text-warning',
  neutral: 'bg-elevated text-muted',
}

/* ── Pipeline ── */
const pipeline = computed(() => {
  const rows = summary.value?.pipeline ?? []
  const total = rows.reduce((a, r) => a + r.count, 0) || 1
  return CASE_STATUS_ORDER.map((s) => {
    const r = rows.find((x) => x.status === s)
    return { status: s, count: r?.count ?? 0, value: r?.value ?? 0, share: (r?.count ?? 0) / total }
  }).filter((r) => r.count > 0)
})
const BAR: Record<string, string> = {
  warning: 'bg-warning',
  info: 'bg-info',
  success: 'bg-success',
  error: 'bg-error',
  neutral: 'bg-inverted/30',
}

/* ── By product / by month ── */
const maxProduct = computed(() =>
  Math.max(1, ...(summary.value?.byProduct ?? []).map((p) => p.value)),
)
const palette = useChartTheme()
const monthOption = computed<EChartsOption>(() => {
  const p = palette.value
  const rows = summary.value?.byMonth ?? []
  return {
    ...baseChartOptions(p),
    grid: { left: 4, right: 8, top: 12, bottom: 4, containLabel: true },
    legend: { show: false },
    tooltip: {
      ...baseChartOptions(p).tooltip,
      trigger: 'axis',
      axisPointer: { type: 'shadow' },
      valueFormatter: (v) => formatMoney(Number(v), 'USD', 2),
    },
    xAxis: {
      type: 'category',
      data: rows.map((r) => formatDate(`${r.month}-01`, 'MMM YY')),
      ...axisStyle(p),
      splitLine: { show: false },
    },
    yAxis: {
      type: 'value',
      ...axisStyle(p),
      axisLabel: { ...axisStyle(p).axisLabel, formatter: (v: number) => formatCompact(v, 'USD') },
    },
    series: [
      {
        type: 'bar',
        name: 'Ready to claim',
        data: rows.map((r) => r.value),
        itemStyle: { color: p.primary, borderRadius: [4, 4, 0, 0] },
        barMaxWidth: 36,
      },
    ],
  }
})

const lastImportText = computed(() => {
  const l = summary.value?.lastImport
  if (!l) return 'No report imported yet'
  return `Last import ${formatDate(l.at, 'MMM D, YYYY HH:mm')}${l.by ? ` by ${l.by}` : ''} · ${l.fileName}`
})
const hasData = computed(() => !!summary.value?.lastImport)

const MATCH_ICON = {
  asin: { icon: 'i-lucide-link', color: 'text-success', label: 'Matched by ASIN' },
  sku: { icon: 'i-lucide-link', color: 'text-success', label: 'Matched by SKU' },
  title: { icon: 'i-lucide-link-2', color: 'text-info', label: 'Matched by title' },
  manual: { icon: 'i-lucide-hand', color: 'text-info', label: 'Mapped by hand' },
  none: { icon: 'i-lucide-unlink', color: 'text-warning', label: 'Not in catalog' },
} as const

const reportChip = (s: string | null) =>
  !s ? 'neutral' : s.startsWith('Missing') ? 'warning' : s === 'Waiting' ? 'neutral' : 'info'
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader :title="title">
      <template #subtitle>{{ ui.activeClient.name }} · {{ lastImportText }}</template>
      <template #actions>
        <UButton
          v-if="canImport"
          icon="i-lucide-upload"
          :label="hasData ? 'Import new report' : 'Import report'"
          @click="importOpen = true"
        />
      </template>
    </PageHeader>

    <!-- Empty: first import -->
    <SectionCard v-if="!sPending && !sError && summary && !hasData" :present-section="false">
      <EmptyState
        icon="i-lucide-file-spreadsheet"
        :title="`No ${isReturns ? 'Returns' : 'Lost & Damaged'} report yet`"
        :description="`In Sellerboard open Money Back › ${isReturns ? 'Returns' : 'Lost & Damaged'}, download the report (Excel) and import it here. Products are matched to your catalog automatically.`"
      >
        <UButton
          v-if="canImport"
          icon="i-lucide-upload"
          label="Import report"
          @click="importOpen = true"
        />
      </EmptyState>
    </SectionCard>

    <template v-else>
      <ErrorState v-if="sError" :message="sError.message" @retry="refreshSummary()" />

      <!-- Summary cards -->
      <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
        <template v-if="!summary">
          <SkeletonCard v-for="n in 5" :key="n" variant="kpi" />
        </template>
        <button
          v-for="c in cards"
          v-else
          :key="c.key"
          type="button"
          class="card group flex flex-col gap-2 p-4 text-left transition hover:ring-1 hover:ring-primary/40 focus-visible:outline-2 focus-visible:outline-primary"
          :class="c.key === 'claimable' ? 'ring-1 ring-primary/30 bg-primary/[0.03]' : ''"
          :title="c.help"
          @click="c.action()"
        >
          <div class="flex items-center gap-2">
            <span class="flex size-7 items-center justify-center rounded-md" :class="TONE[c.tone]">
              <UIcon :name="c.icon" class="size-4" />
            </span>
            <span class="text-sm text-muted">{{ c.label }}</span>
            <UIcon
              name="i-lucide-arrow-right"
              class="ms-auto size-4 text-dimmed opacity-0 transition group-hover:opacity-100"
            />
          </div>
          <p class="text-2xl font-semibold tracking-tight text-highlighted num">{{ c.value }}</p>
          <p class="text-xs text-muted">{{ c.sub }}</p>
        </button>
      </div>

      <UAlert
        v-if="summary?.unmatched"
        color="warning"
        variant="subtle"
        icon="i-lucide-unlink"
        :title="`${plural(summary.unmatched, 'claim')} could not be matched to a catalog product`"
        description="Their ASIN from the Sellerboard file is not in the catalog. They are listed with the exported name; add the product or map the claim by hand."
        :actions="[
          {
            label: 'Review',
            color: 'warning',
            variant: 'outline',
            onClick: () => show('all', { unmatchedOnly: true }),
          },
        ]"
      />

      <div class="grid gap-4 lg:grid-cols-3">
        <!-- Where the money is -->
        <SectionCard
          class="lg:col-span-2"
          title="Ready to claim by product"
          description="Click a product to see its claims"
          skeleton="list"
          :loading="!summary"
          :empty="!!summary && !summary.byProduct.length"
          empty-icon="i-lucide-party-popper"
          empty-title="Nothing left to claim"
          empty-description="Every claim in the latest report has a case or is closed."
        >
          <ul class="flex flex-col gap-2.5">
            <li v-for="p in summary?.byProduct ?? []" :key="p.asin ?? p.title">
              <button
                type="button"
                class="group flex w-full items-center gap-3 text-left"
                @click="show('claimable', { product: p.asin })"
              >
                <ProductImage :src="p.image" category="other" :title="p.title" size="xs" />
                <div class="min-w-0 flex-1">
                  <div class="flex items-baseline gap-2">
                    <p class="truncate text-sm text-highlighted group-hover:text-primary">
                      {{ p.title }}
                    </p>
                    <span class="ms-auto shrink-0 text-sm font-medium num">{{
                      usd(p.value, 2)
                    }}</span>
                  </div>
                  <div class="mt-1 flex items-center gap-2">
                    <div class="h-1.5 flex-1 overflow-hidden rounded-full bg-elevated">
                      <div
                        class="h-full rounded-full bg-primary"
                        :style="{ width: `${(p.value / maxProduct) * 100}%` }"
                      />
                    </div>
                    <span class="w-40 shrink-0 text-right text-xs text-muted num">
                      {{ p.asin }} ·
                      {{ plural(isReturns ? p.items : p.units, isReturns ? 'order' : 'unit') }}
                    </span>
                  </div>
                </div>
              </button>
            </li>
          </ul>
        </SectionCard>

        <div class="flex flex-col gap-4">
          <!-- Pipeline -->
          <SectionCard
            title="Case pipeline"
            skeleton="list"
            :loading="!summary"
            :skeleton-height="140"
          >
            <div v-if="pipeline.length" class="flex h-2.5 overflow-hidden rounded-full">
              <div
                v-for="r in pipeline"
                :key="r.status"
                :class="BAR[CASE_STATUS[r.status].color]"
                :style="{ width: `${r.share * 100}%` }"
              />
            </div>
            <ul class="mt-3 flex flex-col gap-1">
              <li v-for="r in pipeline" :key="r.status">
                <button
                  type="button"
                  class="flex w-full items-center gap-2 rounded-md px-1.5 py-1 text-sm hover:bg-elevated/60"
                  @click="show('all', { status: r.status })"
                >
                  <span class="size-2 rounded-full" :class="BAR[CASE_STATUS[r.status].color]" />
                  <span>{{ CASE_STATUS[r.status].label }}</span>
                  <span class="ms-auto text-muted num">{{ r.count }}</span>
                  <span class="w-20 text-right num">{{ usd(r.value) }}</span>
                </button>
              </li>
            </ul>
          </SectionCard>

          <SectionCard
            :title="isReturns ? 'Ready to claim by refund month' : 'Ready to claim by last event'"
            :description="
              isReturns
                ? 'Older months leave the report first (105-day window)'
                : 'Report covers the last 60 days'
            "
            :loading="!summary"
            :empty="!!summary && !summary.byMonth.length"
            empty-title="Nothing to chart"
            empty-description=""
            :skeleton-height="150"
          >
            <BaseChart :option="monthOption" :height="150" summary="Claimable amount by month" />
          </SectionCard>
        </div>
      </div>

      <!-- Claims -->
      <div id="mb-claims" class="flex scroll-mt-20 flex-col gap-3">
        <div class="flex flex-wrap items-center gap-2">
          <UFieldGroup size="sm" role="radiogroup" aria-label="Claims to show">
            <UButton
              v-for="v in VIEWS"
              :key="v.value"
              :icon="v.icon"
              :label="v.label"
              color="neutral"
              :variant="view === v.value ? 'solid' : 'outline'"
              role="radio"
              :aria-checked="view === v.value"
              @click="view = v.value as MoneyBackView"
            />
          </UFieldGroup>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <UInput
            v-model="searchInput"
            icon="i-lucide-search"
            :placeholder="
              isReturns
                ? 'Search product, ASIN, SKU, order or case ID'
                : 'Search product, ASIN, SKU or case ID'
            "
            size="sm"
            class="w-80"
            aria-label="Search claims"
          />
          <USelect
            v-model="caseStatus"
            :items="STATUS_FILTER"
            value-key="value"
            size="sm"
            class="w-48"
            aria-label="Case status"
          />
          <USelect
            v-model="sort"
            :items="SORTS"
            value-key="value"
            size="sm"
            class="w-44"
            aria-label="Sort"
          />
          <USwitch v-model="unmatched" size="sm" label="Unmatched only" />
          <UBadge
            v-if="asin"
            color="primary"
            variant="subtle"
            class="cursor-pointer"
            trailing-icon="i-lucide-x"
            :label="`Product ${asin}`"
            @click="asin = null"
          />
          <span class="ms-auto text-sm text-muted num">{{
            plural(list?.total ?? 0, 'claim')
          }}</span>
        </div>

        <!-- Bulk action bar -->
        <div
          v-if="selected.size"
          class="sticky top-2 z-10 flex flex-wrap items-center gap-2 rounded-lg border border-primary/30 bg-default/95 px-3 py-2 shadow-sm backdrop-blur"
          role="toolbar"
          aria-label="Bulk actions"
        >
          <UIcon name="i-lucide-check-square" class="size-4 text-primary" />
          <span class="text-sm font-medium">{{ plural(selected.size, 'claim') }} selected</span>
          <span class="text-sm text-muted num">· {{ usd(selectedValue, 2) }}</span>
          <div class="ms-auto flex flex-wrap items-center gap-2">
            <UButton
              size="sm"
              icon="i-lucide-send"
              label="Mark case open"
              @click="openBulk('case_opened')"
            />
            <UButton
              size="sm"
              color="neutral"
              variant="outline"
              icon="i-lucide-list-checks"
              label="Other status…"
              @click="openBulk('excluded')"
            />
            <UButton
              size="sm"
              color="neutral"
              variant="ghost"
              label="Clear"
              @click="selected = new Set()"
            />
          </div>
        </div>

        <SectionCard
          flush
          skeleton="table"
          :loading="lPending && !list"
          :error="lError"
          :empty="!list?.items.length"
          empty-icon="i-lucide-search-x"
          empty-title="No claims match"
          empty-description="Try another view, status or search."
          @retry="refreshList()"
        >
          <div class="overflow-x-auto">
            <table class="w-full text-sm">
              <thead class="bg-elevated/50 text-left text-xs uppercase text-muted">
                <tr>
                  <th v-if="canImport" class="w-10 ps-4 py-2">
                    <UCheckbox
                      :model-value="someSelected ? 'indeterminate' : allSelected"
                      aria-label="Select all claims on this page"
                      @update:model-value="toggleAll()"
                    />
                  </th>
                  <th class="min-w-72 px-4 py-2 font-medium">Product</th>
                  <template v-if="isReturns">
                    <th class="px-3 py-2 font-medium">Order</th>
                    <th class="px-3 py-2 font-medium">Refunded</th>
                    <th class="px-3 py-2 text-right font-medium">Units</th>
                    <th class="px-3 py-2 text-right font-medium">Refund</th>
                  </template>
                  <template v-else>
                    <th class="px-3 py-2 text-right font-medium">Lost</th>
                    <th class="px-3 py-2 text-right font-medium">Dmg</th>
                    <th class="px-3 py-2 text-right font-medium">Found</th>
                    <th class="px-3 py-2 text-right font-medium">Reimb.</th>
                    <th class="px-3 py-2 text-right font-medium">Missing</th>
                    <th class="px-3 py-2 font-medium">Last event</th>
                  </template>
                  <th class="px-3 py-2 text-right font-medium">Estimated</th>
                  <th class="px-3 py-2 font-medium">Report</th>
                  <th class="px-3 py-2 font-medium">Case</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-default">
                <tr
                  v-for="i in list?.items ?? []"
                  :key="i.id"
                  class="cursor-pointer align-top hover:bg-elevated/40"
                  :class="[
                    i.inLatestReport ? '' : 'opacity-70',
                    selected.has(i.id) ? 'bg-primary/5' : '',
                  ]"
                  tabindex="0"
                  @click="openItem(i)"
                  @keydown.enter="openItem(i)"
                >
                  <td v-if="canImport" class="ps-4 py-2.5" @click.stop>
                    <UCheckbox
                      :model-value="selected.has(i.id)"
                      :aria-label="`Select claim ${i.orderId ?? i.product.asin ?? i.id}`"
                      @update:model-value="toggle(i.id)"
                    />
                  </td>
                  <td class="px-4 py-2.5">
                    <div class="flex gap-2.5">
                      <ProductImage
                        :src="i.product.image"
                        category="other"
                        :title="i.product.name"
                        size="xs"
                      />
                      <div class="min-w-0">
                        <p class="line-clamp-1 text-highlighted" :title="i.product.name">
                          {{ i.product.catalogTitle ?? i.product.name }}
                        </p>
                        <p class="flex items-center gap-1 text-xs text-muted num">
                          <UIcon
                            :name="MATCH_ICON[i.product.match].icon"
                            class="size-3.5"
                            :class="MATCH_ICON[i.product.match].color"
                            :title="MATCH_ICON[i.product.match].label"
                          />
                          {{ i.product.asin ?? '—'
                          }}<template v-if="i.product.sku"> · {{ i.product.sku }}</template>
                        </p>
                      </div>
                    </div>
                  </td>
                  <template v-if="isReturns">
                    <td class="whitespace-nowrap px-3 py-2.5">
                      <p class="num">{{ i.orderId }}</p>
                      <p class="text-xs text-muted">
                        <MarketplaceFlag v-if="i.marketplace" :code="i.marketplace" /> ordered
                        {{ i.orderDate ? formatDate(i.orderDate, 'MMM D') : '—' }}
                      </p>
                    </td>
                    <td class="whitespace-nowrap px-3 py-2.5">
                      <p class="num">
                        {{ i.refundDate ? formatDate(i.refundDate, 'MMM D, YYYY') : '—' }}
                      </p>
                      <p
                        class="text-xs num"
                        :class="(i.daysSinceClaim ?? 0) >= 90 ? 'text-error' : 'text-muted'"
                      >
                        {{ i.daysSinceClaim ?? '—' }} days
                      </p>
                    </td>
                    <td class="px-3 py-2.5 text-right num">
                      {{ i.unitsReceived ?? 0 }}/{{ i.unitsToReturn ?? '—' }}
                      <p class="text-xs text-dimmed">back</p>
                    </td>
                    <td class="px-3 py-2.5 text-right num">{{ usd(i.refundedAmount, 2) }}</td>
                  </template>
                  <template v-else>
                    <td class="px-3 py-2.5 text-right num">{{ i.units?.lost || '—' }}</td>
                    <td class="px-3 py-2.5 text-right num">{{ i.units?.damaged || '—' }}</td>
                    <td class="px-3 py-2.5 text-right num">{{ i.units?.found || '—' }}</td>
                    <td class="px-3 py-2.5 text-right num">{{ i.units?.reimbursed || '—' }}</td>
                    <td class="px-3 py-2.5 text-right font-medium num">
                      {{ i.units?.missing ?? '—' }}
                    </td>
                    <td class="whitespace-nowrap px-3 py-2.5 num">
                      {{ i.lastEventDate ? formatDate(i.lastEventDate, 'MMM D') : '—' }}
                      <p class="text-xs text-dimmed">{{ plural(i.events.length, 'event') }}</p>
                    </td>
                  </template>
                  <td class="px-3 py-2.5 text-right font-medium num">
                    {{ i.estimatedAmount === null ? '—' : usd(i.estimatedAmount, 2) }}
                  </td>
                  <td class="px-3 py-2.5">
                    <UBadge
                      size="sm"
                      variant="subtle"
                      :color="reportChip(i.reportStatus)"
                      :label="
                        i.reportStatus?.startsWith('Missing')
                          ? 'Refund possible'
                          : (i.reportStatus ?? '—')
                      "
                    />
                    <p v-if="!i.inLatestReport" class="mt-1 text-xs text-warning">
                      Not in latest report
                    </p>
                  </td>
                  <td class="px-3 py-2.5">
                    <UBadge
                      size="sm"
                      variant="subtle"
                      :color="CASE_STATUS[i.caseStatus].color"
                      :icon="CASE_STATUS[i.caseStatus].icon"
                      :label="CASE_STATUS[i.caseStatus].label"
                    />
                    <p v-if="i.caseId" class="mt-1 text-xs text-muted num">#{{ i.caseId }}</p>
                    <p v-if="i.reimbursedAmount !== null" class="text-xs text-success num">
                      {{ usd(i.reimbursedAmount, 2) }} back
                    </p>
                    <p
                      v-if="i.comments"
                      class="mt-0.5 max-w-48 truncate text-xs text-dimmed"
                      :title="i.comments"
                    >
                      <UIcon name="i-lucide-message-square" class="size-3" /> {{ i.comments }}
                    </p>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <template v-if="(list?.total ?? 0) > (list?.pageSize ?? 50)" #footer>
            <UPagination
              v-model:page="page"
              :total="list!.total"
              :items-per-page="list!.pageSize"
            />
          </template>
        </SectionCard>
      </div>
    </template>

    <UModal
      v-model:open="bulkOpen"
      :title="`Update ${plural(selected.size, 'claim')}`"
      :description="`Claimed value ${usd(selectedValue, 2)}`"
    >
      <template #body>
        <form id="mb-bulk" class="flex flex-col gap-4" @submit.prevent="applyBulk">
          <UAlert v-if="bulkError" color="error" variant="subtle" :title="bulkError" />
          <UFormField label="Case status">
            <USelect
              v-model="bulk.caseStatus"
              :items="BULK_STATUS_ITEMS"
              value-key="value"
              class="w-full"
            />
          </UFormField>
          <UFormField
            label="Seller Support case ID (optional)"
            description="Use when one case covers all selected claims. Left empty, existing case IDs are kept."
          >
            <UInput v-model="bulk.caseId" maxlength="60" class="w-full" />
          </UFormField>
          <UFormField
            label="Comment (optional)"
            description="Left empty, existing comments are kept."
          >
            <UTextarea v-model="bulk.comments" :rows="2" maxlength="2000" class="w-full" />
          </UFormField>
        </form>
      </template>
      <template #footer>
        <div class="flex w-full justify-end gap-2">
          <UButton color="neutral" variant="ghost" label="Cancel" @click="bulkOpen = false" />
          <UButton
            type="submit"
            form="mb-bulk"
            icon="i-lucide-check"
            :label="`Update ${plural(selected.size, 'claim')}`"
            :loading="bulkSaving"
          />
        </div>
      </template>
    </UModal>

    <MoneyBackImportModal v-model:open="importOpen" :type="type" @imported="refreshAll" />
    <MoneyBackCaseDrawer
      v-model:open="drawerOpen"
      :type="type"
      :item="current"
      @saved="refreshAll"
    />
  </div>
</template>
