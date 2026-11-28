<script setup lang="ts">
/**
 * Parent forecasts, the way the team's sheet makes them: each period's forecast is a base times
 * (1 + growth). Base: the same period last year, the days right before the month (scaled to the
 * period), or a monthly sales / PPC amount typed in (new products). Sales growth drives sales,
 * units and costs; PPC growth drives ad spend. Changes are previewed here and saved together.
 */
import type { TargetForecastBase, TargetForecastResponse, TargetForecastRow } from '~/types/api'

const props = defineProps<{ data: TargetForecastResponse; month: string }>()
const emit = defineEmits<{ saved: [data: TargetForecastResponse] }>()

const actions = useTargetActions()
const filters = useFiltersStore()
const toast = useToast()

interface Draft {
  base: TargetForecastBase
  /** Percent, as typed: 15 = +15 % */
  salesGrowth: number
  adGrowth: number
  manualSales: number | null
  manualAdSpend: number | null
}

const BASES = computed(() => [
  {
    value: 'ly',
    label: `Same period LY`,
  },
  {
    value: 'previous',
    label: `Previous ${props.data.periods[0]?.days ?? 10} days`,
  },
  { value: 'manual', label: 'Amount typed in' },
])

const pct = (v: number) => Math.round(v * 10000) / 100

function initial(r: TargetForecastRow): Draft {
  if (r.setting)
    return {
      base: r.setting.base,
      salesGrowth: pct(r.setting.salesGrowth),
      adGrowth: pct(r.setting.adGrowth),
      manualSales: r.setting.manualSales,
      manualAdSpend: r.setting.manualAdSpend,
    }
  const base: TargetForecastBase =
    r.base.ly.sales > 0 ? 'ly' : r.base.previous.sales > 0 ? 'previous' : 'manual'
  return { base, salesGrowth: 0, adGrowth: 0, manualSales: null, manualAdSpend: null }
}

const drafts = ref<Record<string, Draft>>({})
/** Parents ticked for the bulk apply */
const selected = ref(new Set<string>())
const touched = ref(new Set<string>())
watch(
  () => props.data,
  () => {
    drafts.value = Object.fromEntries(props.data.parents.map((r) => [r.key, initial(r)]))
    touched.value = new Set()
    selected.value = new Set()
  },
  { immediate: true },
)

function touch(key: string) {
  touched.value = new Set(touched.value).add(key)
}

/** Month forecast a draft gives: base × (1 + growth), or the typed-in amounts */
function preview(r: TargetForecastRow): { sales: number; adSpend: number } | null {
  const d = drafts.value[r.key]
  if (!d) return null
  if (!touched.value.has(r.key) && !r.setting) return r.forecast
  if (d.base === 'manual') {
    if (d.manualSales === null) return null
    return { sales: d.manualSales, adSpend: d.manualAdSpend ?? 0 }
  }
  const b = r.base[d.base]
  return {
    sales: b.sales * (1 + (Number(d.salesGrowth) || 0) / 100),
    adSpend: b.adSpend * (1 + (Number(d.adGrowth) || 0) / 100),
  }
}

// Search, selection and bulk apply
const search = ref('')
const rows = computed(() => {
  const q = search.value.trim().toLowerCase()
  return q
    ? props.data.parents.filter(
        (r) => r.title.toLowerCase().includes(q) || r.asin.toLowerCase().includes(q),
      )
    : props.data.parents
})
const allSelected = computed(
  () => rows.value.length > 0 && rows.value.every((r) => selected.value.has(r.key)),
)
function toggleAll() {
  selected.value = allSelected.value ? new Set() : new Set(rows.value.map((r) => r.key))
}
function toggle(key: string) {
  const s = new Set(selected.value)
  if (s.has(key)) s.delete(key)
  else s.add(key)
  selected.value = s
}

const bulk = reactive<{ base: TargetForecastBase | 'keep'; salesGrowth: number; adGrowth: number }>(
  {
    base: 'keep',
    salesGrowth: 10,
    adGrowth: 5,
  },
)
const bulkBases = computed(() => [{ value: 'keep', label: 'Keep each base' }, ...BASES.value])
function applyBulk() {
  const keys = selected.value.size ? [...selected.value] : rows.value.map((r) => r.key)
  for (const key of keys) {
    const d = drafts.value[key]
    if (!d) continue
    if (bulk.base !== 'keep') d.base = bulk.base
    d.salesGrowth = Number(bulk.salesGrowth) || 0
    d.adGrowth = Number(bulk.adGrowth) || 0
    touch(key)
  }
}

