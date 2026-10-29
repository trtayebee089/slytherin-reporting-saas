import type { MetaResponse } from '~~/app/types/api'
import { buildMeta } from '~~/server/utils/mock/meta'
import { mockDelay } from '~~/server/utils/mock/query'

export default defineEventHandler(async (): Promise<MetaResponse> => {
  await mockDelay(80, 160)
  return buildMeta()
})
