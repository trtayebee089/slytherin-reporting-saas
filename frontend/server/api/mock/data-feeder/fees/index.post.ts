import type { AmazonFeeEntry, SaveFeeRequest } from '~~/app/types/api'
import { saveFee } from '~~/server/utils/mock/dataFeeder'
import { mockDelay } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<AmazonFeeEntry> => {
  const req = await readBody<SaveFeeRequest>(event)
  await mockDelay(150, 300)
  const res = saveFee(String(getQuery(event).client), req)
  if (res.status)
    throw createError({
      statusCode: res.status,
      statusMessage: res.message,
      data: { message: res.message },
    })
  setResponseStatus(event, 201)
  return res.entry!
})
