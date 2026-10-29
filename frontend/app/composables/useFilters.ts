import type { LocationQuery } from 'vue-router'
import type { MetaResponse, ProductOption } from '~/types/api'

const FILTER_KEYS = ['client', 'mp', 'period', 'offset', 'from', 'to', 'compare', 'asin']

function filterPart(query: LocationQuery): Record<string, string> {
  const out: Record<string, string> = {}
  for (const k of FILTER_KEYS) {
    const v = query[k]
    const s = Array.isArray(v) ? v[0] : v
    if (typeof s === 'string' && s) out[k] = s
  }
  return out
}

const same = (a: Record<string, string>, b: Record<string, string>) =>
  Object.keys(a).length === Object.keys(b).length && Object.keys(a).every((k) => a[k] === b[k])

/**
 * Two-way sync between the filters store and the URL. Call once, in the app layout.
 * - URL → store whenever the route changes (shared links, back/forward)
 * - store → URL (replace, no history spam) whenever a filter changes
 */
export function useFiltersUrlSync() {
  const route = useRoute()
  const router = useRouter()
  const filters = useFiltersStore()

  // A sidebar click lands without filter params: keep the current filters instead of resetting
  const fromUrl = filterPart(route.query)
  if (Object.keys(fromUrl).length) filters.applyQuery(route.query)

  watch(
    () => route.fullPath,
    () => {
      const urlPart = filterPart(route.query)
      if (!Object.keys(urlPart).length && Object.keys(filters.urlQuery).length) {
        router.replace({ query: { ...route.query, ...filters.urlQuery } })
      } else if (!same(urlPart, filters.urlQuery)) {
        filters.applyQuery(route.query)
      }
    },
  )

  watch(
    () => filters.urlQuery,
    (next) => {
      const current = filterPart(route.query)
      if (same(current, next)) return
      const rest = Object.fromEntries(
        Object.entries(route.query).filter(([k]) => !FILTER_KEYS.includes(k)),
      )
      router.replace({ query: { ...rest, ...next } })
    },
    { deep: true },
  )
}

type Extra = Record<string, string | number | boolean | null | undefined>

/**
 * GET an analytics endpoint with the global filters (client, marketplace, from, to, compare, asin)
 * plus page-specific params. Refetches when either changes.
 */
export function useFilteredFetch<T>(
  path: MaybeRefOrGetter<string>,
  extra: MaybeRefOrGetter<Extra> = {},
  options: ApiFetchOptions<T> = {},
) {
  const filters = useFiltersStore()
  return useApiFetch<T>(path, () => ({ ...filters.apiQuery, ...toValue(extra) }), options)
}

/** Bootstrap data (clients, data freshness, anchor date). Awaited once by the layout. */
export function useAppMeta() {
  const { get } = useApi()
  return useAsyncData('app-meta', () => get<MetaResponse>('/meta'))
}

/** Parent/child ASIN options for the product filter and breadcrumbs */
export function useProductOptions() {
  const filters = useFiltersStore()
  return useApiFetch<ProductOption[]>(
    '/products/options',
    () => ({ client: filters.client, marketplace: filters.marketplace }),
    { default: () => [] },
  )
}

/** "Oct 8 – Oct 21, 2026 vs Sep 24 – Oct 7, 2026" for page subtitles */
export function usePeriodLabel() {
  const filters = useFiltersStore()
  return computed(() => {
    const cur = formatPeriod(filters.range.from, filters.range.to)
    const cmp = filters.comparison
    return cmp ? `${cur} vs ${formatPeriod(cmp.from, cmp.to)}` : cur
  })
}

/** "vs previous" / "vs last year" for KPI captions */
export function useCompareLabel() {
  const filters = useFiltersStore()
  return computed(
    () =>
      ({ previous: 'vs previous', last_year: 'vs last year', none: 'No comparison' })[
        filters.compare
      ],
  )
}