const changed = computed(() => props.data.parents.filter((r) => touched.value.has(r.key)))
const invalid = computed(() =>
  changed.value.some((r) => {
    const d = drafts.value[r.key]!
    if (d.base === 'manual') return d.manualSales === null || d.manualSales < 0
    return d.salesGrowth < -90 || d.salesGrowth > 500 || d.adGrowth < -90 || d.adGrowth > 500
  }),
)

const totals = computed(() => {
  let sales = 0
  let ad = 0
  let ly = 0
  for (const r of props.data.parents) {
    const p = preview(r)
    if (p) {
      sales += p.sales
      ad += p.adSpend
    }
    ly += r.base.ly.sales
  }
  return { sales, ad, ly }
})

const saving = ref(false)
async function save(remove?: TargetForecastRow) {
  if (saving.value) return
  saving.value = true
  try {
    const parents = remove
      ? [{ parent: remove.key, base: 'none' as const }]
      : changed.value.map((r) => {
          const d = drafts.value[r.key]!
          return {
            parent: r.key,
            base: d.base,
            salesGrowth: (Number(d.salesGrowth) || 0) / 100,
            adGrowth: (Number(d.adGrowth) || 0) / 100,
            manualSales: d.base === 'manual' ? d.manualSales : null,
            manualAdSpend: d.base === 'manual' ? (d.manualAdSpend ?? 0) : null,
          }
        })
    const res = await actions.saveForecasts({
      marketplace: filters.marketplace,
      month: props.month,
      parents,
    })
    toast.add({
      title: remove
        ? `Forecast removed for ${remove.title.slice(0, 40)}`
        : `Saved forecasts for ${plural(parents.length, 'parent')}`,
      color: 'success',
      icon: 'i-lucide-check',
    })
    emit('saved', res)
  } catch (e) {
    toast.add({ title: apiError(e).message, color: 'error', icon: 'i-lucide-circle-alert' })
  } finally {
    saving.value = false
  }
}

function reset() {
  drafts.value = Object.fromEntries(props.data.parents.map((r) => [r.key, initial(r)]))
  touched.value = new Set()
}

/** The month totals of the row's chosen base (none for typed-in amounts) */
const baseOf = (r: TargetForecastRow) => {
  const b = drafts.value[r.key]?.base
  return b === 'ly' || b === 'previous' ? r.base[b] : null
}

const money = (v: number | null | undefined) => formatMoney(v, props.data.currency, 0)
const STATUS: Record<string, { label: string; color: 'success' | 'neutral' | 'warning' | 'info' }> =
  {
    growth: { label: 'Saved', color: 'success' },
    manual: { label: 'Custom values', color: 'info' },
    demo: { label: 'Demo data', color: 'warning' },
  }
</script>

