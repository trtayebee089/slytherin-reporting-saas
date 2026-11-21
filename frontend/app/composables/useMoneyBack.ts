import type {
  MoneyBackCaseStatus,
  MoneyBackImportResult,
  MoneyBackItem,
  MoneyBackItemPatch,
  MoneyBackItemsResponse,
  MoneyBackSummary,
  MoneyBackType,
  MoneyBackView,
} from '~/types/api'

type ChipColor = 'neutral' | 'info' | 'success' | 'warning' | 'error'

/** Case workflow labels and colors, shared by the table, drawer and pipeline */
export const CASE_STATUS: Record<
  MoneyBackCaseStatus,
  { label: string; color: ChipColor; icon: string }
> = {
  new: { label: 'To file', color: 'warning', icon: 'i-lucide-circle-dot' },
  case_opened: { label: 'Case open', color: 'info', icon: 'i-lucide-send' },
  reimbursed: { label: 'Reimbursed', color: 'success', icon: 'i-lucide-badge-check' },
  partially_reimbursed: {
    label: 'Partly reimbursed',
    color: 'success',
    icon: 'i-lucide-badge-percent',
  },
  denied: { label: 'Denied', color: 'error', icon: 'i-lucide-circle-x' },
  resolved: { label: 'Resolved', color: 'neutral', icon: 'i-lucide-package-check' },
  excluded: { label: 'Excluded', color: 'neutral', icon: 'i-lucide-ban' },
}

export const CASE_STATUS_ORDER: MoneyBackCaseStatus[] = [
  'new',
  'case_opened',
  'reimbursed',
  'partially_reimbursed',
  'denied',
  'resolved',
  'excluded',
]

/** GET /money-back/:type/summary */
export function useMoneyBackSummary(type: MoneyBackType) {
  const filters = useFiltersStore()
  return useApiFetch<MoneyBackSummary>(`/money-back/${type}/summary`, () => ({
    client: filters.client,
    marketplace: filters.marketplace,
  }))
}

/** GET /money-back/:type/items */
export function useMoneyBackItems(
  type: MoneyBackType,
  params: MaybeRefOrGetter<{
    view?: MoneyBackView
    caseStatus?: MoneyBackCaseStatus | ''
    unmatched?: boolean
    asin?: string | null
    search?: string
    sort?: string
    page?: number
  }>,
) {
  const filters = useFiltersStore()
  return useApiFetch<MoneyBackItemsResponse>(`/money-back/${type}/items`, () => {
    const p = toValue(params)
    return {
      client: filters.client,
      marketplace: filters.marketplace,
      ...p,
      unmatched: p.unmatched ? 1 : undefined,
    }
  })
}

export function useMoneyBackActions() {
  const api = useApi()
  const filters = useFiltersStore()
  const client = () => ({ client: filters.client })
  return {
    importReport(type: MoneyBackType, file: File, dryRun: boolean) {
      const form = new FormData()
      form.append('file', file)
      form.append('dryRun', dryRun ? '1' : '0')
      if (filters.marketplace !== 'ALL') form.append('marketplace', filters.marketplace)
      return api.upload<MoneyBackImportResult>(`/money-back/${type}/imports`, form, client())
    },
    bulkUpdate(body: {
      ids: number[]
      caseStatus: MoneyBackCaseStatus
      caseId?: string | null
      comments?: string | null
    }) {
      return api.post<{ updated: number }>('/money-back/items/bulk', body, client())
    },
    updateItem(id: number, patch: MoneyBackItemPatch) {
      return api.patch<MoneyBackItem>(`/money-back/items/${id}`, patch, client())
    },
  }
}
