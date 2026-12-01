<script setup lang="ts">
/**
 * The month in the layout of the team's "Product Performance" Google Sheet: a banner per
 * period with colour-coded columns (forecast grey, last year purple, previous days green,
 * changes amber, actuals lime), an account block and one block per parent ASIN.
 *
 * Per period, in the sheet's order (1 Dec 2026): previous days, WoW % Δ, prediction ★, actual vs
 * forecast, actual, YoY % Δ, same period last year (and the plan's target on the account block).
 * WoW / YoY compare the prediction until the period is complete ("proj"), then the actual; actual
 * vs forecast stays empty until then. Only the active parent list's parents are shown when set.
 */
import type {
  TargetBreakdownBlock,
  TargetBreakdownMetricDef,
  TargetBreakdownParent,
  TargetBreakdownResponse,
  TargetBreakdownValues,
  TargetFeedbackSlot,
} from '~/types/api'
import type { BreakdownCell } from './TargetBreakdownBar.vue'

const props = defineProps<{ data: TargetBreakdownResponse }>()
const emit = defineEmits<{ changed: [] }>()

type Tone = 'forecast' | 'ly' | 'prev' | 'change' | 'actual' | 'check' | 'target'
interface Column {
  key: string
  group: string
  label: string
  /** Second header line: the dates the column covers */
  dates: string
  tone: Tone
  first?: boolean
  accountOnly?: boolean
  cell: (block: TargetBreakdownBlock, def: TargetBreakdownMetricDef) => BreakdownCell
}

/**
 * Column colours, readable in light and dark mode. Header tints are inset shadows over an
 * opaque background so the sticky header hides the rows scrolling under it.
 */
const TONE: Record<Tone, { head: string; sub: string; body: string }> = {
  forecast: {
    head: 'rgb(100 116 139 / 0.22)',
    sub: 'rgb(100 116 139 / 0.34)',
    body: 'bg-slate-500/8',
  },
  ly: { head: 'rgb(139 92 246 / 0.25)', sub: 'rgb(139 92 246 / 0.38)', body: 'bg-violet-500/8' },
  prev: {
    head: 'rgb(16 185 129 / 0.2)',
    sub: 'rgb(16 185 129 / 0.32)',
    body: 'bg-emerald-500/6',
  },
  change: {
    head: 'rgb(251 191 36 / 0.3)',
    sub: 'rgb(251 191 36 / 0.42)',
    body: 'bg-amber-400/8',
  },
  actual: {
    head: 'rgb(163 230 53 / 0.28)',
    sub: 'rgb(163 230 53 / 0.4)',
    body: 'bg-lime-400/10',
  },
  check: { head: 'rgb(148 163 184 / 0.12)', sub: 'rgb(148 163 184 / 0.24)', body: '' },
  target: {
    head: 'rgb(14 165 233 / 0.2)',
    sub: 'rgb(14 165 233 / 0.32)',
    body: 'bg-sky-500/6',
  },
}
const tint = (rgba: string) => ({ boxShadow: `inset 0 0 0 100vmax ${rgba}` })

const ORDINAL = ['1st', '2nd', '3rd', '4th', '5th', '6th']
const day = (d: string) => formatDate(d, 'DD MMM')
const span = (from: string, to: string) => `${day(from)} – ${formatDate(to, 'DD MMM YYYY')}`

function fmt(def: TargetBreakdownMetricDef, v: number | null | undefined): string {
  if (v === null || v === undefined) return '—'
  if (def.kind === 'ratio') return formatPercent(v, 2)
  if (def.kind === 'count') return formatNumber(v)
  return formatMoney(def.cost && v !== 0 ? -v : v, props.data.currency, 2)
}

/**
 * WoW / YoY change. Until the period is complete it compares the prediction, marked "proj"
 * (the sheet's "with Actual / Proj").
 */
function change(
  def: TargetBreakdownMetricDef,
  c: number | null | undefined,
  basis: 'actual' | 'prediction' | null = 'actual',
): BreakdownCell {
  if (c === null || c === undefined) return { text: '—', cls: 'text-dimmed' }
  const text =
    (def.kind === 'ratio' ? formatPoints(c) : formatPercent(c, 1, { signed: true })) +
    (basis === 'prediction' ? ' proj' : '')
  if (Math.abs(c) < 0.0005) return { text, cls: 'text-muted' }
  const good = def.direction === 'higher' ? c > 0 : c < 0
  return {
    text,
    cls: good ? 'text-(--metric-positive) font-medium' : 'text-(--metric-negative) font-medium',
  }
}

