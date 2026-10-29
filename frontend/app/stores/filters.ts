import { defineStore } from 'pinia'
import type { LocationQuery } from 'vue-router'
import type {
  CompareMode,
  DateRange,
  ListQuery,
  MarketplaceFilter,
  PeriodPreset,
} from '~/types/api'
import { APP_CONFIG, MARKETPLACE_CODES } from '~/config/app'
import { comparisonRange, resolvePeriod } from '#shared/utils/period'

export const PERIOD_PRESETS: Array<{ value: PeriodPreset; label: string; short: string }> = [
  { value: 'biweek', label: 'Team bi-week (Thu–Wed)', short: 'Bi-week' },
  { value: 'week', label: 'Week (Thu–Wed)', short: 'Week' },
  { value: 'month', label: 'Month', short: 'Month' },
  { value: 'quarter', label: 'Quarter', short: 'Quarter' },
  { value: 'ytd', label: 'Year to date', short: 'YTD' },
  { value: 'custom', label: 'Custom range', short: 'Custom' },
]

export const COMPARE_OPTIONS: Array<{ value: CompareMode; label: string }> = [
  { value: 'previous', label: 'Previous period' },
  { value: 'last_year', label: 'Same period last year' },
  { value: 'none', label: 'No comparison' },
]

const DEFAULTS = {
  marketplace: 'ALL' as MarketplaceFilter,
  preset: 'biweek' as PeriodPreset,
  offset: 0,
  compare: 'previous' as CompareMode,
}

const ISO = /^\d{4}-\d{2}-\d{2}$/

function one(v: LocationQuery[string] | undefined): string | undefined {
  const s = Array.isArray(v) ? v[0] : v
  return typeof s === 'string' && s !== '' ? s : undefined
}

/**
 * Global analytics filters. The URL is the source of truth (see useFiltersUrlSync), so every
 * view is shareable: ?client=wavesrx&mp=US&period=month&offset=1&compare=last_year&asin=B0…
 */
