import type { AlertsResponse } from '~~/app/types/api'
import { listAlerts } from '~~/server/utils/mock/alerts'
import { csvParam, mockDelay, paginate, parseQuery } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<AlertsResponse> => {
  const q = parseQuery(event)
  await mockDelay()
  const severity = csvParam(q.raw.severity)
  const source = csvParam(q.raw.source)
  const status = csvParam(q.raw.status)
  const owner = csvParam(q.raw.owner)
  const scoped = listAlerts(q.client).filter(
    (a) => q.mps.includes(a.marketplace) && (!q.asins || !a.asin || q.asins.has(a.asin)),
  )
  const rows = scoped.filter(
    (a) =>
      (!severity || severity.includes(a.severity)) &&
      (!source || source.includes(a.source)) &&
      (!status || status.includes(a.status)) &&
      (!owner || owner.includes(a.owner ?? 'unassigned')),
  )
  return {
    ...paginate(rows, q),
    unread: scoped.filter((a) => !a.read && a.status === 'open').length,
  }
})
