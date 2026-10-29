import type { ProductDetailResponse } from '~~/app/types/api'
import { buildProductDetail } from '~~/server/utils/mock/analytics'
import { mockDelay, parseQuery } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<ProductDetailResponse> => {
  const q = parseQuery(event)
  await mockDelay()
  const res = buildProductDetail(q, getRouterParam(event, 'asin') ?? '')
  if (!res) throw createError({ statusCode: 404, statusMessage: 'Product not found' })
  return res
})
