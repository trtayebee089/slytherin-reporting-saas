import type { CogsHistoryResponse } from '~~/app/types/api'
import { costHistory } from '~~/server/utils/mock/dataFeeder'

export default defineEventHandler((event): CogsHistoryResponse => {
  const res = costHistory(String(getQuery(event).client), getRouterParam(event, 'asin') ?? '')
  if (!res) throw createError({ statusCode: 404, statusMessage: 'Product not found' })
  return res
})
