import type { Client, CreateClientRequest } from '~~/app/types/api'
import { createClient } from '~~/server/utils/mock/content'
import { mockDelay } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<Client> => {
  const body = await readBody<CreateClientRequest>(event)
  await mockDelay()
  return createClient(body)
})
