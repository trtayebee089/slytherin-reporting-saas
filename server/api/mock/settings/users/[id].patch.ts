import type { Role, TeamMember } from '~~/app/types/api'
import { updateUserRole } from '~~/server/utils/mock/content'
import { mockDelay } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<TeamMember> => {
  const { role } = await readBody<{ role: Role }>(event)
  await mockDelay(150, 300)
  const res = updateUserRole(getRouterParam(event, 'id') ?? '', role)
  if (!res) throw createError({ statusCode: 404, statusMessage: 'User not found' })
  return res
})
