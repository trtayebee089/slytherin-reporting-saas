import type { AmazonFeeEntry, SaveFeeRequest } from '~~/app/types/api'
import { currentFee, saveFee } from '~~/server/utils/mock/dataFeeder'

export default defineEventHandler(async (event): Promise<AmazonFeeEntry> => {
  const client = String(getQuery(event).client)
  const current = currentFee(client, getRouterParam(event, 'entryId') ?? '')
  if (!current) throw createError({ statusCode: 404, statusMessage: 'Fee entry not found' })
  const req = await readBody<SaveFeeRequest>(event)
  if (!req.reason) {
    throw createError({
      statusCode: 422,
      statusMessage: 'Give a reason for the correction.',
      data: {
        message: 'Give a reason for the correction.',
        errors: { reason: ['Give a reason for the correction.'] },
      },
    })
  }
  if (current.status !== 'active')
    throw createError({ statusCode: 409, statusMessage: 'Only an active fee can be corrected.' })
  const res = saveFee(client, req, current)
  if (res.status)
    throw createError({
      statusCode: res.status,
      statusMessage: res.message,
      data: { message: res.message },
    })
  return res.entry!
})
