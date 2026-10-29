import type { MeResponse } from '~~/app/types/api'
import { MOCK_USER } from '~~/server/utils/mock/session'

export default defineEventHandler((event): MeResponse => {
  if (!getHeader(event, 'authorization')?.startsWith('Bearer ')) {
    throw createError({ statusCode: 401, statusMessage: 'Unauthorized' })
  }
  return MOCK_USER
})
