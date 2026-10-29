import type { MonthlyGoal, UpdateGoalsRequest } from '~~/app/types/api'
import { saveGoals } from '~~/server/utils/mock/content'
import { mockDelay, parseQuery } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<MonthlyGoal[]> => {
  const q = parseQuery(event)
  const body = await readBody<UpdateGoalsRequest>(event)
  await mockDelay()
  return saveGoals(q.client, body)
})
