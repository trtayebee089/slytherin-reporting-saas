<script setup lang="ts">
import { APP_CONFIG } from '~/config/app'

useHead({
  titleTemplate: (title) => (title ? `${title} · ${APP_CONFIG.name}` : APP_CONFIG.name),
})
</script>

<template>
  <UApp :tooltip="{ delayDuration: 200 }">
    <NuxtLoadingIndicator color="var(--ui-primary)" :height="2" />
    <NuxtLayout>
      <NuxtPage />
    </NuxtLayout>
  </UApp>
</template>
