import { defineStore } from 'pinia'
import { useLocalStorage } from '@vueuse/core'
import type { Client, MarketplaceFreshness, MetaResponse } from '~/types/api'

export const useUiStore = defineStore('ui', () => {
  // Read after mount so server and client render the same markup first
  const sidebarCollapsed = useLocalStorage('ui:sidebar-collapsed', false, { initOnMounted: true })

  /** Filled from GET /meta by the app layout */
  const allClients = ref<Client[]>([])
  const freshness = ref<MarketplaceFreshness[]>([])

  const auth = useAuthStore()
  const filters = useFiltersStore()

  /** Clients the signed-in user may open */
  const clients = computed(() => {
    const allowed = auth.user?.clients
    return allowed?.length
      ? allClients.value.filter((c) => allowed.includes(c.id))
      : allClients.value
  })

  const activeClient = computed<Client>(
    () =>
      clients.value.find((c) => c.id === filters.client) ??
      clients.value[0] ?? {
        id: filters.client,
        name: allClients.value.length ? filters.client : 'No client yet',
        marketplaces: [],
        timezone: 'UTC',
        sellerIds: {},
      },
  )

  /** Open, unread alerts for the sidebar badge (set by the layout and the Alerts page) */
  const unreadAlerts = ref(0)

  const presentMode = ref(false)

  function setMeta(meta: MetaResponse) {
    allClients.value = meta.clients
    freshness.value = meta.freshness
    filters.setAnchor(meta.dataThrough)
    // The default (or linked) client may not be one this user can open: fall back to the first
    // accessible client instead of requesting data the API will refuse
    const first = clients.value[0]
    if (first && !clients.value.some((c) => c.id === filters.client)) filters.setClient(first.id)
  }

  return {
    sidebarCollapsed,
    clients,
    activeClient,
    freshness,
    unreadAlerts,
    presentMode,
    setMeta,
  }
})
