<script setup lang="ts">
/**
 * Money Back page for one Sellerboard report (Returns or Lost & Damaged): summary cards, the case
 * pipeline, where the money is (by product and by month), and the claim list with case tracking.
 */
import type { EChartsOption } from 'echarts'
import { refDebounced } from '@vueuse/core'
import type {
  MoneyBackCaseStatus,
  MoneyBackDisposition,
  MoneyBackItem,
  MoneyBackType,
  MoneyBackView,
} from '~/types/api'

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
const disposition = ref<MoneyBackDisposition | 'none' | 'any'>('any')
const unmatched = ref(false)
const asin = ref<string | null>(null)
const searchInput = ref('')
const search = refDebounced(searchInput, 300)
// Default = the sheet's layout: by order ID (L&D: ASIN), rows of one case kept together
const sort = ref('order')
const page = ref(1)
watch(
  [
    view,
    caseStatus,
    disposition,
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
  disposition: disposition.value === 'any' ? '' : disposition.value,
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
const statusItems = (keep?: MoneyBackCaseStatus | null) =>
  caseStatusesFor(props.type, keep).map((s) => ({
    value: s,
    label: CASE_STATUS[s].label,
    icon: CASE_STATUS[s].icon,
  }))
const STATUS_FILTER = computed(() => [
  { value: 'any', label: 'Any reimbursement status' },
  ...statusItems(),
])
const DISPOSITION_ITEMS = DISPOSITION_ORDER.map((d) => ({ value: d, label: DISPOSITION[d].label }))
const DISPOSITION_FILTER = [
  { value: 'any', label: 'Any status' },
  { value: 'none', label: 'No status yet' },
  ...DISPOSITION_ITEMS,
]
const SORTS = computed(() => [
  {
    value: 'order',
    label: isReturns.value ? 'Order ID (grouped by case)' : 'ASIN (grouped by case)',
  },
  { value: 'order_date', label: isReturns.value ? 'Order date' : 'Last event date' },
  { value: 'value', label: 'Highest amount' },
  { value: 'date', label: isReturns.value ? 'Newest refund first' : 'Newest first' },
  { value: 'oldest', label: isReturns.value ? 'Oldest refund first' : 'Oldest first' },
  { value: 'updated', label: 'Recently updated' },
])

function show(
  v: MoneyBackView,
  opts: {
    status?: MoneyBackCaseStatus
    disposition?: MoneyBackDisposition
    product?: string | null
    unmatchedOnly?: boolean
  } = {},
) {
  view.value = v
  caseStatus.value = opts.status ?? 'any'
  disposition.value = opts.disposition ?? 'any'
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
  disposition: 'keep' as MoneyBackDisposition | 'keep',
  caseId: '',
  comments: '',
})
const BULK_STATUS_ITEMS = computed(() => statusItems())
const BULK_DISPOSITION_ITEMS = [{ value: 'keep', label: 'Keep as is' }, ...DISPOSITION_ITEMS]
function openBulk(status: MoneyBackCaseStatus) {
  Object.assign(bulk, { caseStatus: status, disposition: 'keep', caseId: '', comments: '' })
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
      disposition: bulk.disposition === 'keep' ? null : bulk.disposition,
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

/* ── Inline edits, like the sheet's dropdowns: saved straight away ── */
const saving = ref<Set<number>>(new Set())
async function inlineSave(
  i: MoneyBackItem,
  patch: { caseStatus?: MoneyBackCaseStatus; disposition?: MoneyBackDisposition | null },
) {
  const before = { caseStatus: i.caseStatus, disposition: i.disposition }
  Object.assign(i, patch)
  saving.value = new Set(saving.value).add(i.id)
  try {
    Object.assign(i, await actions.updateItem(i.id, patch))
    refreshSummary()
  } catch (e) {
    Object.assign(i, before)
    toast.add({ title: apiError(e).message, color: 'error', icon: 'i-lucide-triangle-alert' })
  } finally {
    const s = new Set(saving.value)
    s.delete(i.id)
    saving.value = s
  }
}

/* ── Case groups: rows sharing a case ID get one merged Case ID cell, like the sheet ── */
const rows = computed(() => {
  const items = list.value?.items ?? []
  return items.map((i, idx) => {
    const prev = items[idx - 1]
    const continues = !!i.caseId && prev?.caseId === i.caseId
    let span = 1
    if (i.caseId && !continues) {
      while (items[idx + span]?.caseId === i.caseId) span++
    }
    return {
      item: i,
      // 0 = covered by the merged cell of an earlier row
      caseSpan: continues ? 0 : span,
      groupStart: idx > 0 && !continues && (!!i.caseId || !!prev?.caseId),
    }
  })
})

/* ── Status totals: the header row of the team's sheet ── */
const statusTotals = computed(() => {
  const s = summary.value
  if (!s) return []
  const disp = DISPOSITION_ORDER.map((d) => {
    const r = s.dispositions.find((x) => x.disposition === d)
    return {
      key: `d-${d}`,
      label: DISPOSITION[d].label,
      value: r?.units ?? 0,
      hint: `units · ${plural(r?.count ?? 0, 'claim')}`,
      color: DISPOSITION[d].color,
      action: () => show('all', { disposition: d }),
    }
  })
  const featured: MoneyBackCaseStatus[] = isReturns.value
    ? [
        'reimbursed',
        'quantity_reimbursed',
        'wait_60_days',
        'returnless_resolution',
        'partial_refund',
        'inventory_found',
      ]
    : ['reimbursed', 'quantity_reimbursed', 'inventory_found', 'denied']
  const stat = featured.map((st) => {
    const r = s.pipeline.find((x) => x.status === st)
    return {
      key: `s-${st}`,
      label: CASE_STATUS[st].label,
      value: r?.count ?? 0,
      hint: usd(r?.value ?? 0),
      color: CASE_STATUS[st].color,
      action: () => show('all', { status: st }),
    }
  })
  return [
    {
      key: 'total',
      label: isReturns.value ? 'Units to return' : 'Units lost / damaged',
      value: s.totalUnits,
      hint: 'Total',
      color: 'neutral' as const,
      action: () => show('all'),
    },
    ...disp,
    ...stat,
  ]
})
const TEXT: Record<string, string> = {
  success: 'text-success',
  warning: 'text-warning',
  error: 'text-error',
  info: 'text-info',
  neutral: 'text-highlighted',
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
      action: () => show('open', { status: 'case_opened' }),
      help: 'Case open or "Wait for 60 days": filed with Seller Support, waiting for Amazon',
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

const reportLabel = (i: MoneyBackItem) =>
  !i.inLatestReport
    ? 'Not in latest report'
    : i.reportStatus?.startsWith('Missing')
      ? 'Refund possible'
      : (i.reportStatus ?? '')
const setStatus = (i: MoneyBackItem, v: MoneyBackCaseStatus) =>
  v && v !== i.caseStatus && inlineSave(i, { caseStatus: v })
const setDisposition = (i: MoneyBackItem, v: MoneyBackDisposition) =>
  v && v !== i.disposition && inlineSave(i, { disposition: v })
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

      <!-- Status totals (the sheet's header row) -->
      <div
        v-if="summary"
        class="card grid grid-cols-2 divide-default overflow-hidden sm:grid-cols-3 lg:grid-cols-6 [&>*]:border-default"
        role="list"
        aria-label="Status totals"
      >
        <button
          v-for="t in statusTotals"
          :key="t.key"
          type="button"
          role="listitem"
          class="flex flex-col gap-0.5 border-b border-e px-3 py-2.5 text-left transition hover:bg-elevated/60"
          :title="`${t.label}: ${t.hint}`"
          @click="t.action()"
        >
          <span class="truncate text-[11px] font-medium uppercase tracking-wide text-muted">{{
            t.label
          }}</span>
          <span class="text-lg font-semibold num" :class="TEXT[t.color]">{{
            formatNumber(t.value)
          }}</span>
          <span class="truncate text-[11px] text-dimmed num">{{ t.hint }}</span>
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
            class="w-56"
            aria-label="Reimbursement status"
          />
          <USelect
            v-model="disposition"
            :items="DISPOSITION_FILTER"
            value-key="value"
            size="sm"
            class="w-40"
            aria-label="Status (disposition)"
          />
          <USelect
            v-model="sort"
            :items="SORTS"
            value-key="value"
            size="sm"
            class="w-60"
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
                  <th v-if="isReturns" class="px-3 py-2 font-medium">Order ID</th>
                  <th class="min-w-60 px-3 py-2 font-medium">Product</th>
                  <th class="px-3 py-2 font-medium">Case ID</th>
                  <template v-if="isReturns">
                    <th class="px-3 py-2 text-right font-medium" title="Units to return / received">
                      Units
                    </th>
                    <th class="px-3 py-2 text-right font-medium">Refunded</th>
                    <th class="px-3 py-2 text-right font-medium" title="Days since claim">Days</th>
                    <th class="px-3 py-2 text-right font-medium">Reimb. cash</th>
                  </template>
                  <template v-else>
                    <th
                      class="px-3 py-2 text-right font-medium"
                      title="Lost / Damaged / Found / Reimbursed"
                    >
                      L / D / F / R
                    </th>
                    <th class="px-3 py-2 text-right font-medium">Missing</th>
                    <th class="px-3 py-2 font-medium">Last event</th>
                  </template>
                  <th class="px-3 py-2 text-right font-medium">Estimated</th>
                  <th class="min-w-48 px-3 py-2 font-medium">Reimbursement status</th>
                  <th class="min-w-36 px-3 py-2 font-medium">Status</th>
                  <th class="min-w-48 px-3 py-2 font-medium">Comments</th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="{ item: i, caseSpan, groupStart } in rows"
                  :key="i.id"
                  class="cursor-pointer border-t align-top hover:bg-elevated/40"
                  :class="[
                    groupStart ? 'border-t-2 border-dashed border-accented' : 'border-default',
                    i.inLatestReport ? '' : 'opacity-70',
                    selected.has(i.id) ? 'bg-primary/5' : '',
                  ]"
                  tabindex="0"
                  @click="openItem(i)"
                  @keydown.enter="openItem(i)"
                >
                  <td v-if="canImport" class="ps-4 py-2" @click.stop>
                    <UCheckbox
                      :model-value="selected.has(i.id)"
                      :aria-label="`Select claim ${i.orderId ?? i.product.asin ?? i.id}`"
                      @update:model-value="toggle(i.id)"
                    />
                  </td>
                  <td v-if="isReturns" class="whitespace-nowrap px-3 py-2">
                    <p class="font-medium text-highlighted num">{{ i.orderId }}</p>
                    <p class="text-xs text-muted num">
                      <MarketplaceFlag v-if="i.marketplace" :code="i.marketplace" />
                      ordered {{ i.orderDate ? formatDate(i.orderDate, 'DD MMM YY') : '—' }} ·
                      refund {{ i.refundDate ? formatDate(i.refundDate, 'DD MMM YY') : '—' }}
                    </p>
                  </td>
                  <td class="px-3 py-2">
                    <div class="flex gap-2">
                      <ProductImage
                        :src="i.product.image"
                        category="other"
                        :title="i.product.name"
                        size="xs"
                      />
                      <div class="min-w-0">
                        <p class="flex items-center gap-1 text-xs font-medium text-highlighted num">
                          <UIcon
                            :name="MATCH_ICON[i.product.match].icon"
                            class="size-3.5 shrink-0"
                            :class="MATCH_ICON[i.product.match].color"
                            :title="MATCH_ICON[i.product.match].label"
                          />
                          {{ i.product.asin ?? '—' }}
                          <span v-if="i.product.sku" class="font-normal text-muted"
                            >· {{ i.product.sku }}</span
                          >
                        </p>
                        <p class="line-clamp-1 max-w-72 text-xs text-muted" :title="i.product.name">
                          {{ i.product.catalogTitle ?? i.product.name }}
                        </p>
                      </div>
                    </div>
                  </td>
                  <td
                    v-if="caseSpan"
                    :rowspan="caseSpan"
                    class="whitespace-nowrap border-x border-default px-3 py-2 align-middle"
                    :class="i.caseId ? 'bg-elevated/30' : ''"
                  >
                    <template v-if="i.caseId">
                      <p class="font-medium text-primary num">{{ i.caseId }}</p>
                      <p v-if="caseSpan > 1" class="text-xs text-muted">
                        {{ plural(caseSpan, isReturns ? 'order' : 'claim') }}
                      </p>
                    </template>
                    <span v-else class="text-dimmed">—</span>
                  </td>
                  <template v-if="isReturns">
                    <td class="px-3 py-2 text-right num">
                      {{ i.unitsToReturn ?? '—' }}
                      <p class="text-xs text-dimmed">{{ i.unitsReceived ?? 0 }} back</p>
                    </td>
                    <td class="px-3 py-2 text-right num">{{ usd(i.refundedAmount, 2) }}</td>
                    <td
                      class="px-3 py-2 text-right num"
                      :class="(i.daysSinceClaim ?? 0) >= 90 ? 'text-error' : ''"
                    >
                      {{ i.daysSinceClaim ?? '—' }}
                    </td>
                    <td class="px-3 py-2 text-right num">
                      {{ i.reimbursedCash ? usd(i.reimbursedCash, 2) : '—' }}
                    </td>
                  </template>
                  <template v-else>
                    <td class="whitespace-nowrap px-3 py-2 text-right num">
                      {{ i.units?.lost ?? 0 }} / {{ i.units?.damaged ?? 0 }} /
                      {{ i.units?.found ?? 0 }} / {{ i.units?.reimbursed ?? 0 }}
                    </td>
                    <td class="px-3 py-2 text-right font-medium num">
                      {{ i.units?.missing ?? '—' }}
                    </td>
                    <td class="whitespace-nowrap px-3 py-2 num">
                      {{ i.lastEventDate ? formatDate(i.lastEventDate, 'DD MMM YY') : '—' }}
                      <p class="text-xs text-dimmed">
                        {{ plural(i.events.length, 'transaction') }}
                      </p>
                    </td>
                  </template>
                  <td class="px-3 py-2 text-right num">
                    <span class="font-medium">{{
                      i.estimatedAmount === null ? '—' : usd(i.estimatedAmount, 2)
                    }}</span>
                    <p class="text-xs" :class="i.inLatestReport ? 'text-dimmed' : 'text-warning'">
                      {{ reportLabel(i) }}
                    </p>
                  </td>
                  <td class="px-3 py-2" @click.stop>
                    <USelect
                      v-if="canImport"
                      :model-value="i.caseStatus"
                      :items="statusItems(i.caseStatus)"
                      value-key="value"
                      size="xs"
                      variant="soft"
                      :color="CASE_STATUS[i.caseStatus].color"
                      :icon="CASE_STATUS[i.caseStatus].icon"
                      :loading="saving.has(i.id)"
                      class="w-48"
                      :aria-label="`Reimbursement status of ${i.orderId ?? i.product.asin}`"
                      @update:model-value="(v) => setStatus(i, v as MoneyBackCaseStatus)"
                    />
                    <UBadge
                      v-else
                      size="sm"
                      variant="subtle"
                      :color="CASE_STATUS[i.caseStatus].color"
                      :icon="CASE_STATUS[i.caseStatus].icon"
                      :label="CASE_STATUS[i.caseStatus].label"
                    />
                    <p v-if="i.reimbursedAmount !== null" class="mt-1 text-xs text-success num">
                      {{ usd(i.reimbursedAmount, 2) }} back
                    </p>
                  </td>
                  <td class="px-3 py-2" @click.stop>
                    <USelect
                      v-if="canImport"
                      :model-value="i.disposition ?? undefined"
                      :items="DISPOSITION_ITEMS"
                      value-key="value"
                      placeholder="Set status"
                      size="xs"
                      variant="soft"
                      :color="i.disposition ? DISPOSITION[i.disposition].color : 'neutral'"
                      class="w-36"
                      :aria-label="`Status of ${i.orderId ?? i.product.asin}`"
                      @update:model-value="(v) => setDisposition(i, v as MoneyBackDisposition)"
                    />
                    <UBadge
                      v-else-if="i.disposition"
                      size="sm"
                      variant="subtle"
                      :color="DISPOSITION[i.disposition].color"
                      :label="DISPOSITION[i.disposition].label"
                    />
                    <span v-else class="text-dimmed">—</span>
                  </td>
                  <td class="px-3 py-2">
                    <p
                      v-if="i.comments"
                      class="line-clamp-2 max-w-64 text-xs text-muted"
                      :title="i.comments"
                    >
                      {{ i.comments }}
                    </p>
                    <span v-else class="text-xs text-dimmed">—</span>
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
          <UFormField label="Reimbursement status">
            <USelect
              v-model="bulk.caseStatus"
              :items="BULK_STATUS_ITEMS"
              value-key="value"
              class="w-full"
            />
          </UFormField>
          <UFormField label="Status (disposition)">
            <USelect
              v-model="bulk.disposition"
              :items="BULK_DISPOSITION_ITEMS"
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
