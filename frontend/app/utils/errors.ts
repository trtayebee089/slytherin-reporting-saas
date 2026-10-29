/**
 * Turn fetch / Nuxt errors into a sentence a user can act on (raw messages contain URLs).
 */
export function friendlyError(error: unknown): string {
  if (!error) return ''
  const e = error as {
    statusCode?: number
    status?: number
    statusMessage?: string
    message?: string
  }
  const status = e.statusCode ?? e.status
  if (status === undefined || status === 0) {
    return 'Can’t reach the server. Check your connection and try again.'
  }
  if (status === 401) return 'Your session has expired. Please sign in again.'
  if (status === 403) return 'You don’t have access to this data.'
  if (status === 404) return 'This item no longer exists or was moved.'
  if (status === 429) return 'Too many requests. Wait a moment and try again.'
  if (status >= 500)
    return `The data service is temporarily unavailable (${status}). Try again in a moment.`
  return e.statusMessage || 'The request failed. Try again.'
}
