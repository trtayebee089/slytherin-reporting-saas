import type { ImportRowsResponse } from '~~/app/types/api'
import { findBatch } from '~~/server/utils/mock/dataFeeder'

export default defineEventHandler((event): ImportRowsResponse => {
  const q = getQuery(event)
  const b = findBatch(String(q.client), getRouterParam(event, 'id') ?? '')
  if (!b) throw createError({ statusCode: 404, statusMessage: 'Import not found' })
  const statuses = q.status ? String(q.status).split(',') : null
  const items = b.outcomes.filter((o) => !statuses || statuses.includes(o.status))
  const page = Number(q.page) || 1
  const pageSize = Number(q.pageSize) || 50
  return {
    items: items.slice((page - 1) * pageSize, page * pageSize),
    total: items.length,
    page,
    pageSize,
  }
})
