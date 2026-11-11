import type {
  AmazonFeeEntry,
  CogsHistoryResponse,
  CogsResponse,
  CogsStatus,
  DataFeederMeta,
  FeeHistoryResponse,
  FeesResponse,
  ImportBatchDetail,
  ImportBatchesResponse,
  ImportPreviewRequest,
  ImportRowsResponse,
  ImportSource,
  ImportType,
  ProductCostEntry,
  SaveCostRequest,
  SaveFeeRequest,
  ShopifyFinancialsEntry,
  ShopifyFinancialsInput,
  ShopifyFinancialsResponse,
} from '~/types/api'

/** GET /data-feeder/meta: import types, sources, fields, markets, fee categories */
export function useDataFeederMeta() {
  return useApiFetch<DataFeederMeta>('/data-feeder/meta')
}

/** GET /data-feeder/imports: import history for the current client */
export function useImportHistory(
  params: MaybeRefOrGetter<{ page?: number; importType?: ImportType; status?: string }> = {},
) {
  const filters = useFiltersStore()
  return useApiFetch<ImportBatchesResponse>('/data-feeder/imports', () => ({
    client: filters.client,
    pageSize: 25,
    ...toValue(params),
  }))
}

/** GET /data-feeder/cogs: products with the unit cost that applies today */
export function useCogs(
  params: MaybeRefOrGetter<{ search?: string; status?: CogsStatus | 'all'; page?: number }> = {},
) {
  const filters = useFiltersStore()
  return useApiFetch<CogsResponse>('/data-feeder/cogs', () => ({
    client: filters.client,
    marketplace: filters.marketplace,
    pageSize: 50,
    ...toValue(params),
  }))
}

/** GET /data-feeder/fees: manual fee entries overlapping the selected period */
export function useFees(params: MaybeRefOrGetter<{ status?: string; page?: number }> = {}) {
  const filters = useFiltersStore()
  return useApiFetch<FeesResponse>('/data-feeder/fees', () => ({
    client: filters.client,
    market: filters.marketplace,
    from: filters.range.from,
    to: filters.range.to,
    pageSize: 50,
    ...toValue(params),
  }))
}

/** GET /data-feeder/shopify-financials: Shopify Sales and store costs per period, every source */
export function useShopifyFinancials() {
  const filters = useFiltersStore()
  return useApiFetch<ShopifyFinancialsResponse>('/data-feeder/shopify-financials', () => ({
    client: filters.client,
  }))
}

/** Mutations. Each resolves only after the API confirmed the write. */
export function useDataFeederActions() {
  const api = useApi()
  const filters = useFiltersStore()
  const client = () => ({ client: filters.client })
  return {
    upload(
      file: File,
      options: { importType: ImportType; source: ImportSource } & Record<
        string,
        string | undefined
      >,
    ) {
      const form = new FormData()
      form.append('file', file)
      for (const [k, v] of Object.entries(options)) if (v) form.append(k, v)
      return api.upload<ImportBatchDetail>('/data-feeder/imports', form, client())
    },
    getImport: (id: string) => api.get<ImportBatchDetail>(`/data-feeder/imports/${id}`, client()),
    preview: (id: string, req: ImportPreviewRequest) =>
      api.post<ImportBatchDetail>(`/data-feeder/imports/${id}/preview`, req, client()),
    confirm: (id: string, previewHash: string) =>
      api.post<ImportBatchDetail>(`/data-feeder/imports/${id}/confirm`, { previewHash }, client()),
    retry: (id: string) =>
      api.post<ImportBatchDetail>(`/data-feeder/imports/${id}/retry`, {}, client()),
    rows: (id: string, status?: string, page = 1) =>
      api.get<ImportRowsResponse>(`/data-feeder/imports/${id}/rows`, {
        ...client(),
        status,
        page,
        pageSize: 50,
      }),
    downloadErrors: (id: string) =>
      api.download(`/data-feeder/imports/${id}/errors.csv`, `import-${id}-errors.csv`, client()),
    downloadFile: (id: string, filename: string) =>
      api.download(`/data-feeder/imports/${id}/file`, filename, client()),
    costHistory: (asin: string) =>
      api.get<CogsHistoryResponse>(`/data-feeder/cogs/${asin}`, client()),
    saveCost: (req: SaveCostRequest) =>
      api.post<ProductCostEntry>('/data-feeder/cogs', req, client()),
    feeHistory: (entryId: string) =>
      api.get<FeeHistoryResponse>(`/data-feeder/fees/${entryId}`, client()),
    createFee: (req: SaveFeeRequest) =>
      api.post<AmazonFeeEntry>('/data-feeder/fees', req, client()),
    correctFee: (entryId: string, req: SaveFeeRequest) =>
      api.put<AmazonFeeEntry>(`/data-feeder/fees/${entryId}`, req, client()),
    voidFee: (entryId: string, reason: string) =>
      api.post<AmazonFeeEntry>(`/data-feeder/fees/${entryId}/void`, { reason }, client()),
    saveShopifyFinancials: (req: ShopifyFinancialsInput) =>
      api.put<ShopifyFinancialsEntry>('/data-feeder/shopify-financials', req, client()),
    deleteShopifyFinancials: (id: number) =>
      api.delete<{ ok: true }>(`/data-feeder/shopify-financials/${id}`, client()),
    /** The fill-in workbook with the last `periods` dashboard bi-weeks already dated */
    downloadShopifyTemplate: (periods = 6) =>
      api.download(
        '/data-feeder/shopify-financials/template',
        `shopify-costs-template-${client().client}.xlsx`,
        { ...client(), periods },
      ),
  }
}

export const IMPORT_STATUS_LABELS: Record<
  string,
  { label: string; color: 'neutral' | 'info' | 'success' | 'error' }
> = {
  uploaded: { label: 'Needs validation', color: 'neutral' },
  preview_ready: { label: 'Ready to confirm', color: 'info' },
  committed: { label: 'Imported', color: 'success' },
  failed: { label: 'Failed', color: 'error' },
}

export const ROW_STATUS_LABELS: Record<string, string> = {
  valid: 'Ready',
  invalid: 'Rejected',
  duplicate: 'Duplicate in file',
  identical: 'Already stored',
  conflict: 'Conflicts with stored data',
  imported: 'Imported',
  replaced: 'Overridden',
}