/** Actual vs forecast, filled once the period is complete: at or beyond the prediction is good */
function versus(def: TargetBreakdownMetricDef, r: number | null | undefined): BreakdownCell {
  if (r === null || r === undefined) return { text: '', cls: 'text-dimmed' }
  const good = def.direction === 'higher' ? r >= 0.97 : r <= 1.03
  return { text: formatPercent(r, 1), bar: r, good }
}

const addDays = (d: string, n: number) => {
  const t = new Date(`${d}T00:00:00Z`)
  t.setUTCDate(t.getUTCDate() + n)
  return t.toISOString().slice(0, 10)
}
const days = (from: string, to: string) =>
  Math.round((Date.parse(`${to}T00:00:00Z`) - Date.parse(`${from}T00:00:00Z`)) / 86400000) + 1

const val = (
  def: TargetBreakdownMetricDef,
  v: TargetBreakdownValues | null | undefined,
): BreakdownCell => (v ? { text: fmt(def, v[def.key]) } : { text: '—', cls: 'text-dimmed' })

const bold = (c: BreakdownCell): BreakdownCell => ({
  ...c,
  cls: c.cls ?? 'font-semibold text-highlighted',
})

const targets = computed(() => props.data.account.targets)

const columns = computed<Column[]>(() => {
  const cols: Column[] = []
  props.data.periods.forEach((p, i) => {
    const group = `p${p.number}`
    const at = (b: TargetBreakdownBlock) => b.periods[i]!
    const complete = p.state === 'completed'
    // The previous window's end is only sent once it has elapsed: its dates are known anyway
    const prevTo = p.previous.to ?? addDays(p.start, -1)
    // The sheet's layout: Previous · WoW · Prediction · Actual vs Forecast · Actual · YoY · Same period LY
    cols.push(
      {
        key: `${group}-prev`,
        group,
        label: `Previous ${days(p.previous.from, prevTo)} Days`,
        dates: span(p.previous.from, prevTo),
        tone: 'prev',
        first: true,
        cell: (b, d) => val(d, at(b).previous),
      },
      {
        key: `${group}-wow`,
        group,
        label: 'WoW % Δ',
        dates: 'with Actual / Proj',
        tone: 'change',
        cell: (b, d) => change(d, at(b).wow?.[d.key], at(b).basis),
      },
      {
        key: `${group}-forecast`,
        group,
        label: 'Prediction ★',
        dates: span(p.start, p.end),
        tone: 'forecast',
        cell: (b, d) => val(d, at(b).forecast),
      },
      {
        key: `${group}-vs`,
        group,
        label: 'Actual vs. Forecast (%)',
        dates: complete ? 'Actual ÷ prediction' : 'Once the period is complete',
        tone: 'change',
        cell: (b, d) => versus(d, at(b).vsForecast?.[d.key]),
      },
      {
        key: `${group}-actual`,
        group,
        label: `Actual ${p.days} Days`,
        dates:
          complete || !p.elapsedDays
            ? span(p.start, p.end)
            : `${span(p.start, p.end)} · ${p.elapsedDays} of ${p.days} days`,
        tone: 'actual',
        cell: (b, d) => bold(val(d, at(b).actual)),
      },
      {
        key: `${group}-yoy`,
        group,
        label: 'YoY % Δ',
        dates: 'with Actual / Proj',
        tone: 'change',
        cell: (b, d) => change(d, at(b).yoy?.[d.key], at(b).basis),
      },
      {
        key: `${group}-ly`,
        group,
        label: 'Same Period Last Year',
        dates: span(p.ly.from, p.ly.to),
        tone: 'ly',
        cell: (b, d) => val(d, at(b).ly),
      },
    )
    const tgt = targets.value?.periods[String(p.number)]
    if (tgt && Object.keys(tgt).length) {
      cols.push({
        key: `${group}-target`,
        group,
        label: 'Target',
        dates: 'Account plan',
        tone: 'target',
        accountOnly: true,
        cell: (_b, d) => ({ text: fmt(d, tgt[d.key]) }),
      })
    }
  })

  const monthName = formatDate(`${props.data.month}-01`, 'MMMM')
  const year = Number(props.data.month.slice(0, 4))
  const monthDays = props.data.periods.reduce((n, p) => n + p.days, 0)
  const elapsed = props.data.periods.reduce((n, p) => n + p.elapsedDays, 0)
  cols.push(
    {
      key: 'm-ly',
      group: 'month',
      label: `${monthName} ${year - 1}`,
      dates: 'Total',
      tone: 'ly',
      first: true,
      cell: (b, d) => val(d, b.month.ly),
    },
    {
      key: 'm-forecast',
      group: 'month',
      label: 'Prediction ★',
      dates: `${monthName} ${year}`,
      tone: 'forecast',
      cell: (b, d) => bold(val(d, b.month.forecast)),
    },
    {
      key: 'm-actual',
      group: 'month',
      label: `${monthName} ${year}`,
      dates: props.data.asOf ? `To date (${day(props.data.asOf)})` : 'To date',
      tone: 'actual',
      cell: (b, d) => bold(val(d, b.month.actual)),
    },
    {
      key: 'm-vs',
      group: 'month',
      label: 'Actual vs. Forecast (%)',
      dates: elapsed >= monthDays ? 'Actual ÷ prediction' : `${elapsed} of ${monthDays} days`,
      tone: 'change',
      cell: (b, d) => versus(d, b.month.vsForecast?.[d.key]),
    },
    {
      key: 'm-yoy',
      group: 'month',
      label: 'YoY % Δ',
      dates: 'with Actual / Proj',
      tone: 'change',
      cell: (b, d) => change(d, b.month.yoy?.[d.key], b.month.basis),
    },
  )
  const mt = targets.value?.month
  if (mt && Object.keys(mt).length) {
    cols.push(
      {
        key: 'm-target',
        group: 'month',
        label: 'Target',
        dates: 'Account plan',
        tone: 'target',
        accountOnly: true,
        cell: (_b, d) => bold({ text: fmt(d, mt[d.key]) }),
      },
      {
        key: 'm-diff',
        group: 'month',
        label: 'Diff',
        dates: 'Target − Forecast',
        tone: 'target',
        accountOnly: true,
        cell: (b, d) => {
          const t = mt[d.key]
          const f = b.month.forecast?.[d.key]
          if (t === null || t === undefined || f === null || f === undefined)
            return { text: '—', cls: 'text-dimmed' }
          const diff = t - f
          if (d.kind === 'ratio') return { text: formatPoints(diff) }
          return {
            text:
              d.kind === 'money' ? formatMoney(diff, props.data.currency, 0) : formatNumber(diff),
            cls: diff > 0 ? 'text-(--metric-negative)' : 'text-(--metric-positive)',
          }
        },
      },
    )
  }
  return cols
})

