import type {
  MoneyBackCaseStatus,
  MoneyBackDisposition,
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
  wait_60_days: { label: 'Wait for 60 days', color: 'info', icon: 'i-lucide-hourglass' },
  reimbursed: { label: 'Reimbursed', color: 'success', icon: 'i-lucide-badge-check' },
  partially_reimbursed: {
    label: 'Partly reimbursed',
    color: 'success',
    icon: 'i-lucide-badge-percent',
  },
  quantity_reimbursed: {
    label: 'Quantity reimbursed',
    color: 'success',
    icon: 'i-lucide-package-plus',
  },
  inventory_found: { label: 'Inventory found', color: 'neutral', icon: 'i-lucide-package-check' },
  returnless_resolution: {
    label: 'Returnless resolution',
    color: 'neutral',
    icon: 'i-lucide-package-open',
  },
  partial_refund: { label: 'Partial refund', color: 'neutral', icon: 'i-lucide-split' },
  denied: { label: 'Denied', color: 'error', icon: 'i-lucide-circle-x' },
  resolved: { label: 'Resolved', color: 'neutral', icon: 'i-lucide-circle-check' },
  excluded: { label: 'Excluded', color: 'neutral', icon: 'i-lucide-ban' },
}

/** Every status, in the order of the sheet's dropdown */
export const CASE_STATUS_ORDER: MoneyBackCaseStatus[] = [
  'new',
  'case_opened',
  'wait_60_days',
  'reimbursed',
  'partially_reimbursed',
  'quantity_reimbursed',
  'inventory_found',
  'returnless_resolution',
  'partial_refund',
  'denied',
  'resolved',
  'excluded',
]

/** Outcomes that only exist for customer returns */
const RETURNS_ONLY: MoneyBackCaseStatus[] = [
  'wait_60_days',
  'returnless_resolution',
  'partial_refund',
]

/** Statuses offered for a report type (a stored status is always kept selectable) */
export function caseStatusesFor(type: MoneyBackType, keep?: MoneyBackCaseStatus | null) {
  return CASE_STATUS_ORDER.filter(
    (s) => type === 'returns' || !RETURNS_ONLY.includes(s) || s === keep,
  )
}

export const DISPOSITION: Record<MoneyBackDisposition, { label: string; color: ChipColor }> = {
  sellable: { label: 'Sellable', color: 'success' },
  unsellable: { label: 'Unsellable', color: 'warning' },
  customer_damaged: { label: 'Customer-damaged', color: 'error' },
  defective: { label: 'Defective', color: 'error' },
  carrier_damaged: { label: 'Carrier-damaged', color: 'warning' },
}

export const DISPOSITION_ORDER: MoneyBackDisposition[] = [
  'sellable',
  'unsellable',
  'customer_damaged',
  'defective',
  'carrier_damaged',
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
    disposition?: MoneyBackDisposition | 'none' | ''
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
      disposition?: MoneyBackDisposition | null
      comments?: string | null
    }) {
      return api.post<{ updated: number }>('/money-back/items/bulk', body, client())
    },
    updateItem(id: number, patch: MoneyBackItemPatch) {
      return api.patch<MoneyBackItem>(`/money-back/items/${id}`, patch, client())
    },
  }
}
