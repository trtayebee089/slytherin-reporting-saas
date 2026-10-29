import type { InviteUserRequest, TeamMember } from '~~/app/types/api'
import { inviteUser } from '~~/server/utils/mock/content'
import { mockDelay } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<TeamMember> => {
  const body = await readBody<InviteUserRequest>(event)
  await mockDelay()
  return inviteUser(body)
})
