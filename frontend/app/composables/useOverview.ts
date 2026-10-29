import type { OverviewResponse } from '~/types/api'

/** GET /overview — KPIs, daily comparison, goals, attention items, checklist, marketplace table */
export function useOverview() {
  return useFilteredFetch<OverviewResponse>('/overview')
}
