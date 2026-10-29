import type {
  CreateNoteRequest,
  ProductDetailResponse,
  ProductNote,
  ProductsResponse,
} from '~/types/api'
import type { TableParams } from './useSales'

/** GET /products — product cards for the grid/list */
export function useProducts(params: MaybeRefOrGetter<TableParams & { search?: string }> = {}) {
  return useFilteredFetch<ProductsResponse>('/products', () => ({
    pageSize: 100,
    ...toValue(params),
  }))
}

/** GET /products/:asin — product detail page and drawer (no request while `asin` is null) */
export function useProductDetail(asin: MaybeRefOrGetter<string | null>) {
  return useFilteredFetch<ProductDetailResponse>(
    () => `/products/${encodeURIComponent(toValue(asin) ?? '')}`,
    {},
    { enabled: () => !!toValue(asin) },
  )
}

/** POST /products/:asin/notes */
export function useProductNoteActions() {
  const api = useApi()
  const filters = useFiltersStore()
  return {
    addNote: (asin: string, body: string) =>
      api.post<ProductNote>(
        `/products/${encodeURIComponent(asin)}/notes`,
        { body } satisfies CreateNoteRequest,
        {
          client: filters.client,
        },
      ),
  }
}
