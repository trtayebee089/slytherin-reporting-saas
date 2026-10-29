import type { ProductsResponse } from '~~/app/types/api'
import { buildProducts } from '~~/server/utils/mock/analytics'
import { mockDelay, parseQuery } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<ProductsResponse> => {
  const q = parseQuery(event)
  await mockDelay()
  return buildProducts(q)
})
