import type { AlertBulkRequest, AlertItem } from '~~/app/types/api'
import { updateAlert } from '~~/server/utils/mock/alerts'
import { mockDelay, parseQuery } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<AlertItem[]> => {
  const q = parseQuery(event)
  const { ids, ...patch } = await readBody<AlertBulkRequest>(event)
  await mockDelay(150, 300)
  return ids.map((id) => updateAlert(q.client, id, patch)).filter((a): a is AlertItem => !!a)
})
