import type { AdvertisingResponse } from '~~/app/types/api'
import { buildAdvertising } from '~~/server/utils/mock/advertising'
import { mockDelay, parseQuery } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<AdvertisingResponse> => {
  const q = parseQuery(event)
  await mockDelay()
  return buildAdvertising(q)
})