<template>
  <div class="flex flex-col gap-4">
    <UAlert
      color="neutral"
      variant="subtle"
      icon="i-lucide-info"
      title="Forecast = base × (1 + growth), for every period"
    >
      <template #description>
        Same period LY uses {{ formatDate(data.lyRange.from, 'MMM D') }} –
        {{ formatDate(data.lyRange.to, 'MMM D, YYYY') }}; previous days use
        {{ formatDate(data.previousRange.from, 'MMM D') }} –
        {{ formatDate(data.previousRange.to, 'MMM D') }} scaled to each period. Sales growth applies
        to sales, units and costs; PPC growth to ad spend. Typed-in amounts are split by days, with
        units and costs from last year's account ratios. The account forecast is the sum of the
        parents.
      </template>
    </UAlert>

    <!-- Bulk apply -->
    <div
      v-if="data.canEdit"
      class="card p-3 flex flex-wrap items-end gap-3"
      aria-label="Apply growth to several parents"
    >
      <UFormField label="Base" size="sm">
        <USelect v-model="bulk.base" :items="bulkBases" value-key="value" class="w-48" />
      </UFormField>
      <UFormField label="Sales growth %" size="sm">
        <UInputNumber v-model="bulk.salesGrowth" :min="-90" :max="500" :step="1" class="w-32" />
      </UFormField>
      <UFormField label="PPC growth %" size="sm">
        <UInputNumber v-model="bulk.adGrowth" :min="-90" :max="500" :step="1" class="w-32" />
      </UFormField>
      <UButton
        size="sm"
        color="neutral"
        variant="outline"
        icon="i-lucide-wand-sparkles"
        :label="
          selected.size ? `Apply to ${selected.size} selected` : `Apply to all ${rows.length} shown`
        "
        @click="applyBulk"
      />
      <div class="ms-auto flex items-center gap-2">
        <span v-if="changed.length" class="text-sm text-muted">{{
          plural(changed.length, 'unsaved change')
        }}</span>
        <UButton
          size="sm"
          color="neutral"
          variant="ghost"
          label="Reset"
          :disabled="!changed.length || saving"
          @click="reset"
        />
        <UButton
          size="sm"
          icon="i-lucide-save"
          label="Save forecasts"
          :loading="saving"
          :disabled="!changed.length || invalid"
          @click="save()"
        />
      </div>
    </div>

    <div class="flex flex-wrap items-center justify-between gap-2">
      <UInput
        v-model="search"
        icon="i-lucide-search"
        size="sm"
        placeholder="Search product or ASIN"
        class="w-64"
        aria-label="Search parents"
      />
      <p class="text-sm text-muted num">
        Forecast {{ money(totals.sales) }} sales · {{ money(totals.ad) }} PPC
        <template v-if="totals.sales > 0">
          · TACoS {{ formatPercent(totals.ad / totals.sales, 1) }}</template
        >
        <template v-if="totals.ly > 0">
          · {{ formatPercent(totals.sales / totals.ly - 1, 1, { signed: true }) }} vs last year
        </template>
      </p>
    </div>

    <div class="card p-0 overflow-auto max-h-[calc(100vh-14rem)]">
      <table class="w-full text-sm">
        <caption class="sr-only">
          Forecast settings per parent ASIN
        </caption>
        <thead class="sticky top-0 z-10 bg-default text-xs text-muted">
          <tr class="border-b border-default">
            <th v-if="data.canEdit" scope="col" class="w-10 px-3 py-2">
              <UCheckbox
                :model-value="allSelected"
                aria-label="Select all shown parents"
                @update:model-value="toggleAll"
              />
            </th>
            <th scope="col" class="px-3 py-2 text-left font-medium">Product</th>
            <th scope="col" class="px-3 py-2 text-left font-medium">Base</th>
            <th scope="col" class="px-3 py-2 text-right font-medium">Base sales</th>
            <th scope="col" class="px-3 py-2 text-right font-medium">Base PPC</th>
            <th scope="col" class="px-3 py-2 text-right font-medium">Sales growth</th>
            <th scope="col" class="px-3 py-2 text-right font-medium">PPC growth</th>
            <th scope="col" class="px-3 py-2 text-right font-medium">Forecast sales</th>
            <th scope="col" class="px-3 py-2 text-right font-medium">Forecast PPC</th>
            <th scope="col" class="px-3 py-2 text-right font-medium">TACoS</th>
            <th scope="col" class="px-3 py-2 text-left font-medium">Status</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-default">
          <tr v-for="r in rows" :key="r.key" :class="touched.has(r.key) ? 'bg-warning/5' : ''">
            <td v-if="data.canEdit" class="px-3 py-2">
              <UCheckbox
                :model-value="selected.has(r.key)"
                :aria-label="`Select ${r.title}`"
                @update:model-value="toggle(r.key)"
              />
            </td>
            <td class="px-3 py-2">
              <div class="flex items-center gap-2 min-w-64 max-w-96">
                <img
                  v-if="r.imageUrl"
                  :src="r.imageUrl"
                  alt=""
                  class="size-9 shrink-0 rounded object-contain bg-white border border-default"
                  loading="lazy"
                />
                <div v-else class="size-9 shrink-0 rounded bg-elevated grid place-items-center">
                  <UIcon name="i-lucide-package" class="size-4 text-dimmed" />
                </div>
                <div class="min-w-0">
                  <p class="truncate text-highlighted font-medium" :title="r.title">
                    {{ r.title }}
                  </p>
                  <p class="text-xs text-muted font-mono">{{ r.asin }}</p>
                </div>
              </div>
            </td>
            <template v-if="drafts[r.key]">
              <td class="px-3 py-2">
                <USelect
                  v-model="drafts[r.key]!.base"
                  :items="BASES"
                  value-key="value"
                  size="sm"
                  class="w-44"
                  :disabled="!data.canEdit"
                  :aria-label="`Forecast base for ${r.title}`"
                  @update:model-value="touch(r.key)"
                />
              </td>
              <template v-if="drafts[r.key]!.base === 'manual'">
                <td class="px-3 py-2 text-right">
                  <UInputNumber
                    v-model="drafts[r.key]!.manualSales"
                    :min="0"
                    :step="100"
                    size="sm"
                    class="w-32"
                    placeholder="Month sales"
                    :disabled="!data.canEdit"
                    :aria-label="`Monthly sales for ${r.title}`"
                    @update:model-value="touch(r.key)"
                  />
                </td>
                <td class="px-3 py-2 text-right">
                  <UInputNumber
                    v-model="drafts[r.key]!.manualAdSpend"
                    :min="0"
                    :step="50"
                    size="sm"
                    class="w-28"
                    placeholder="Month PPC"
                    :disabled="!data.canEdit"
                    :aria-label="`Monthly PPC for ${r.title}`"
                    @update:model-value="touch(r.key)"
                  />
                </td>
                <td class="px-3 py-2 text-right text-dimmed">—</td>
                <td class="px-3 py-2 text-right text-dimmed">—</td>
              </template>
              <template v-else>
                <td class="px-3 py-2 text-right num">
                  {{ money(baseOf(r)?.sales) }}
                </td>
                <td class="px-3 py-2 text-right num">
                  {{ money(baseOf(r)?.adSpend) }}
                </td>
                <td class="px-3 py-2 text-right">
                  <UInputNumber
                    v-model="drafts[r.key]!.salesGrowth"
                    :min="-90"
                    :max="500"
                    :step="1"
                    size="sm"
                    class="w-24"
                    :format-options="{ maximumFractionDigits: 2 }"
                    :disabled="!data.canEdit"
                    :aria-label="`Sales growth % for ${r.title}`"
                    @update:model-value="touch(r.key)"
                  />
                </td>
                <td class="px-3 py-2 text-right">
                  <UInputNumber
                    v-model="drafts[r.key]!.adGrowth"
                    :min="-90"
                    :max="500"
                    :step="1"
                    size="sm"
                    class="w-24"
                    :format-options="{ maximumFractionDigits: 2 }"
                    :disabled="!data.canEdit"
                    :aria-label="`PPC growth % for ${r.title}`"
                    @update:model-value="touch(r.key)"
                  />
                </td>
              </template>
              <td class="px-3 py-2 text-right num font-semibold text-highlighted">
                {{ preview(r) ? money(preview(r)!.sales) : '—' }}
              </td>
              <td class="px-3 py-2 text-right num">
                {{ preview(r) ? money(preview(r)!.adSpend) : '—' }}
              </td>
              <td class="px-3 py-2 text-right num">
                {{
                  preview(r) && preview(r)!.sales > 0
                    ? formatPercent(preview(r)!.adSpend / preview(r)!.sales, 1)
                    : '—'
                }}
              </td>
              <td class="px-3 py-2 whitespace-nowrap">
                <div class="flex items-center gap-1">
                  <UBadge
                    v-if="touched.has(r.key)"
                    size="sm"
                    color="warning"
                    variant="subtle"
                    label="Unsaved"
                  />
                  <UBadge
                    v-else-if="r.source"
                    size="sm"
                    :color="STATUS[r.source]?.color"
                    variant="subtle"
                    :label="STATUS[r.source]?.label"
                    :title="r.setting?.updatedBy ? `By ${r.setting.updatedBy}` : undefined"
                  />
                  <span v-else class="text-xs text-dimmed">Not set</span>
                  <UButton
                    v-if="data.canEdit && r.forecast && !touched.has(r.key)"
                    size="xs"
                    color="neutral"
                    variant="ghost"
                    icon="i-lucide-trash-2"
                    :aria-label="`Remove the forecast for ${r.title}`"
                    :disabled="saving"
                    @click="save(r)"
                  />
                </div>
              </td>
            </template>
          </tr>
        </tbody>
      </table>
      <div v-if="!rows.length" class="p-6">
        <EmptyState
          icon="i-lucide-package-search"
          :title="search ? 'No parent matches your search' : 'No products in this marketplace'"
          description="Parents come from the product catalog and per-ASIN data."
        />
      </div>
    </div>
  </div>
</template>
