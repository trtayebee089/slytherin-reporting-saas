import type { ImportBatchesResponse } from '~~/app/types/api'
import { listBatches } from '~~/server/utils/mock/dataFeeder'
import { mockDelay } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<ImportBatchesResponse> => {
  const q = getQuery(event)
  await mockDelay()
  const items = listBatches(String(q.client ?? 'wavesrx')).filter(
    (b) => (!q.importType || b.importType === q.importType) && (!q.status || b.status === q.status),
  )
  const page = Number(q.page) || 1
  const pageSize = Number(q.pageSize) || 25
  return {
    items: items.slice((page - 1) * pageSize, page * pageSize),
    total: items.length,
    page,
    pageSize,
  }
})
