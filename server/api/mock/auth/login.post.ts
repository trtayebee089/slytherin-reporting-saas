import type { LoginRequest, LoginResponse } from '~~/app/types/api'
import { MOCK_USER } from '~~/server/utils/mock/session'
import { mockDelay } from '~~/server/utils/mock/query'

// Placeholder auth: any credentials are accepted
export default defineEventHandler(async (event): Promise<LoginResponse> => {
  await readBody<Partial<LoginRequest>>(event).catch(() => ({}))
  await mockDelay()
  return { token: 'mock-token', expiresIn: 60 * 60 * 24 * 7, user: MOCK_USER }
})
