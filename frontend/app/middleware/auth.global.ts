/** Pages reachable without signing in (password reset links arrive signed out) */
const PUBLIC_PAGES = ['/forgot-password', '/reset-password']

export default defineNuxtRouteMiddleware(async (to) => {
  if (PUBLIC_PAGES.includes(to.path)) return

  const { isLoggedIn, user, fetchMe } = useAuth()
  const isLoginPage = to.path === '/login'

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
