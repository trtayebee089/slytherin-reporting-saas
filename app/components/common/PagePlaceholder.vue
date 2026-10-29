<script setup lang="ts">
// Temporary stand-in used until each page is built in its build-order step.
defineProps<{ title: string; subtitle?: string; step: number; icon: string }>()

const periodLabel = usePeriodLabel()
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader :title="title" :subtitle="subtitle ?? periodLabel" />
    <UCard>
      <EmptyState
        :icon="icon"
        :title="`${title} is built in step ${step}`"
        description="The app shell, navigation and theming are in place. This page fills in once its data layer and components land."
      />
    </UCard>
  </div>
</template>
