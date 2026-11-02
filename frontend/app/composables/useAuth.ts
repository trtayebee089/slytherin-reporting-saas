import type { AuthUser, LoginRequest, LoginResponse, MeResponse } from '~/types/api'

const TOKEN_COOKIE = 'auth_token'
const SEVEN_DAYS = 60 * 60 * 24 * 7
/** Keep the sign-in spinner visible long enough to register */
const MIN_LOGIN_MS = 600

/** Only allow same-origin paths as post-login targets (no open redirects). */
export function safeRedirect(target: unknown, fallback = '/overview'): string {
  if (typeof target !== 'string' || !target.startsWith('/') || target.startsWith('//')) {
    return fallback
  }
  return target.startsWith('/login') ? fallback : target
}

export function useAuth() {
  const store = useAuthStore()
  const api = useApi()
  // JS-readable by design (SSR and the browser both send it as a bearer token); HTTPS-only
  // outside development. See docs/architecture.md for the remaining XSS risk and the BFF plan.
  const token = useCookie<string | null>(TOKEN_COOKIE, {
    maxAge: SEVEN_DAYS,
    sameSite: 'lax',
    secure: !import.meta.dev,
    default: () => null,
  })
  async function login(credentials: Partial<LoginRequest> = {}): Promise<AuthUser> {
    // POST /auth/login: the API verifies the credentials and returns a Sanctum bearer token
    const body: LoginRequest = { email: '', password: '', remember: true, ...credentials }
    const [res] = await Promise.all([
      api.post<LoginResponse>('/auth/login', body),
      new Promise((resolve) => setTimeout(resolve, MIN_LOGIN_MS)),
    ])
    token.value = res.token
    store.setUser(res.user)
    return res.user
  }

  /** Restore the user for an existing token (page reload, SSR). Clears the session on failure. */
  async function fetchMe(): Promise<AuthUser | null> {
    if (!token.value) return null
    try {
      const user = await api.get<MeResponse>('/auth/me')
      store.setUser(user)
      return user
    } catch {
      token.value = null
      store.clear()
      return null
    }
  }

  async function logout() {
    const previous = token.value
    token.value = null
    store.clear()
    // Best effort: revoke the token server-side
    if (previous) {
      $fetch('/auth/logout', {
        baseURL: api.baseURL,
        method: 'POST',
        headers: { Authorization: `Bearer ${previous}` },
      }).catch(() => {})
    }
    await navigateTo('/login')
  }

  return {
    token: readonly(token),
    user: computed(() => store.user),
    isLoggedIn: computed(() => !!token.value),
    login,
    fetchMe,
    logout,
  }
}
