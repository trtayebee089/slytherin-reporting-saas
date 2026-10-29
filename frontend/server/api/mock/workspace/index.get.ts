import type { WorkspaceResponse } from '~~/app/types/api'
import { getWorkspace } from '~~/server/utils/mock/content'
import { mockDelay, parseQuery } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<WorkspaceResponse> => {
  const q = parseQuery(event)
  await mockDelay()
  return getWorkspace(q.client, q.mps)
})
