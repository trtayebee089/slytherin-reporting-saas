import type { ForecastResponse } from '~~/app/types/api'
import { buildForecast } from '~~/server/utils/mock/analytics'
import { mockDelay, parseQuery } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<ForecastResponse> => {
  const q = parseQuery(event)
  await mockDelay()
  return buildForecast(q)
})
