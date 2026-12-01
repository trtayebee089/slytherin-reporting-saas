import type { OverviewResponse } from '~/types/api'

/**
 * GET /overview — KPIs, daily comparison, goals, attention items, checklist, marketplace table.
 * `tenDay` picks the 10-day report's period (any day in it); empty = the upcoming period.
 */
export function useOverview(tenDay: MaybeRefOrGetter<string | null> = null) {
  return useFilteredFetch<OverviewResponse>('/overview', () => {
    const day = toValue(tenDay)
    return day ? { tenDay: day } : {}
  })
}
