import type { MarketplaceCode, ReviewSection, ReviewSectionUpdate } from '~~/app/types/api'
import { updateReviewSection } from '~~/server/utils/mock/content'
import { mockDelay, parseQuery } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<ReviewSection> => {
  const q = parseQuery(event)
  const body = await readBody<ReviewSectionUpdate>(event)
  await mockDelay(150, 300)
  const type = getRouterParam(event, 'type') === 'monthly' ? 'monthly' : 'weekly'
  const mp = (getRouterParam(event, 'marketplace') ?? 'US').toUpperCase() as MarketplaceCode
  const res = updateReviewSection(q, type, mp, body)
  if (!res) throw createError({ statusCode: 404, statusMessage: 'Section not found' })
  return res
})
