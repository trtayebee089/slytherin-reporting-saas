import type { SalesAsinsResponse } from '~~/app/types/api'
import { buildSalesAsins } from '~~/server/utils/mock/analytics'
import { mockDelay, parseQuery } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<SalesAsinsResponse> => {
  const q = parseQuery(event)
  await mockDelay()
  return buildSalesAsins(q)
})
