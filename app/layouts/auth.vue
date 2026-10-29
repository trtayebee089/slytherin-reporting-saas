<script setup lang="ts">
import { APP_CONFIG } from '~/config/app'
</script>

<template>
  <div class="min-h-svh grid lg:grid-cols-[1fr_minmax(0,560px)]">
    <!-- Brand panel (desktop only) -->
    <aside
      class="hidden lg:flex flex-col justify-between p-10 bg-primary-950 text-white relative overflow-hidden"
      aria-hidden="true"
    >
      <AppLogo class="[&_span]:text-white" />
      <div class="relative z-10 max-w-md">
        <p class="text-3xl font-semibold leading-tight">
          Every marketplace, every ASIN, one weekly story.
        </p>
        <p class="mt-3 text-primary-200 text-sm">
          {{ APP_CONFIG.tagline }} for agency teams and their clients.
        </p>
      </div>
      <p class="text-xs text-primary-300">© {{ new Date().getFullYear() }} {{ APP_CONFIG.name }}</p>
      <svg
        class="absolute -right-24 -bottom-24 size-[520px] opacity-20"
        viewBox="0 0 200 200"
        fill="none"
      >
        <path d="M10 170 L60 120 L95 140 L140 70 L190 30" stroke="currentColor" stroke-width="2" />
        <path d="M10 190 L60 150 L95 165 L140 110 L190 80" stroke="currentColor" stroke-width="1" />
      </svg>
    </aside>

    <main class="flex items-center justify-center p-6 bg-default">
      <div class="w-full max-w-sm">
        <slot />
      </div>
    </main>
  </div>
</template>
