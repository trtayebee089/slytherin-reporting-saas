import type { AlertRule } from '~~/app/types/api'
import { saveRule } from '~~/server/utils/mock/alerts'
import { mockDelay } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<AlertRule> => {
  const rule = await readBody<AlertRule>(event)
  await mockDelay(150, 300)
  return saveRule({ ...rule, id: getRouterParam(event, 'id') ?? rule.id })
})
