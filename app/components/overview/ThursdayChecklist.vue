<script setup lang="ts">
/**
 * "Ready for Thursday": the review inputs each marketplace owes before the weekly meeting.
 */
import type { ChecklistItem, MarketplaceCode } from '~/types/api'

const props = defineProps<{ items: ChecklistItem[] }>()
const filters = useFiltersStore()

const ready = computed(() => props.items.filter((i) => i.status === 'ready').length)
const drafts = computed(() => props.items.filter((i) => i.status === 'draft').length)

const groups = computed(() => {
  const by = new Map<MarketplaceCode, ChecklistItem[]>()
  for (const i of props.items) by.set(i.marketplace, [...(by.get(i.marketplace) ?? []), i])
  return [...by.entries()].map(([mp, list]) => ({
    mp,
    list,
    ready: list.filter((i) => i.status === 'ready').length,
  }))
})
</script>

<template>
  <div class="flex flex-col gap-4">
    <div>
      <div class="flex items-baseline justify-between">
        <p class="text-sm text-highlighted">
          <span class="text-xl font-semibold num">{{ ready }}</span>
          <span class="text-muted"> of {{ items.length }} ready</span>
        </p>
        <span class="text-xs text-muted">{{ drafts }} in draft</span>
      </div>
      <UProgress
        :model-value="items.length ? (ready / items.length) * 100 : 0"
        size="sm"
        :color="ready === items.length ? 'success' : 'primary'"
        class="mt-2"
        :aria-label="`${ready} of ${items.length} checklist items ready`"
      />
    </div>

    <div v-for="g in groups" :key="g.mp" class="flex flex-col gap-1.5">
      <div class="flex items-center justify-between">
        <p class="flex items-center gap-1.5 text-xs font-semibold text-highlighted">
          <MarketplaceFlag :code="g.mp" />{{ g.mp }}
        </p>
        <span class="text-xs text-muted num">{{ g.ready }}/{{ g.list.length }}</span>
      </div>
      <ul class="flex flex-col">
        <li v-for="i in g.list" :key="i.id" class="flex items-center justify-between gap-2 py-1">
          <span class="text-sm text-default truncate">{{ i.label }}</span>
          <span class="flex items-center gap-2 shrink-0">
            <span class="text-xs text-dimmed hidden sm:inline">{{ i.owner.split(' ')[0] }}</span>
            <StatusChip :status="i.status" size="xs" />
          </span>
        </li>
      </ul>
    </div>

    <UButton
      :to="{ path: '/reviews/weekly', query: filters.urlQuery }"
      color="neutral"
      variant="outline"
      size="sm"
      icon="i-lucide-file-pen-line"
      label="Open weekly review"
      block
    />
  </div>
</template>
