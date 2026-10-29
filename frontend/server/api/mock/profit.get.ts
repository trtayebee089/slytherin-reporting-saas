import type { ProfitResponse } from '~~/app/types/api'
import { buildProfit } from '~~/server/utils/mock/analytics'
import { mockDelay, parseQuery } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<ProfitResponse> => {
  const q = parseQuery(event)
  await mockDelay()
  return buildProfit(q)
})
