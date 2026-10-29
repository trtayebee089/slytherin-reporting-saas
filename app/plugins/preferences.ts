/**
 * Applies the signed-in user's preferences app-wide. The timezone getter is per request on
 * the server (via $userTimezone) and mirrored into a module variable on the client so
 * formatDate() also works outside components (toasts, event handlers).
 */
export default defineNuxtPlugin(() => {
  const auth = useAuthStore()
  const timezone = () => auth.user?.preferences?.timezone

  if (import.meta.client) {
    watch(timezone, (tz) => setClientTimezone(tz ?? null), { immediate: true })
  }

  return { provide: { userTimezone: timezone } }
})
