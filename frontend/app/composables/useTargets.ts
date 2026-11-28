import type { AsyncData, NuxtError } from '#app'
import type {
  CopyTargetsRequest,
  CreateTargetNoteRequest,
  CreateTargetPlanRequest,
  MarketplaceFilter,
  SaveTargetFeedbackRequest,
  SaveTargetForecastsRequest,
  TargetBreakdownResponse,
  TargetForecastResponse,
  TargetHistoryResponse,
  TargetNote,
  TargetPerformanceResponse,
  TargetPlan,
  TargetPlanResponse,
  TargetPlanSummary,
  TargetSummaryResponse,
  UpdateTargetPlanRequest,
} from '~/types/api'
import { createTargetsMock, type TargetsMock } from '~/utils/targetsMock'

/** Mock mode for the Target Planner only (NUXT_PUBLIC_TARGET_PLANNER_MOCK=true) */
export function useTargetsMockMode(): boolean {
  const flag = useRuntimeConfig().public.targetPlannerMock as unknown
  return flag === true || flag === 'true'
}

/** The mock bound to the signed-in user, current client and their permissions */
function useMock(): () => TargetsMock {
  const filters = useFiltersStore()
  const ui = useUiStore()
  const auth = useAuthStore()
  const { can } = usePermissions()
  return () =>
    createTargetsMock({
      client: filters.client,
      marketplaces: ui.activeClient.marketplaces.length ? ui.activeClient.marketplaces : ['US'],
      canSeeProfit: can('profit.view'),
      canEdit: can('targets.manage'),
      user: auth.user?.name ?? 'You',
      today: todayIso(),
    })
}

/**
 * Reactive GET for a /targets endpoint: the API (useApiFetch) or, in mock mode, the in-browser
 * mock with the same result shape.
 */
function useTargetFetch<T>(
  path: MaybeRefOrGetter<string>,
  query: () => Record<string, string | number | undefined>,
  mockCall: (m: TargetsMock) => Promise<T>,
  enabled: MaybeRefOrGetter<boolean> = true,
): ApiFetchResult<T> {
  if (!useTargetsMockMode()) return useApiFetch<T>(path, query, { enabled })
  const mock = useMock()
  const key = computed(
    () => `mock-targets:${toValue(path)}?${new URLSearchParams(cleanQuery(query()))}`,
  )
  const result = useAsyncData<T | undefined>(
    key,
    () => (toValue(enabled) ? mockCall(mock()) : Promise.resolve(undefined)),
    { lazy: true, server: false },
  ) as AsyncData<T | undefined, NuxtError | undefined>
  return {
    data: result.data,
    pending: result.pending,
    error: result.error,
    status: result.status,
    refresh: () => result.refresh(),
  }
}

/** GET /targets/performance — target vs actual of a month and its periods */
export function useTargetPerformance(month: MaybeRefOrGetter<string>) {
  const filters = useFiltersStore()
  return useTargetFetch<TargetPerformanceResponse>(
    '/targets/performance',
    () => ({ client: filters.client, marketplace: filters.marketplace, month: toValue(month) }),
    (m) => m.performance(filters.marketplace, toValue(month)),
  )
}

/**
 * GET /targets/breakdown — the month as account and parent-ASIN blocks. Not available in mock
 * mode (the mock has no catalog), so it does not fire there.
 */
export function useTargetBreakdown(
  month: MaybeRefOrGetter<string>,
  enabled: MaybeRefOrGetter<boolean> = true,
) {
  const filters = useFiltersStore()
  const mockMode = useTargetsMockMode()
  return useApiFetch<TargetBreakdownResponse>(
    '/targets/breakdown',
    () => ({ client: filters.client, marketplace: filters.marketplace, month: toValue(month) }),
    { enabled: () => !mockMode && toValue(enabled) },
  )
}

/** GET /targets/forecasts — parent forecast settings and bases (not in mock mode) */
export function useTargetForecasts(
  month: MaybeRefOrGetter<string>,
  enabled: MaybeRefOrGetter<boolean> = true,
) {
  const filters = useFiltersStore()
  const mockMode = useTargetsMockMode()
  return useApiFetch<TargetForecastResponse>(
    '/targets/forecasts',
    () => ({ client: filters.client, marketplace: filters.marketplace, month: toValue(month) }),
    { enabled: () => !mockMode && toValue(enabled) },
  )
}

/** GET /targets/plan — the month's plan (or null) with its periods and editable metrics */
export function useTargetPlan(month: MaybeRefOrGetter<string>) {
  const filters = useFiltersStore()
  return useTargetFetch<TargetPlanResponse>(
    '/targets/plan',
    () => ({ client: filters.client, marketplace: filters.marketplace, month: toValue(month) }),
    (m) => m.plan(filters.marketplace, toValue(month)),
  )
}

/** GET /targets/plans — every plan of the client for the current marketplace (newest first) */
export function useTargetPlans() {
  const filters = useFiltersStore()
  return useTargetFetch<TargetPlanSummary[]>(
    '/targets/plans',
    () => ({ client: filters.client, marketplace: filters.marketplace }),
    (m) => m.list(filters.marketplace),
  )
}

/** GET /targets/plans/:id/history */
export function useTargetHistory(planId: MaybeRefOrGetter<number | null>) {
  const filters = useFiltersStore()
  return useTargetFetch<TargetHistoryResponse>(
    () => `/targets/plans/${toValue(planId) ?? 0}/history`,
    () => ({ client: filters.client }),
    (m) => m.history(toValue(planId) as number),
    () => toValue(planId) !== null,
  )
}

/** GET /targets/summary — planned months of a year */
export function useTargetSummary(year: MaybeRefOrGetter<number>) {
  const filters = useFiltersStore()
  return useTargetFetch<TargetSummaryResponse>(
    '/targets/summary',
    () => ({ client: filters.client, marketplace: filters.marketplace, year: toValue(year) }),
    (m) => m.summary(filters.marketplace, toValue(year)),
  )
}

/** Writes (targets.manage). Each returns the saved object. */
export function useTargetActions() {
  const api = useApi()
  const filters = useFiltersStore()
  const mockMode = useTargetsMockMode()
  const mock = mockMode ? useMock() : null
  const q = () => ({ client: filters.client })
  return {
    create: (req: CreateTargetPlanRequest) =>
      mock ? mock().create(req) : api.post<TargetPlan>('/targets/plans', req, q()),
    update: (id: number, req: UpdateTargetPlanRequest) =>
      mock ? mock().update(id, req) : api.put<TargetPlan>(`/targets/plans/${id}`, req, q()),
    copy: (req: CopyTargetsRequest) =>
      mock ? mock().copy(req) : api.post<TargetPlan>('/targets/plans/copy', req, q()),
    saveForecasts: (req: SaveTargetForecastsRequest) =>
      api.put<TargetForecastResponse>('/targets/forecasts', req, q()),
    saveFeedback: (req: SaveTargetFeedbackRequest) =>
      api.put<{ ok: true }>('/targets/feedback', req, q()),
    addNote: (id: number, req: CreateTargetNoteRequest) =>
      mock ? mock().addNote(id, req) : api.post<TargetNote>(`/targets/plans/${id}/notes`, req, q()),
  }
}

/** Marketplace label for headings */
export function scopeLabel(mp: MarketplaceFilter): string {
  return mp === 'ALL' ? 'All marketplaces' : mp
}
