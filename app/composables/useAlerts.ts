import type {
  AlertBulkRequest,
  AlertItem,
  AlertRule,
  AlertRulesResponse,
  AlertsResponse,
  AlertUpdateRequest,
} from '~/types/api'
import type { TableParams } from './useSales'

export interface AlertFilters extends TableParams {
  severity?: string[]
  source?: string[]
  status?: string[]
  owner?: string[]
}

const csv = (v?: string[]) => (v?.length ? v.join(',') : undefined)

/** GET /alerts — filtered, paginated list plus the unread count */
export function useAlerts(params: MaybeRefOrGetter<AlertFilters> = {}) {
  return useFilteredFetch<AlertsResponse>('/alerts', () => {
    const p = toValue(params)
    return {
      page: p.page,
      pageSize: p.pageSize ?? 50,
      sort: p.sort,
      severity: csv(p.severity),
      source: csv(p.source),
      status: csv(p.status),
      owner: csv(p.owner),
    }
  })
}

/** GET /alerts/rules */
export function useAlertRules() {
  return useApiFetch<AlertRulesResponse>('/alerts/rules', {}, { default: () => [] })
}

/** Mutations: assign, snooze, resolve, mark read, edit rules */
export function useAlertActions() {
  const api = useApi()
  const filters = useFiltersStore()
  const client = () => ({ client: filters.client })
  return {
    update: (id: string, patch: AlertUpdateRequest) =>
      api.patch<AlertItem>(`/alerts/${id}`, patch, client()),
    bulk: (req: AlertBulkRequest) => api.post<AlertItem[]>('/alerts/bulk', req, client()),
    saveRule: (rule: AlertRule) => api.put<AlertRule>(`/alerts/rules/${rule.id}`, rule),
  }
}
