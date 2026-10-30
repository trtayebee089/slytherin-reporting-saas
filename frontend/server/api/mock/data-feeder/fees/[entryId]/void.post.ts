import type { AmazonFeeEntry } from '~~/app/types/api'
import { currentFee, voidFee } from '~~/server/utils/mock/dataFeeder'

export default defineEventHandler(async (event): Promise<AmazonFeeEntry> => {
  const fee = currentFee(String(getQuery(event).client), getRouterParam(event, 'entryId') ?? '')
  if (!fee) throw createError({ statusCode: 404, statusMessage: 'Fee entry not found' })
  if (fee.status !== 'active')
    throw createError({ statusCode: 409, statusMessage: 'Only an active fee can be voided.' })
  const { reason } = await readBody<{ reason: string }>(event)
  voidFee(fee, reason)
  const { client: _c, ...rest } = fee
  return rest
})
