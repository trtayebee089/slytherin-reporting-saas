import type { ImportBatchDetail } from '~~/app/types/api'
import { confirmBatch, findBatch, publicBatch } from '~~/server/utils/mock/dataFeeder'
import { mockDelay } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<ImportBatchDetail> => {
  const b = findBatch(String(getQuery(event).client), getRouterParam(event, 'id') ?? '')
  if (!b) throw createError({ statusCode: 404, statusMessage: 'Import not found' })
  const { previewHash } = (await readBody<{ previewHash: string }>(event)) ?? { previewHash: '' }
  await mockDelay(400, 800)
  const problem = confirmBatch(b, previewHash)
  if (problem)
    throw createError({ statusCode: 409, statusMessage: problem, data: { message: problem } })
  return publicBatch(b)
})
