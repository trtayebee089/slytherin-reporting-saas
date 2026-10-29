import type { DataConnection } from '~~/app/types/api'
import { reconnect } from '~~/server/utils/mock/content'
import { mockDelay } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<DataConnection> => {
  await mockDelay(800, 1400)
  const res = reconnect(getRouterParam(event, 'id') as DataConnection['id'])
  if (!res) throw createError({ statusCode: 404, statusMessage: 'Connection not found' })
  return res
})
