import type { LaunchCurveResponse, LaunchesResponse } from '~/types/api'

/** GET /launches — recent launches with benchmark comparison */
export function useLaunches() {
  return useFilteredFetch<LaunchesResponse>('/launches')
}

/** GET /launches/:asin/curve — cumulative sales vs the average of past launches */
export function useLaunchCurve(asin: MaybeRefOrGetter<string | null>) {
  return useFilteredFetch<LaunchCurveResponse>(
    () => `/launches/${encodeURIComponent(toValue(asin) ?? '')}/curve`,
    {},
    { enabled: () => !!toValue(asin) },
  )
}
