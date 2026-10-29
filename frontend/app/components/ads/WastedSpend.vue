<script setup lang="ts">
/**
 * Targets and search terms that spent money in the period without a single sale.
 * One ClickUp task can be created for a single row or for everything listed.
 */
import type { Currency, WastedSpendRow } from '~/types/api'

const props = defineProps<{ rows: WastedSpendRow[]; total: number; currency: Currency }>()

const canCreateTasks = useCan('workspace.view')
const modalOpen = ref(false)
const taskFor = ref<WastedSpendRow[]>([])

function openTask(rows: WastedSpendRow[]) {
  taskFor.value = rows
  modalOpen.value = true
}

const taskTitle = computed(() => {
  const rows = taskFor.value
  if (rows.length === 1) return `Negate “${rows[0]!.text}” in ${rows[0]!.campaignName}`
  const mps = [...new Set(rows.map((r) => r.marketplace))].join(', ')
  return `Negate ${rows.length} wasted targets and search terms (${mps})`
})

const taskDescription = computed(() =>
  [
    'Spend with no sales in the selected period. Add as negatives or lower bids:',
    '',
    ...taskFor.value.map(
      (r) =>
        `• ${r.text}: ${formatMoney(r.spend, props.currency, 0)}, ${r.clicks} clicks (${r.marketplace}, ${r.campaignName})`,
    ),
  ].join('\n'),
)
</script>

<template>
  <div class="flex flex-col gap-3">
    <div class="flex flex-wrap items-end justify-between gap-2">
      <div>
        <p class="text-xl font-semibold text-(--metric-negative) num">
          {{ formatMoney(total, props.currency, 0) }}
        </p>
        <p class="text-xs text-muted">on targets with zero sales this period</p>
      </div>
      <UButton
        v-if="canCreateTasks && rows.length"
        size="xs"
        color="neutral"
        variant="outline"
        icon="i-lucide-list-checks"
        label="Create ClickUp task"
        @click="openTask(rows)"
      />
    </div>

    <EmptyState
      v-if="!rows.length"
      icon="i-lucide-badge-check"
      title="No wasted spend"
      description="Every target with spend produced at least one sale."
    />

    <ul v-else class="grid grid-cols-1 lg:grid-cols-2 gap-x-8">
      <li
        v-for="r in rows.slice(0, 10)"
        :key="r.id"
        class="flex items-center gap-3 py-2 border-b border-default"
      >
        <div class="flex-1 min-w-0">
          <p class="text-sm text-highlighted truncate" :title="r.text">{{ r.text }}</p>
          <p class="text-xs text-muted truncate">
            <MarketplaceFlag :code="r.marketplace" class="inline-block align-[-1px] me-1" />
            {{ r.level === 'target' ? 'Target' : 'Search term' }} · {{ r.campaignName }}
          </p>
        </div>
        <div class="text-right shrink-0">
          <p class="text-sm font-medium text-highlighted num">
            {{ formatMoney(r.spend, props.currency, 0) }}
          </p>
          <p class="text-xs text-muted num">{{ r.clicks }} clicks</p>
        </div>
        <UButton
          v-if="canCreateTasks"
          size="xs"
          color="neutral"
          variant="ghost"
          icon="i-lucide-list-plus"
          :aria-label="`Create ClickUp task for ${r.text}`"
          @click="openTask([r])"
        />
      </li>
    </ul>

    <ClickUpTaskModal v-model:open="modalOpen" :title="taskTitle" :description="taskDescription" />
  </div>
</template>
