import type { SettingsResponse } from '~~/app/types/api'
import { getSettings } from '~~/server/utils/mock/content'
import { mockDelay, parseQuery } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<SettingsResponse> => {
  const q = parseQuery(event)
  await mockDelay()
  return getSettings(q.client)
})
