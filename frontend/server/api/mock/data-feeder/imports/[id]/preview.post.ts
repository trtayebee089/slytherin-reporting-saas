import type { ImportBatchDetail, ImportPreviewRequest } from '~~/app/types/api'
import { findBatch, previewBatch, publicBatch } from '~~/server/utils/mock/dataFeeder'
import { mockDelay } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<ImportBatchDetail> => {
  const b = findBatch(String(getQuery(event).client), getRouterParam(event, 'id') ?? '')
  if (!b) throw createError({ statusCode: 404, statusMessage: 'Import not found' })
  const req = (await readBody<ImportPreviewRequest>(event)) ?? {}
  await mockDelay(300, 700)
  const { error } = previewBatch(b, req)
  if (error) {
    const message = Object.values(error)[0]![0]!
    throw createError({ statusCode: 422, statusMessage: message, data: { message, errors: error } })
  }
  return publicBatch(b)
})
