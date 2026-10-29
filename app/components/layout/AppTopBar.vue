<script setup lang="ts">
const { public: config } = useRuntimeConfig()
const ui = useUiStore()
</script>

<template>
  <UDashboardNavbar
    class="bg-default"
    :ui="{ root: 'gap-3', left: 'flex-1 min-w-0', right: 'gap-1' }"
  >
    <template #left>
      <AppLogo collapsed class="lg:hidden" />
      <slot name="filters" />
    </template>

    <template #right>
      <UTooltip v-if="config.useMocks" text="Showing demo data (mock API)">
        <UBadge
          color="warning"
          variant="subtle"
          size="sm"
          icon="i-lucide-flask-conical"
          class="me-1 shrink-0"
          aria-label="Demo data"
        >
          <span class="hidden 2xl:inline">Demo data</span>
        </UBadge>
      </UTooltip>
      <UTooltip text="Present (full screen, ←/→ to move between sections)">
        <UButton
          color="neutral"
          variant="ghost"
          icon="i-lucide-presentation"
          aria-label="Enter presentation mode"
          class="hidden sm:inline-flex"
          @click="ui.presentMode = true"
        />
      </UTooltip>
      <ExportMenu />
      <ThemeToggle />
      <UserMenu />
    </template>
  </UDashboardNavbar>
</template>
