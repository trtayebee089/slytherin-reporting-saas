import type { SalesResponse } from '~~/app/types/api'
import { buildSales } from '~~/server/utils/mock/analytics'
import { mockDelay, parseQuery } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<SalesResponse> => {
  const q = parseQuery(event)
  await mockDelay()
  return buildSales(q)
})
