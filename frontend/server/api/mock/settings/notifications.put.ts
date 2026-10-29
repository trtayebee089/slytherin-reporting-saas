import type { NotificationPrefs } from '~~/app/types/api'
import { saveNotifications } from '~~/server/utils/mock/content'
import { mockDelay } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<NotificationPrefs> => {
  const body = await readBody<NotificationPrefs>(event)
  await mockDelay()
  return saveNotifications(body)
})
