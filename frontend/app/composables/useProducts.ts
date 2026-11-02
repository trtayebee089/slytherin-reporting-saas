import type {
  CatalogProduct,
  CreateNoteRequest,
  ProductDetailResponse,
  ProductNote,
  ProductsResponse,
  SaveProductRequest,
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

/** Manual catalog: POST /products, GET /products/:asin/catalog, PATCH /products/:asin */
export function useCatalogActions() {
  const api = useApi()
  const filters = useFiltersStore()
  const q = () => ({ client: filters.client })
  return {
    getProduct: (asin: string) =>
      api.get<CatalogProduct>(`/products/${encodeURIComponent(asin)}/catalog`, q()),
    addProduct: (req: SaveProductRequest) => api.post<CatalogProduct>('/products', req, q()),
    updateProduct: (asin: string, req: SaveProductRequest) =>
      api.patch<CatalogProduct>(`/products/${encodeURIComponent(asin)}`, req, q()),
  }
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
