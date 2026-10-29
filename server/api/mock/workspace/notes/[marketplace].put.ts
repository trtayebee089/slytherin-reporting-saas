import type { MarketplaceCode, MarketplaceNote } from '~~/app/types/api'
import { saveNote } from '~~/server/utils/mock/content'
import { mockDelay, parseQuery } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<MarketplaceNote> => {
  const q = parseQuery(event)
  const { body } = await readBody<{ body: string }>(event)
  await mockDelay(100, 250)
  const mp = (getRouterParam(event, 'marketplace') ?? 'US').toUpperCase() as MarketplaceCode
  return saveNote(q.client, mp, body)
})
