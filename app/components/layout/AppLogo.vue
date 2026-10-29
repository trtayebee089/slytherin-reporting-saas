<script setup lang="ts">
import { APP_CONFIG } from '~/config/app'

defineProps<{ collapsed?: boolean }>()
</script>

<template>
  <NuxtLink
    to="/overview"
    class="flex items-center gap-2.5 min-w-0 rounded-md"
    :aria-label="`${APP_CONFIG.name} home`"
  >
    <svg viewBox="0 0 32 32" class="size-7 shrink-0" aria-hidden="true">
      <rect width="32" height="32" rx="8" class="fill-primary" />
      <rect x="7" y="17" width="4" height="8" rx="1" fill="#fff" fill-opacity=".55" />
      <rect x="14" y="12" width="4" height="13" rx="1" fill="#fff" fill-opacity=".8" />
      <rect x="21" y="7" width="4" height="18" rx="1" fill="#fff" />
    </svg>
    <span v-if="!collapsed" class="truncate text-sm font-semibold text-highlighted">
      {{ APP_CONFIG.name }}
    </span>
  </NuxtLink>
</template>