/* ── Feedback (BD team and client) ── */
function slotFor(parent: string | null, period: number): TargetFeedbackSlot | null {
  const per = period || null
  return props.data.feedback.find((f) => f.parent === parent && f.period === per) ?? null
}
const feedbackOpen = ref(false)
const feedbackTarget = ref<{ parent: string | null; period: number; title: string }>({
  parent: null,
  period: 0,
  title: '',
})
function openFeedback(parent: string | null, period: number, name: string) {
  const i = props.data.periods.findIndex((x) => x.number === period)
  const p = props.data.periods[i]
  const when = p
    ? `${ORDINAL[i] ?? `${i + 1}th`} ${p.days} Days (${span(p.start, p.end)})`
    : formatDate(`${props.data.month}-01`, 'MMMM YYYY')
  feedbackTarget.value = { parent, period, title: `${name} · ${when}` }
  feedbackOpen.value = true
}

/* ── One view at a time: a period or the month, with previous / next ── */
function groupLabel(group: string): { label: string; sub: string; range: string } {
  const i = props.data.periods.findIndex((x) => `p${x.number}` === group)
  const p = props.data.periods[i]
  return p
    ? {
        label: `${ORDINAL[i] ?? `${i + 1}th`} ${p.days} Days`,
        sub: PERIOD_STATE_LABEL[p.state],
        range: span(p.start, p.end),
      }
    : {
        label: `${formatDate(`${props.data.month}-01`, 'MMMM YYYY')} Total`,
        sub: 'Month',
        range: span(
          `${props.data.month}-01`,
          props.data.periods.at(-1)?.end ?? `${props.data.month}-28`,
        ),
      }
}
const views = computed(() => [...new Set(columns.value.map((c) => c.group))])
/** Opens on the period in progress (or the latest one with data), else the month */
function defaultView(): string {
  const ps = props.data.periods
  const current =
    ps.find((p) => p.state === 'in_progress') ??
    [...ps].reverse().find((p) => p.state === 'completed' || p.state === 'awaiting_data')
  return current ? `p${current.number}` : 'p1'
}
const view = ref(defaultView())
watch(
  () => props.data.month,
  () => (view.value = defaultView()),
)
const viewIndex = computed(() => Math.max(0, views.value.indexOf(view.value)))
const step = (d: number) => {
  const next = views.value[viewIndex.value + d]
  if (next) view.value = next
}
const viewItems = computed(() => views.value.map((g) => ({ value: g, label: groupLabel(g).label })))
const shown = computed(() => columns.value.filter((c) => c.group === view.value))
/** Period number of the view on screen (0 = the month), for its feedback */
const viewPeriod = computed(() => (view.value === 'month' ? 0 : Number(view.value.slice(1))))

