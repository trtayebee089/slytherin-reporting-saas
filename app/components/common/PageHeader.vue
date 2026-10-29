<script setup lang="ts">
defineProps<{
  title: string
  /** One-line context, e.g. "Oct 8 – Oct 21, 2026 vs Sep 24 – Oct 7, 2026" */
  subtitle?: string
}>()
</script>

<template>
  <header class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
    <div class="min-w-0">
      <h1 class="text-xl font-semibold text-highlighted tracking-tight">{{ title }}</h1>
      <p v-if="subtitle || $slots.subtitle" class="mt-0.5 text-sm text-muted truncate">
        <slot name="subtitle">{{ subtitle }}</slot>
      </p>
    </div>
    <div v-if="$slots.actions" class="flex flex-wrap items-center gap-2">
      <slot name="actions" />
    </div>
  </header>
</template>
