import type { ImportBatchDetail } from '~~/app/types/api'
import { findBatch, publicBatch } from '~~/server/utils/mock/dataFeeder'

export default defineEventHandler((event): ImportBatchDetail => {
  const b = findBatch(String(getQuery(event).client), getRouterParam(event, 'id') ?? '')
  if (!b) throw createError({ statusCode: 404, statusMessage: 'Import not found' })
  return publicBatch(b)
})