/** Banner row: the shown period (or month) as one green band */
const banners = computed(() => {
  const out: { key: string; label: string; sub: string; span: number }[] = []
  for (const c of shown.value) {
    const last = out[out.length - 1]
    if (last?.key === c.group) {
      last.span++
      continue
    }
    const i = props.data.periods.findIndex((x) => `p${x.number}` === c.group)
    const p = props.data.periods[i]
    out.push({
      key: c.group,
      label: p
        ? `${ORDINAL[i] ?? `${i + 1}th`} ${p.days} Days`
        : `${formatDate(`${props.data.month}-01`, 'MMMM YYYY')} Total`,
      sub: p ? PERIOD_STATE_LABEL[p.state] : 'Month',
      span: 1,
    })
  }
  return out
})

const accountDefs = computed(() => props.data.metrics)
const parentDefs = computed(() => props.data.metrics.filter((m) => !m.accountOnly))

const search = ref('')
const parents = computed<TargetBreakdownParent[]>(() => {
  const q = search.value.trim().toLowerCase()
  return q
    ? props.data.parents.filter(
        (p) => p.title.toLowerCase().includes(q) || p.asin.toLowerCase().includes(q),
      )
    : props.data.parents
})

const monthTitle = computed(() => formatDate(`${props.data.month}-01`, 'MMMM YYYY').toUpperCase())

/* ── Active parent list: only these parents are shown, and the account is their total ── */
const { data: activeList, refresh: refreshActive } = useReportParents()
const parentsOpen = ref(false)
const canEditParents = useCan('feeder.products')
function onParentsSaved() {
  refreshActive()
  emit('changed')
}

const LEGEND = [
  ['Prediction', 'bg-slate-500/40'],
  ['Last year', 'bg-violet-500/40'],
  ['Previous days', 'bg-emerald-500/40'],
  ['Actual', 'bg-lime-400/50'],
  ['Change', 'bg-amber-400/50'],
] as const

// Frozen columns A (product) and B (metric) on wide screens
const COL_A = 'lg:sticky lg:left-0 w-52 min-w-52 max-w-52'
const COL_B = 'lg:sticky lg:left-52 w-32 min-w-32'
const frozen = 'z-10 bg-default border-r border-b border-default'
const cellCls = (c: Column) => [
  'text-right num px-2 py-1 whitespace-nowrap border-b border-default',
  c.first ? 'border-l-2 border-l-accented' : '',
  TONE[c.tone].body,
]
</script>

