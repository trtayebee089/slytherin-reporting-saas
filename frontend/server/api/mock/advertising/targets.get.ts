import type { TargetsResponse } from '~~/app/types/api'
import { buildAdTable } from '~~/server/utils/mock/advertising'
import { mockDelay, parseQuery } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<TargetsResponse> => {
  const q = parseQuery(event)
  await mockDelay()
  return buildAdTable(q, 'targets') as TargetsResponse
})
