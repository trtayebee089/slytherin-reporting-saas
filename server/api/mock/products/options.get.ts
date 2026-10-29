import type { ProductOption } from '~~/app/types/api'
import { productOptions } from '~~/server/utils/mock/meta'
import { mockDelay, parseQuery } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<ProductOption[]> => {
  const q = parseQuery(event)
  await mockDelay(100, 250)
  return productOptions(q.client, q.mps)
})
