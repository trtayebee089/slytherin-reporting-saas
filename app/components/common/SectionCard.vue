<script setup lang="ts">
/**
 * Card with a title row and built-in loading / error / empty states, so every data
 * section on every page behaves the same way.
 */
import type { NuxtError } from '#app'

const props = withDefaults(
  defineProps<{
    title?: string
    description?: string
    loading?: boolean
    error?: NuxtError | Error | null
    empty?: boolean
    emptyTitle?: string
    emptyDescription?: string
    emptyIcon?: string
    skeleton?: 'kpi' | 'chart' | 'table' | 'list' | 'text'
    skeletonHeight?: number
    /** Remove body padding (tables run edge to edge) */
    flush?: boolean
    /** Anchor for present mode navigation */
    presentSection?: boolean
  }>(),
  {
    title: undefined,
    description: undefined,
    loading: false,
    error: null,
    empty: false,
    emptyTitle: 'No data for this selection',
    emptyDescription: 'Try a different marketplace, period or product filter.',
    emptyIcon: 'i-lucide-inbox',
    skeleton: 'chart',
    skeletonHeight: 240,
    flush: false,
    presentSection: true,
  },
)

const emit = defineEmits<{ retry: [] }>()

// Show the skeleton only before the first load; later refreshes keep the old content visible
const state = computed(() => {
  if (props.error) return 'error'
  if (props.loading && props.empty) return 'loading'
  if (props.empty) return 'empty'
  return 'ready'
})
</script>

<template>
  <section
    class="card flex flex-col min-w-0"
    :data-present-section="presentSection ? '' : undefined"
    :aria-busy="loading"
  >
    <header
      v-if="title || $slots.header || $slots.actions"
      class="flex flex-wrap items-start justify-between gap-x-4 gap-y-2 px-4 pt-4"
      :class="flush ? 'pb-3 border-b border-default' : ''"
    >
      <slot name="header">
        <div class="min-w-0">
          <h2 class="text-sm font-semibold text-highlighted">{{ title }}</h2>
          <p v-if="description" class="mt-0.5 text-xs text-muted">{{ description }}</p>
        </div>
      </slot>
      <div v-if="$slots.actions" class="flex flex-wrap items-center gap-2">
        <slot name="actions" />
      </div>
    </header>

    <div class="relative flex-1 min-w-0" :class="flush ? '' : 'p-4'">
      <ErrorState
        v-if="state === 'error'"
        compact
        :message="friendlyError(error)"
        :retrying="loading"
        @retry="emit('retry')"
      />
      <SkeletonCard
        v-else-if="state === 'loading'"
        :variant="skeleton"
        :height="skeletonHeight"
        :framed="false"
        :class="flush ? 'p-4' : ''"
      />
      <EmptyState
        v-else-if="state === 'empty'"
        :title="emptyTitle"
        :description="emptyDescription"
        :icon="emptyIcon"
      />
      <template v-else>
        <slot />
        <div
          v-if="loading"
          class="absolute top-2 right-3 flex items-center gap-1 text-xs text-muted"
          aria-live="polite"
        >
          <UIcon name="i-lucide-loader-circle" class="size-3.5 animate-spin" />
          Updating…
        </div>
      </template>
    </div>

    <footer v-if="$slots.footer" class="border-t border-default px-4 py-3">
      <slot name="footer" />
    </footer>
  </section>
</template>
