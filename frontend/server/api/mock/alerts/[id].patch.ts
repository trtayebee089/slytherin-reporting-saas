import type { AlertItem, AlertUpdateRequest } from '~~/app/types/api'
import { updateAlert } from '~~/server/utils/mock/alerts'
import { mockDelay, parseQuery } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<AlertItem> => {
  const q = parseQuery(event)
  const body = await readBody<AlertUpdateRequest>(event)
  await mockDelay(150, 300)
  const res = updateAlert(q.client, getRouterParam(event, 'id') ?? '', body)
  if (!res) throw createError({ statusCode: 404, statusMessage: 'Alert not found' })
  return res
})
