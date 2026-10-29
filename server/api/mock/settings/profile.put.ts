import type { UpdateProfileRequest, UserProfile } from '~~/app/types/api'
import { saveProfile } from '~~/server/utils/mock/content'
import { mockDelay } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<UserProfile> => {
  const body = await readBody<UpdateProfileRequest>(event)
  await mockDelay()
  return saveProfile(body)
})
