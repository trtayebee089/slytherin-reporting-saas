import type { CogsResponse } from '~~/app/types/api'
import { cogsRows } from '~~/server/utils/mock/dataFeeder'
import { mockDelay } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<CogsResponse> => {
  const q = getQuery(event)
  await mockDelay()
  const date = String(q.date ?? new Date().toISOString().slice(0, 10))
  const items = cogsRows(
    String(q.client ?? 'wavesrx'),
    String(q.marketplace ?? 'ALL'),
    String(q.search ?? ''),
    String(q.status ?? 'all'),
    date,
  )
  const page = Number(q.page) || 1
  const pageSize = Number(q.pageSize) || 50
  return {
    items: items.slice((page - 1) * pageSize, page * pageSize),
    total: items.length,
    page,
    pageSize,
    date,
  }
})
