import type { AskRequest, AskResponse } from '~~/app/types/api'
import { answer } from '~~/server/utils/mock/content'
import { mockDelay, parseQuery } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<AskResponse> => {
  const body = await readBody<AskRequest>(event)
  const q = parseQuery(event)
  await mockDelay(600, 1200)
  return answer(q, body.question ?? '')
})
