<script setup lang="ts">
// Collapse state is persisted by the ui store (localStorage), not by Nuxt UI
const ui = useUiStore()

// Bootstrap: clients, data freshness and the anchor date for period presets
const { data: meta } = await useAppMeta()
watch(meta, (m) => m && ui.setMeta(m), { immediate: true })

useFiltersUrlSync()

// The panel body is the scroll container, so the router's scroll-to-top never reaches it
const route = useRoute()
watch(
  () => route.path,
  () =>
    nextTick(() =>
      document.querySelector('#dashboard-panel-main [data-slot="body"]')?.scrollTo({ top: 0 }),
    ),
)
</script>

<template>
  <UDashboardGroup unit="rem" :persistent="false">
    <UDashboardSidebar
      v-if="!ui.presentMode"
      v-model:collapsed="ui.sidebarCollapsed"
      collapsible
      :default-size="16"
      :min-size="16"
      :max-size="16"
      :collapsed-size="4"
      class="bg-(--app-sidebar)"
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
        <AppTopBar>
          <template #filters>
            <FilterBar />
          </template>
        </AppTopBar>
        <AppBreadcrumbs />
      </template>

      <template #body>
        <main class="mx-auto w-full max-w-[1600px] p-4 sm:p-6 flex flex-col gap-6">
          <PresentModeShell>
            <slot />
          </PresentModeShell>
        </main>
      </template>
    </UDashboardPanel>
  </UDashboardGroup>
</template>
