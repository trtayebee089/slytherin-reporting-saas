import type { ProductCostEntry, SaveCostRequest } from '~~/app/types/api'
import { saveCost } from '~~/server/utils/mock/dataFeeder'
import { mockDelay } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<ProductCostEntry> => {
  const req = await readBody<SaveCostRequest>(event)
  await mockDelay(150, 300)
  const res = saveCost(String(getQuery(event).client), req)
  if (res.status === 404) throw createError({ statusCode: 404, statusMessage: 'Product not found' })
  if (res.error) {
    const message = Object.values(res.error)[0]![0]!
    throw createError({
      statusCode: 422,
      statusMessage: message,
      data: { message, errors: res.error },
    })
  }
  setResponseStatus(event, 201)
  return res.entry!
})