<template>
  <div class="flex flex-col gap-3">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <UInput
        v-model="search"
        icon="i-lucide-search"
        size="sm"
        placeholder="Search product or ASIN"
        class="w-64"
        aria-label="Search parents"
      />
      <div class="flex flex-wrap items-center gap-3 text-xs text-muted">
        <UButton
          color="neutral"
          variant="outline"
          size="xs"
          icon="i-lucide-list-filter"
          :label="data.activeParents ? `Active parents (${data.activeParents})` : 'Active parents'"
          @click="parentsOpen = true"
        />
        <span>{{ plural(parents.length, 'parent') }}</span>
        <span v-for="[label, color] in LEGEND" :key="label" class="inline-flex items-center gap-1"
          ><span class="size-2.5 rounded-sm" :class="color" />{{ label }}</span
        >
      </div>
    </div>

    <!-- Period navigation -->
    <div class="flex flex-wrap items-center gap-2" role="group" aria-label="Period shown">
      <UButton
        icon="i-lucide-chevron-left"
        color="neutral"
        variant="outline"
        size="sm"
        :disabled="viewIndex === 0"
        aria-label="Show the previous period"
        @click="step(-1)"
      />
      <UTabs
        v-model="view"
        :items="viewItems"
        :content="false"
        size="sm"
        variant="pill"
        class="w-auto"
      />
      <UButton
        icon="i-lucide-chevron-right"
        color="neutral"
        variant="outline"
        size="sm"
        :disabled="viewIndex === views.length - 1"
        aria-label="Show the next period"
        @click="step(1)"
      />
      <span class="text-sm text-muted num">
        {{ groupLabel(view).range }} · {{ groupLabel(view).sub }}
      </span>
    </div>

    <UAlert
      v-if="!data.hasForecast"
      color="neutral"
      variant="subtle"
      icon="i-lucide-sparkles"
      title="No forecasts for this month yet"
      description="The Forecast ★ and Actual vs Forecast columns fill in once parent forecasts are set for this month and marketplace scope."
    />

    <div class="card p-0 overflow-auto max-h-[calc(100vh-11rem)]">
      <table class="w-full text-xs border-separate border-spacing-0">
        <caption class="sr-only">
          Account and parent ASIN performance by period: forecast, actual, previous days and last
          year
        </caption>
        <thead class="sticky top-0 z-20">
          <tr>
            <th
              colspan="2"
              rowspan="3"
              class="lg:sticky lg:left-0 z-30 bg-default border-r border-b border-default px-3 pb-2 text-left align-bottom"
            >
              <span class="text-sm font-semibold text-highlighted">Metrics</span>
            </th>
            <th
              v-for="b in banners"
              :key="b.key"
              scope="colgroup"
              :colspan="b.span"
              class="border-l-2 border-l-accented bg-green-600 text-white px-3 py-1.5 text-sm font-bold text-left whitespace-nowrap"
            >
              {{ b.label }}
              <span class="ml-1 text-xs font-medium opacity-85">· {{ b.sub }}</span>
            </th>
          </tr>
          <tr>
            <th
              v-for="c in shown"
              :key="c.key"
              scope="col"
              class="bg-default px-2 py-1.5 font-semibold text-highlighted text-center leading-tight min-w-20 border-b border-default"
              :class="c.first ? 'border-l-2 border-l-accented' : ''"
              :style="tint(TONE[c.tone].head)"
            >
              {{ c.label }}
            </th>
          </tr>
          <tr>
            <th
              v-for="c in shown"
              :key="c.key"
              scope="col"
              class="bg-default px-2 py-1 font-medium text-default text-center leading-tight border-b border-default"
              :class="c.first ? 'border-l-2 border-l-accented' : ''"
              :style="tint(TONE[c.tone].sub)"
            >
              {{ c.dates }}
            </th>
          </tr>
        </thead>

        <!-- Account block -->
        <tbody>
          <tr v-for="(def, r) in accountDefs" :key="def.key" class="hover:brightness-95">
            <th
              v-if="r === 0"
              scope="rowgroup"
              :rowspan="accountDefs.length"
              :class="[
                COL_A,
                'z-10 border-r border-r-default border-b-2 border-b-accented bg-amber-50 dark:bg-amber-950 px-3 py-4 text-center align-top',
              ]"
            >
              <p class="text-sm font-bold text-highlighted leading-tight">{{ monthTitle }}</p>
              <p class="text-xs font-semibold text-highlighted">FORECAST vs ACTUAL</p>
              <p class="mt-2 text-xs font-normal text-muted">
                Account total ·
                {{
                  data.accountSource === 'active_parents'
                    ? `${data.activeParents} active parents`
                    : data.accountSource === 'imported'
                      ? 'imported marketplace totals'
                      : 'all products'
                }}
              </p>
              <p class="mt-1 text-xs font-normal text-muted">
                Prediction = sum of the parent forecasts
              </p>
              <div class="mt-4 text-left font-normal">
                <TargetFeedbackCell
                  :entry="slotFor(null, viewPeriod)"
                  @open="openFeedback(null, viewPeriod, 'Account total')"
                />
              </div>
            </th>
            <th
              scope="row"
              :class="[
                COL_B,
                frozen,
                'text-left font-semibold text-highlighted px-3 py-1',
                r === accountDefs.length - 1 ? 'border-b-2 border-b-accented' : '',
              ]"
            >
              {{ def.label }}
            </th>
            <td
              v-for="c in shown"
              :key="c.key"
              :class="[
                cellCls(c),
                c.cell(data.account, def).cls,
                r === accountDefs.length - 1 ? 'border-b-2 border-b-accented' : '',
              ]"
            >
              <TargetBreakdownBar :cell="c.cell(data.account, def)" />
            </td>
          </tr>
        </tbody>

        <!-- Parent header -->
        <tbody>
          <tr>
            <th
              scope="col"
              :class="[COL_A, 'z-10 bg-cyan-700 text-white px-3 py-2 text-left font-semibold']"
            >
              Product · ASIN · Stock
            </th>
            <th
              scope="col"
              :class="[COL_B, 'z-10 bg-cyan-700 text-white px-3 py-2 text-left font-semibold']"
            >
              Metrics
            </th>
            <th
              :colspan="shown.length"
              scope="colgroup"
              class="bg-cyan-700/90 text-white px-3 py-2 text-left text-sm font-bold tracking-wide"
            >
              PARENT DATA
            </th>
          </tr>
        </tbody>

        <!-- One block per parent -->
        <tbody v-for="p in parents" :key="p.key">
          <tr v-for="(def, r) in parentDefs" :key="def.key" class="hover:brightness-95">
            <td
              v-if="r === 0"
              :rowspan="parentDefs.length"
              :class="[COL_A, frozen, 'border-b-2 border-b-accented p-3 align-top']"
            >
              <div class="flex flex-col gap-2">
                <img
                  v-if="p.imageUrl"
                  :src="p.imageUrl"
                  :alt="p.title"
                  class="size-20 rounded-md object-contain bg-white border border-default"
                  loading="lazy"
                />
                <div
                  v-else
                  class="size-20 rounded-md bg-elevated grid place-items-center text-dimmed"
                >
                  <UIcon name="i-lucide-package" class="size-7" />
                </div>
                <p
                  class="text-xs font-semibold text-highlighted whitespace-normal line-clamp-4"
                  :title="p.title"
                >
                  {{ p.title }}
                </p>
                <dl class="grid grid-cols-[auto_1fr] gap-x-2 gap-y-0.5 text-xs">
                  <dt class="text-muted">ASIN</dt>
                  <dd class="font-mono text-default">{{ p.asin }}</dd>
                  <dt class="text-muted">Stock</dt>
                  <dd class="num font-semibold text-default">
                    {{ p.stock === null ? '—' : formatNumber(p.stock) }}
                  </dd>
                  <template v-if="p.childCount">
                    <dt class="text-muted">Children</dt>
                    <dd class="num text-default">{{ p.childCount }}</dd>
                  </template>
                </dl>
                <div class="mt-1 border-t border-default pt-2">
                  <TargetFeedbackCell
                    :entry="slotFor(p.key, viewPeriod)"
                    @open="openFeedback(p.key, viewPeriod, p.title)"
                  />
                </div>
              </div>
            </td>
            <th
              scope="row"
              :class="[
                COL_B,
                frozen,
                'text-left font-semibold text-highlighted px-3 py-1',
                r === parentDefs.length - 1 ? 'border-b-2 border-b-accented' : '',
              ]"
            >
              {{ def.label }}
            </th>
            <td
              v-for="c in shown"
              :key="c.key"
              :class="[
                cellCls(c),
                c.accountOnly ? '' : c.cell(p, def).cls,
                r === parentDefs.length - 1 ? 'border-b-2 border-b-accented' : '',
              ]"
            >
              <TargetBreakdownBar v-if="!c.accountOnly" :cell="c.cell(p, def)" />
            </td>
          </tr>
        </tbody>
      </table>

      <div v-if="!parents.length" class="p-6">
        <EmptyState
          icon="i-lucide-package-search"
          :title="search ? 'No parent matches your search' : 'No products in this marketplace'"
          :description="
            search
              ? 'Try another product name or ASIN.'
              : 'Add products to the catalog (Data Feeder › Import › Products) to get parent blocks.'
          "
        />
      </div>
    </div>

    <ActiveParentsModal
      v-model:open="parentsOpen"
      :parents="activeList?.items ?? []"
      :can-edit="canEditParents"
      @saved="onParentsSaved"
    />

    <TargetFeedbackModal
      v-model:open="feedbackOpen"
      :title="feedbackTarget.title"
      :parent="feedbackTarget.parent"
      :period="feedbackTarget.period || null"
      :entry="slotFor(feedbackTarget.parent, feedbackTarget.period)"
      :side="data.feedbackSide"
      :marketplace="data.marketplace"
      :month="data.month"
      @saved="emit('changed')"
    />
  </div>
</template>
