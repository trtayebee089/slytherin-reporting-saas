import type { OverviewResponse } from '~~/app/types/api'
import { buildOverview } from '~~/server/utils/mock/analytics'
import { mockDelay, parseQuery } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<OverviewResponse> => {
  const q = parseQuery(event)
  await mockDelay()
  return buildOverview(q)
})
