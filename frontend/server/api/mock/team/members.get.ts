import type { TeamMembersResponse } from '~~/app/types/api'
import { getUsers } from '~~/server/utils/mock/content'
import { mockDelay } from '~~/server/utils/mock/query'

export default defineEventHandler(async (): Promise<TeamMembersResponse> => {
  await mockDelay(100, 200)
  return getUsers().filter((u) => u.status === 'active' && u.role !== 'client_viewer')
})
