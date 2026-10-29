import type { ReviewDocument } from '~~/app/types/api'
import { buildReview } from '~~/server/utils/mock/content'
import { mockDelay, parseQuery } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<ReviewDocument> => {
  const q = parseQuery(event)
  await mockDelay()
  return buildReview(q, getRouterParam(event, 'type') === 'monthly' ? 'monthly' : 'weekly')
})
