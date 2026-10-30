import type { FeeHistoryResponse } from '~~/app/types/api'
import { feeHistory } from '~~/server/utils/mock/dataFeeder'

export default defineEventHandler((event): FeeHistoryResponse => {
  const res = feeHistory(String(getQuery(event).client), getRouterParam(event, 'entryId') ?? '')
  if (!res) throw createError({ statusCode: 404, statusMessage: 'Fee entry not found' })
  return { ...res, versions: res.versions.map(({ client: _c, ...v }) => v) }
})
