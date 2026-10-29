import type { AlertRulesResponse } from '~~/app/types/api'
import { listRules } from '~~/server/utils/mock/alerts'
import { mockDelay } from '~~/server/utils/mock/query'

export default defineEventHandler(async (): Promise<AlertRulesResponse> => {
  await mockDelay()
  return listRules()
})
