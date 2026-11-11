<script setup lang="ts">
import { APP_CONFIG } from '~/config/app'

// Collapse state is persisted by the ui store (localStorage), not by Nuxt UI
const ui = useUiStore()
const filters = useFiltersStore()
const periodLabel = usePeriodLabel()
const route = useRoute()

// Bootstrap: clients, data freshness and the anchor date for period presets
const { data: meta } = await useAppMeta()
watch(meta, (m) => m && ui.setMeta(m), { immediate: true })

// A link without `mp` opens on the user's default marketplace (Settings › Profile)
filters.setDefaultMarketplace(useAuthStore().user?.preferences?.defaultMarketplace ?? 'ALL')
useFiltersUrlSync()

// Sidebar badge: unread open alerts for the current client and marketplace
const alertCount = useAlerts({ pageSize: 1, status: ['open'] })
watch(
  () => alertCount.data.value?.unread,
  (n) => {
    if (n !== undefined) ui.unreadAlerts = n
  },
  { immediate: true },
)

// A new workspace has no clients yet: every report needs one, so point to Settings › Clients
// instead of letting each page fail with "You don't have access to this data"
const canAddClients = useCan('settings.clients')
const noClients = computed(() => !!meta.value && ui.clients.length === 0)
// The router's current route, not useRoute(): in a layout that only updates once the new page
// has rendered, and the onboarding card replaces the page, so it would never switch back
const router = useRouter()
const showOnboarding = computed(
  () => noClients.value && !router.currentRoute.value.path.startsWith('/settings'),
)

// The panel body is the scroll container, so the router's scroll-to-top never reaches it
watch(
  () => route.path,
  () =>
    nextTick(() =>
      document.querySelector('#dashboard-panel-main [data-slot="body"]')?.scrollTo({ top: 0 }),
    ),
)
</script>

<template>
  <UDashboardGroup
    unit="rem"
    :persistent="false"
    class="print:static print:overflow-visible print:block"
  >
    <a
      href="#main-content"
      class="sr-only focus:not-sr-only focus:fixed focus:left-3 focus:top-3 focus:z-[100] focus:rounded-md focus:bg-primary focus:px-4 focus:py-2 focus:text-sm focus:font-medium focus:text-inverted"
    >
      Skip to content
    </a>
    <UDashboardSidebar
      v-if="!ui.presentMode"
      v-model:collapsed="ui.sidebarCollapsed"
      collapsible
      :default-size="16"
      :min-size="16"
      :max-size="16"
      :collapsed-size="4"
      class="bg-(--app-sidebar) print:hidden"
      :ui="{
        header: 'border-b border-default',
        body: 'gap-2 py-3',
        footer: 'border-t border-default flex-col items-stretch gap-1 py-2',
      }"
    >
      <template #header="{ collapsed }">
        <AppLogo :collapsed="collapsed" :class="collapsed ? 'mx-auto' : ''" />
      </template>

      <template #default="{ collapsed }">
        <ClientSwitcher :collapsed="collapsed" />
        <SidebarNav :collapsed="collapsed" />
      </template>

      <template #footer="{ collapsed }">
        <DataFreshness :collapsed="collapsed" />
        <UDashboardSidebarCollapse
          :label="collapsed ? undefined : 'Collapse'"
          :aria-label="collapsed ? 'Expand sidebar' : 'Collapse sidebar'"
          size="sm"
          class="hidden lg:flex text-muted"
          :class="collapsed ? 'justify-center' : ''"
          block
        />
      </template>
    </UDashboardSidebar>

    <UDashboardPanel id="main" :ui="{ body: 'p-0 sm:p-0 gap-0 sm:gap-0' }">
      <template v-if="!ui.presentMode" #header>
        <AppTopBar class="print:hidden">
          <template #filters>
            <FilterBar />
          </template>
        </AppTopBar>
        <AppBreadcrumbs class="print:hidden" />
      </template>

      <template #body>
        <main
          id="main-content"
          tabindex="-1"
          class="mx-auto w-full max-w-[1600px] p-4 sm:p-6 flex flex-col gap-6 outline-none"
        >
          <!-- Print-only context line (client, marketplace, period); client-only because of the timestamp -->
          <ClientOnly>
            <p class="hidden print:block text-xs text-muted">
              {{ APP_CONFIG.name }} · {{ ui.activeClient.name }} ·
              {{ filters.marketplace === 'ALL' ? 'All marketplaces' : filters.marketplace }} ·
              {{ periodLabel }} · printed {{ formatDate(new Date(), 'MMM D, YYYY h:mm A') }}
            </p>
          </ClientOnly>
          <SectionCard v-if="showOnboarding">
            <EmptyState
              icon="i-lucide-building-2"
              title="No clients yet"
              :description="
                canAddClients
                  ? 'Reports are per client. Add your first client and its Amazon seller IDs, then import its exports in Data Feeder.'
                  : 'You have not been given access to any client yet. Ask an admin to assign you one in Settings › Users.'
              "
            >
              <UButton
                v-if="canAddClients"
                to="/settings?tab=clients"
                icon="i-lucide-plus"
                label="Add your first client"
              />
            </EmptyState>
          </SectionCard>
          <PresentModeShell v-else>
            <slot />
          </PresentModeShell>
        </main>
      </template>
    </UDashboardPanel>
  </UDashboardGroup>
</template>
