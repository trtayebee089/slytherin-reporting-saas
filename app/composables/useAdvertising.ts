import type {
  AdGroupsResponse,
  AdStatus,
  AdType,
  AdvertisingResponse,
  CampaignsResponse,
  SearchTermsResponse,
  TargetsResponse,
} from '~/types/api'
import type { TableParams } from './useSales'

/** GET /advertising — KPIs, spend vs sales by type, budget pacing, wasted spend */
export function useAdvertising() {
  return useFilteredFetch<AdvertisingResponse>('/advertising')
}

export type AdLevel = 'campaigns' | 'ad-groups' | 'targets' | 'search-terms'

export interface AdTableParams extends TableParams {
  status?: AdStatus | 'all'
  type?: AdType | 'all'
  minSpend?: number
  campaignId?: string
  search?: string
}

interface AdTableResponses {
  campaigns: CampaignsResponse
  'ad-groups': AdGroupsResponse
  targets: TargetsResponse
  'search-terms': SearchTermsResponse
}

/** GET /advertising/{level} — one of the four drill-down tables */
export function useAdTable<L extends AdLevel>(
  level: MaybeRefOrGetter<L>,
  params: MaybeRefOrGetter<AdTableParams> = {},
) {
  return useFilteredFetch<AdTableResponses[L]>(
    () => `/advertising/${toValue(level)}`,
    () => ({ ...toValue(params) }),
  )
}
