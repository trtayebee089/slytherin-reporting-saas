import type { CreateNoteRequest, ProductNote } from '~~/app/types/api'
import { addNote } from '~~/server/utils/mock/notes'
import { mockDelay, parseQuery } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<ProductNote> => {
  const q = parseQuery(event)
  const asin = (getRouterParam(event, 'asin') ?? '').toUpperCase()
  if (!q.catalog.byAsin.has(asin)) {
    throw createError({ statusCode: 404, statusMessage: 'Product not found' })
  }
  const { body } = await readBody<CreateNoteRequest>(event)
  if (!body?.trim()) throw createError({ statusCode: 422, statusMessage: 'Note is empty' })
  await mockDelay(150, 300)
  return addNote(q.client, asin, body.trim())
})
