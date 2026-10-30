import type { ImportBatchDetail } from '~~/app/types/api'
import { findBatch, publicBatch, retryBatch } from '~~/server/utils/mock/dataFeeder'

export default defineEventHandler((event): ImportBatchDetail => {
  const b = findBatch(String(getQuery(event).client), getRouterParam(event, 'id') ?? '')
  if (!b) throw createError({ statusCode: 404, statusMessage: 'Import not found' })
  if (b.status === 'committed') {
    throw createError({
      statusCode: 409,
      statusMessage: 'Already committed; re-importing the same file adds nothing.',
    })
  }
  retryBatch(b)
  return publicBatch(b)
})
