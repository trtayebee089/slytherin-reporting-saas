import type { ProfitResponse } from '~/types/api'

/** GET /profit — waterfall and per-ASIN P&L (requires profit.view) */
export function useProfit(params: MaybeRefOrGetter<{ sort?: string }> = {}) {
  const canView = useCan('profit.view')
  return useFilteredFetch<ProfitResponse>('/profit', () => ({ ...toValue(params) }), {
    enabled: canView,
  })
}
