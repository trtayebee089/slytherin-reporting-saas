import type { LaunchesResponse } from '~~/app/types/api'
import { buildLaunches } from '~~/server/utils/mock/analytics'
import { mockDelay, parseQuery } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<LaunchesResponse> => {
  const q = parseQuery(event)
  await mockDelay()
  return buildLaunches(q)
})
