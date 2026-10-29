import type { Granularity, SalesAsinsResponse, SalesResponse } from '~/types/api'

/** GET /sales — KPIs and trend at the chosen granularity */
export function useSales(granularity: MaybeRefOrGetter<Granularity> = 'day') {
  return useFilteredFetch<SalesResponse>('/sales', () => ({ granularity: toValue(granularity) }))
}

export interface TableParams {
  page?: number
  pageSize?: number
  /** `field:asc|desc` */
  sort?: string
}

/** GET /sales/asins — parent rows with nested children */
export function useSalesAsins(params: MaybeRefOrGetter<TableParams> = {}) {
  return useFilteredFetch<SalesAsinsResponse>('/sales/asins', () => ({ ...toValue(params) }))
}
