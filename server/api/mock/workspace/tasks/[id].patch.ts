import type { TaskUpdateRequest, WorkspaceTask } from '~~/app/types/api'
import { updateTask } from '~~/server/utils/mock/content'
import { mockDelay, parseQuery } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<WorkspaceTask> => {
  const q = parseQuery(event)
  const body = await readBody<TaskUpdateRequest>(event)
  await mockDelay(100, 250)
  const res = updateTask(q.client, getRouterParam(event, 'id') ?? '', body)
  if (!res) throw createError({ statusCode: 404, statusMessage: 'Task not found' })
  return res
})
