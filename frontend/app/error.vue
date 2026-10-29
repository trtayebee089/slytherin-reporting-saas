<script setup lang="ts">
/**
 * Global error page (404 and unexpected errors), styled like the app.
 * Rendered outside the layouts, so it stands alone.
 */
import type { NuxtError } from '#app'
import { APP_CONFIG } from '~/config/app'

const props = defineProps<{ error: NuxtError }>()

const is404 = computed(() => props.error.statusCode === 404)

const copy = computed(() =>
  is404.value
    ? {
        code: '404',
        title: 'Page not found',
        body: 'The page you’re looking for doesn’t exist or was moved. Check the address, or head back to the overview.',
        icon: 'i-lucide-map-pinned',
      }
    : {
        code: String(props.error.statusCode || 500),
        title: 'Something went wrong',
        body: 'An unexpected error stopped this page from loading. Try again, and if it keeps happening let the team know.',
        icon: 'i-lucide-bug',
      },
)

useHead({ title: copy.value.title })

const showDetails = import.meta.dev && !is404.value

function home() {
  clearError({ redirect: '/overview' })
}
function retry() {
  clearError()
  if (import.meta.client) window.location.reload()
}
function back() {
  if (import.meta.client && window.history.length > 1) window.history.back()
  else home()
}
</script>

<template>
  <UApp>
    <div class="min-h-svh bg-(--app-bg) flex flex-col">
      <header class="flex h-14 items-center px-6 border-b border-default bg-default">
        <AppLogo />
      </header>
      <main class="flex flex-1 items-center justify-center p-6">
        <div
          class="card w-full max-w-lg p-8 text-center flex flex-col items-center gap-4"
          role="alert"
        >
          <div class="grid size-14 place-items-center rounded-full bg-primary/10 text-primary">
            <UIcon :name="copy.icon" class="size-7" />
          </div>
          <p class="text-sm font-semibold tracking-widest text-primary num">{{ copy.code }}</p>
          <h1 class="text-2xl font-semibold text-highlighted tracking-tight">{{ copy.title }}</h1>
          <p class="text-sm text-muted max-w-sm">{{ copy.body }}</p>
          <div class="mt-2 flex flex-wrap justify-center gap-2">
            <UButton icon="i-lucide-layout-dashboard" label="Go to overview" @click="home" />
            <UButton
              v-if="!is404"
              color="neutral"
              variant="outline"
              icon="i-lucide-rotate-cw"
              label="Try again"
              @click="retry"
            />
            <UButton
              color="neutral"
              variant="ghost"
              icon="i-lucide-arrow-left"
              label="Go back"
              @click="back"
            />
          </div>
          <details v-if="showDetails" class="mt-4 w-full text-left">
            <summary class="cursor-pointer text-xs text-muted">Error details (dev only)</summary>
            <pre class="mt-2 max-h-48 overflow-auto rounded-md bg-elevated p-3 text-xs"
              >{{ error.message }}
{{ error.stack }}</pre>
          </details>
        </div>
      </main>
      <footer class="py-4 text-center text-xs text-dimmed">
        © {{ new Date().getFullYear() }} {{ APP_CONFIG.name }}
      </footer>
    </div>
  </UApp>
</template>
