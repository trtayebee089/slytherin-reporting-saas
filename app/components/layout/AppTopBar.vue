<script setup lang="ts">
const { public: config } = useRuntimeConfig()
</script>

<template>
  <UDashboardNavbar class="bg-default" :ui="{ root: 'gap-3', left: 'flex-1 min-w-0' }">
    <template #left>
      <AppLogo collapsed class="lg:hidden" />
      <!-- FilterBar (marketplace, period, compare, products) mounts here in step 3 -->
      <slot name="filters" />
    </template>

    <template #right>
      <UBadge
        v-if="config.useMocks"
        color="warning"
        variant="subtle"
        size="sm"
        icon="i-lucide-flask-conical"
        label="Demo data"
        class="hidden sm:inline-flex"
      />
      <ThemeToggle />
      <UserMenu />
    </template>
  </UDashboardNavbar>
</template>
