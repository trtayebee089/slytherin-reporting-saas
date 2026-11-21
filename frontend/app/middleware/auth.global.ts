/** Pages reachable without signing in (password reset links arrive signed out) */
const PUBLIC_PAGES = ['/forgot-password', '/reset-password']

export default defineNuxtRouteMiddleware(async (to) => {
  // The static host redirects /reset-password to /reset-password/ (each page is a folder), so
  // compare paths without the trailing slash
  const path = to.path.replace(/\/+$/, '') || '/'
  if (PUBLIC_PAGES.includes(path)) return

  const { isLoggedIn, user, fetchMe } = useAuth()
  const isLoginPage = path === '/login'

  if (!isLoggedIn.value) {
    if (isLoginPage) return
    return navigateTo({ path: '/login', query: { redirect: to.fullPath } })
  }

  if (isLoginPage) return navigateTo('/overview')

  // Token present but store empty (reload / SSR): restore the user, or sign in again
  if (!user.value && !(await fetchMe())) {
    return navigateTo({ path: '/login', query: { redirect: to.fullPath } })
  }

  // Role-based route guard, e.g. client viewers cannot open /profit
  const { canVisit } = usePermissions()
  if (!canVisit(to.path)) {
    return navigateTo('/overview')
  }
})
