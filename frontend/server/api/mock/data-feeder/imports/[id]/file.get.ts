import { findBatch } from '~~/server/utils/mock/dataFeeder'

// Mock mode keeps no files; the real API streams the private original upload
export default defineEventHandler((event) => {
  const b = findBatch(String(getQuery(event).client), getRouterParam(event, 'id') ?? '')
  if (!b) throw createError({ statusCode: 404, statusMessage: 'Import not found' })
  throw createError({ statusCode: 410, statusMessage: 'Mock mode does not keep uploaded files.' })
})
