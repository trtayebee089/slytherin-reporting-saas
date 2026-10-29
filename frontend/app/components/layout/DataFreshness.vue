<script setup lang="ts">
import type { FreshnessStatus } from '~/types/api'

defineProps<{ collapsed?: boolean }>()

const ui = useUiStore()

const DOT: Record<FreshnessStatus, string> = {
  fresh: 'bg-success',
  stale: 'bg-warning',
  outdated: 'bg-error',
}
const STATUS_LABEL: Record<FreshnessStatus, string> = {
  fresh: 'Up to date',
  stale: 'Delayed',
  outdated: 'Out of date',
}

const worst = computed<FreshnessStatus>(() => {
  const s = ui.freshness.map((f) => f.status)
  if (s.includes('outdated')) return 'outdated'
  if (s.includes('stale')) return 'stale'
  return 'fresh'
})

// Oldest "data through" date across marketplaces
const oldest = computed(() => ui.freshness.map((f) => f.dataThrough).sort()[0] ?? '')

function shortDate(iso: string) {
  return formatDate(iso, 'MMM D')
}
</script>

<template>
  <UPopover mode="hover" :content="{ side: 'right', align: 'end', sideOffset: 12 }">
    <button
      type="button"
      class="flex items-center gap-2 min-w-0 rounded-md px-2 py-1.5 text-xs text-muted hover:bg-elevated w-full"
      :class="collapsed ? 'justify-center' : ''"
      :aria-label="`Data freshness: ${STATUS_LABEL[worst]}, data through ${shortDate(oldest)}`"
    >
      <span class="relative flex size-2 shrink-0">
        <span :class="[DOT[worst], 'absolute inset-0 rounded-full opacity-40 animate-ping']" />
        <span :class="[DOT[worst], 'relative size-2 rounded-full']" />
      </span>
      <span v-if="!collapsed" class="truncate">Data through {{ shortDate(oldest) }}</span>
    </button>

    <template #content>
      <div class="p-3 w-60">
        <p class="text-xs font-semibold text-highlighted mb-2">Data freshness</p>
        <ul class="space-y-1.5">
          <li
            v-for="f in ui.freshness"
            :key="f.marketplace"
            class="flex items-center gap-2 text-xs"
          >
            <MarketplaceFlag :code="f.marketplace" />
            <span class="font-medium text-default w-6">{{ f.marketplace }}</span>
            <span class="text-muted">Data through {{ shortDate(f.dataThrough) }}</span>
            <span :class="[DOT[f.status], 'ms-auto size-2 rounded-full']" />
            <span class="sr-only">{{ STATUS_LABEL[f.status] }}</span>
          </li>
        </ul>
      </div>
    </template>
  </UPopover>
</template>
