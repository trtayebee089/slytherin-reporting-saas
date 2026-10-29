import type { AsyncData, NuxtError } from '#app'

type Query = Record<string, string | number | boolean | null | undefined>
type FetchOptions = NonNullable<Parameters<typeof $fetch>[1]>
/** Untyped-route fetcher: paths are relative to the API base, not Nitro's internal routes */
type Fetcher = <T>(path: string, options?: FetchOptions) => Promise<T>

/**
 * Typed HTTP client. With NUXT_PUBLIC_USE_MOCKS=true every request goes to the built-in mock
 * routes (/api/mock/...); otherwise to NUXT_PUBLIC_API_BASE_URL. Nothing else changes.
 */
export function useApi() {
  const nuxtApp = useNuxtApp()
  const { public: config } = useRuntimeConfig()
  const token = useCookie<string | null>('auth_token')
  const baseURL = config.useMocks ? '/api/mock' : String(config.apiBaseUrl || '')

  const api = $fetch.create({
    baseURL,
    onRequest({ options }) {
      if (token.value) {
        const headers = new Headers(options.headers)
        headers.set('Authorization', `Bearer ${token.value}`)
        options.headers = headers
      }
    },
    async onResponseError({ request, response }) {
      // Expired or revoked token: drop the session and go to the login page.
      // Auth endpoints handle their own 401s (see useAuth).
      if (response.status === 401 && !String(request).includes('/auth/')) {
        await nuxtApp.runWithContext(() => useAuth().logout())
      }
    },
  }) as Fetcher

  return {
    baseURL,
    get: <T>(path: string, query?: Query) => api<T>(path, { method: 'GET', query }),
    post: <T>(path: string, body?: object, query?: Query) =>
      api<T>(path, { method: 'POST', body, query }),
    put: <T>(path: string, body?: object, query?: Query) =>
      api<T>(path, { method: 'PUT', body, query }),
    patch: <T>(path: string, body?: object, query?: Query) =>
      api<T>(path, { method: 'PATCH', body, query }),
  }
}

/** Remove empty values and sort keys so equal queries produce equal cache keys */
export function cleanQuery(query: Query = {}): Record<string, string> {
  const out: Record<string, string> = {}
  for (const key of Object.keys(query).sort()) {
    const v = query[key]
    if (v !== undefined && v !== null && v !== '') out[key] = String(v)
  }
  return out
}

export interface ApiFetchOptions<T> {
  /** Skip the request while false */
  enabled?: MaybeRefOrGetter<boolean>
  default?: () => T
}

export interface ApiFetchResult<T> {
  /** Latest data; keeps the previous result visible while a new filter combination loads */
  data: Readonly<Ref<T | undefined>>
  pending: Readonly<Ref<boolean>>
  error: Readonly<Ref<NuxtError | undefined>>
  status: AsyncData<T | undefined, NuxtError | undefined>['status']
  refresh: () => Promise<void>
}

/**
 * Reactive GET: refetches whenever `path` or `query` change, without blocking navigation.
 * Previous data stays on screen during refetches so sections show "Updating…" instead of
 * flashing back to skeletons.
 */
export function useApiFetch<T>(
  path: MaybeRefOrGetter<string>,
  query: MaybeRefOrGetter<Query> = {},
  options: ApiFetchOptions<T> = {},
): ApiFetchResult<T> {
  const { get } = useApi()
  const params = computed(() => cleanQuery(toValue(query)))
  const enabled = computed(() => toValue(options.enabled) !== false)
  // Including `enabled` makes the request fire as soon as it flips to true
  const key = computed(
    () => `api${enabled.value ? '' : '-off'}:${toValue(path)}?${new URLSearchParams(params.value)}`,
  )
  const result = useAsyncData<T | undefined>(
    key,
    () => (enabled.value ? get<T>(toValue(path), params.value) : Promise.resolve(undefined)),
    { lazy: true, default: options.default, dedupe: 'cancel' },
  ) as AsyncData<T | undefined, NuxtError | undefined>

  const last = shallowRef<T | undefined>(result.data.value)
  watch(result.data, (v) => {
    if (v !== undefined) last.value = v
  })
  // A changed filter clears the stale copy once the error is known, so errors are not hidden
  watch(result.error, (e) => {
    if (e) last.value = undefined
  })

  return {
    data: computed(() => result.data.value ?? last.value),
    pending: result.pending,
    error: result.error,
    status: result.status,
    refresh: () => result.refresh(),
  }
}
