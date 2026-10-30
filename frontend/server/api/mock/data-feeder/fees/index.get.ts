import type { FeesResponse } from '~~/app/types/api'
import { listFees } from '~~/server/utils/mock/dataFeeder'
import { mockDelay } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<FeesResponse> => {
  const q = getQuery(event)
  await mockDelay()
  const items = listFees(
    String(q.client ?? 'wavesrx'),
    String(q.market ?? 'ALL'),
    String(q.status ?? 'active'),
  )
  const totals = new Map<string, { currency: string; total: number; count: number }>()
  for (const f of items.filter((x) => x.status === 'active')) {
    const t = totals.get(f.currency) ?? { currency: f.currency, total: 0, count: 0 }
    t.total = Math.round((t.total + f.amount) * 100) / 100
    t.count++
    totals.set(f.currency, t)
  }
  const page = Number(q.page) || 1
  const pageSize = Number(q.pageSize) || 50
  return {
    items: items.slice((page - 1) * pageSize, page * pageSize).map(({ client: _c, ...f }) => f),
    total: items.length,
    page,
    pageSize,
    totals: [...totals.values()],
  }
})