export const useFiltersStore = defineStore('filters', () => {
  const client = ref<string>(APP_CONFIG.defaultClient)
  const marketplace = ref<MarketplaceFilter>(DEFAULTS.marketplace)
  const preset = ref<PeriodPreset>(DEFAULTS.preset)
  /** Whole periods back from the latest complete one (0 = latest) */
  const offset = ref(DEFAULTS.offset)
  const customRange = ref<DateRange | null>(null)
  const compare = ref<CompareMode>(DEFAULTS.compare)
  const asins = ref<string[]>([])
  /** Latest date with complete data; set from GET /meta */
  const anchor = ref<string>(todayIso(-3))
  /**
   * The user's default marketplace (Settings › Profile). It is what a URL without `mp` means,
   * so a link that says nothing about marketplace opens on the user's default.
   */
  const defaultMarketplace = ref<MarketplaceFilter>(DEFAULTS.marketplace)
  /** Has the marketplace been chosen by a URL or by the user yet? */
  const marketplaceChosen = ref(false)

  const range = computed<DateRange>(() => {
    if (preset.value === 'custom' && customRange.value) return customRange.value
    const p = preset.value === 'custom' ? 'biweek' : preset.value
    return resolvePeriod(p, anchor.value, offset.value)
  })

  const comparison = computed(() => comparisonRange(range.value, compare.value, preset.value))

  /** Can the period move forward without passing the last data day? */
  const canStepForward = computed(() => preset.value !== 'custom' && offset.value > 0)

  /** Query sent to every analytics endpoint (see ListQuery in types/api.ts) */
  const apiQuery = computed<Omit<ListQuery, 'page' | 'pageSize' | 'sort'>>(() => ({
    client: client.value,
    marketplace: marketplace.value,
    from: range.value.from,
    to: range.value.to,
    compare: compare.value,
    asin: asins.value.length ? asins.value.join(',') : undefined,
  }))

  /** Compact URL representation; defaults are omitted */
  const urlQuery = computed<Record<string, string>>(() => {
    const q: Record<string, string> = {}
    if (client.value !== APP_CONFIG.defaultClient) q.client = client.value
    if (marketplace.value !== defaultMarketplace.value) q.mp = marketplace.value
    if (preset.value !== DEFAULTS.preset) q.period = preset.value
    if (preset.value === 'custom') {
      q.from = range.value.from
      q.to = range.value.to
    } else if (offset.value) {
      q.offset = String(offset.value)
    }
    if (compare.value !== DEFAULTS.compare) q.compare = compare.value
    if (asins.value.length) q.asin = asins.value.join(',')
    return q
  })

  function applyQuery(query: LocationQuery) {
    client.value = one(query.client) ?? APP_CONFIG.defaultClient
    const mp = one(query.mp)?.toUpperCase()
    const valid = mp === 'ALL' || (MARKETPLACE_CODES as string[]).includes(mp ?? '')
    marketplace.value = mp && valid ? (mp as MarketplaceFilter) : defaultMarketplace.value
    marketplaceChosen.value = true
    const p = one(query.period) as PeriodPreset | undefined
    preset.value = p && PERIOD_PRESETS.some((x) => x.value === p) ? p : DEFAULTS.preset
    offset.value = Math.max(0, Math.min(36, Number(one(query.offset)) || 0))
    const from = one(query.from)
    const to = one(query.to)
    customRange.value =
      from && to && ISO.test(from) && ISO.test(to) && from <= to ? { from, to } : null
    if (preset.value === 'custom' && !customRange.value) preset.value = DEFAULTS.preset
    const c = one(query.compare) as CompareMode | undefined
    compare.value = c && COMPARE_OPTIONS.some((x) => x.value === c) ? c : DEFAULTS.compare
    asins.value = (one(query.asin) ?? '')
      .split(',')
      .map((s) => s.trim().toUpperCase())
      .filter(Boolean)
  }

  function setClient(id: string) {
    if (id === client.value) return
    client.value = id
    // ASINs and marketplaces belong to a client
    asins.value = []
    marketplace.value = defaultMarketplace.value
  }

  function setMarketplace(mp: MarketplaceFilter) {
    marketplace.value = mp
    marketplaceChosen.value = true
  }

  /** Set the user's default; it also becomes the current marketplace until one is chosen. */
  function setDefaultMarketplace(mp: MarketplaceFilter) {
    defaultMarketplace.value = mp
    if (!marketplaceChosen.value) marketplace.value = mp
  }

  function setPreset(p: PeriodPreset) {
    if (p === 'custom' && !customRange.value) customRange.value = { ...range.value }
    preset.value = p
    offset.value = 0
  }

  function setCustomRange(r: DateRange) {
    customRange.value = r.from <= r.to ? r : { from: r.to, to: r.from }
    preset.value = 'custom'
  }

  function step(delta: -1 | 1) {
    if (preset.value === 'custom') return
    offset.value = Math.max(0, offset.value - delta)
  }

  function setCompare(c: CompareMode) {
    compare.value = c
  }

  function setAsins(list: string[]) {
    asins.value = [...new Set(list.map((a) => a.toUpperCase()))]
  }

  function setAnchor(date: string) {
    anchor.value = date
  }

  function reset() {
    marketplace.value = defaultMarketplace.value
    preset.value = DEFAULTS.preset
    offset.value = DEFAULTS.offset
    customRange.value = null
    compare.value = DEFAULTS.compare
    asins.value = []
  }

  return {
    client,
    marketplace,
    preset,
    offset,
    customRange,
    compare,
    asins,
    anchor,
    defaultMarketplace,
    marketplaceChosen,
    range,
    comparison,
    canStepForward,
    apiQuery,
    urlQuery,
    applyQuery,
    setClient,
    setMarketplace,
    setPreset,
    setCustomRange,
    step,
    setCompare,
    setAsins,
    setAnchor,
    setDefaultMarketplace,
    reset,
  }
})
