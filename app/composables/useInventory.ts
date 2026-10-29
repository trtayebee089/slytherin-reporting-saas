import type { InventoryResponse, StockHealth } from '~/types/api'

/** GET /inventory — stock table, FBA capacity, inbound shipments, account health */
export function useInventory(
  params: MaybeRefOrGetter<{ status?: StockHealth[]; sort?: string }> = {},
) {
  return useFilteredFetch<InventoryResponse>('/inventory', () => {
    const p = toValue(params)
    return { status: p.status?.length ? p.status.join(',') : undefined, sort: p.sort }
  })
}
