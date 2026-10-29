import type { LaunchCurveResponse } from '~~/app/types/api'
import { buildLaunchCurve } from '~~/server/utils/mock/analytics'
import { mockDelay, parseQuery } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<LaunchCurveResponse> => {
  const q = parseQuery(event)
  await mockDelay()
  const res = buildLaunchCurve(q, getRouterParam(event, 'asin') ?? '')
  if (!res) throw createError({ statusCode: 404, statusMessage: 'Product not found' })
  return res
})
