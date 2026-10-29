<script setup lang="ts">
/**
 * Month-to-date spend per campaign against its monthly budget. Sorted by how far each
 * campaign is from an even pace, so over- and under-spenders come first.
 */
import type { BudgetPacingRow } from '~/types/api'
import { currencyFor } from '~/config/app'

const props = defineProps<{ rows: BudgetPacingRow[] }>()

const showAll = ref(false)
const visible = computed(() => (showAll.value ? props.rows : props.rows.slice(0, 6)))
const elapsed = computed(() => props.rows[0]?.elapsed ?? 0)
const counts = computed(() => ({
  over: props.rows.filter((r) => r.status === 'over').length,
  under: props.rows.filter((r) => r.status === 'under').length,
}))

const bar = (s: BudgetPacingRow['status']) =>
  ({ over: 'bg-(--metric-negative)', under: 'bg-info', on_pace: 'bg-(--metric-positive)' })[s]
</script>

<template>
  <div class="flex flex-col gap-4">
    <p class="text-xs text-muted">
      {{ formatPercent(elapsed, 0) }} of the month elapsed ·
      <span class="text-(--metric-negative) font-medium">{{ counts.over }} over-spending</span> ·
      {{ counts.under }} under-spending
    </p>
    <ul class="flex flex-col gap-3">
      <li v-for="r in visible" :key="r.campaignId" class="flex flex-col gap-1.5">
        <div class="flex items-center justify-between gap-2 min-w-0">
          <span class="flex items-center gap-1.5 min-w-0 text-sm">
            <MarketplaceFlag :code="r.marketplace" />
            <UBadge :label="r.type" size="sm" variant="outline" color="neutral" />
            <span class="truncate text-default" :title="r.campaignName">{{ r.campaignName }}</span>
          </span>
          <StatusChip :status="r.status" size="xs" />
        </div>
        <div
          class="relative h-1.5 rounded-full bg-elevated"
          role="progressbar"
          :aria-label="`${r.campaignName} budget used`"
          :aria-valuenow="Math.round((r.spendMtd / r.monthlyBudget) * 100)"
          aria-valuemin="0"
          aria-valuemax="100"
        >
          <div
            class="absolute inset-y-0 left-0 rounded-full"
            :class="bar(r.status)"
            :style="{ width: `${Math.min(100, (r.spendMtd / r.monthlyBudget) * 100)}%` }"
          />
          <div
            class="absolute -inset-y-1 w-0.5 bg-highlighted rounded"
            :style="{ left: `${r.elapsed * 100}%` }"
            aria-hidden="true"
          />
        </div>
        <p class="text-xs text-muted num">
          {{ formatMoney(r.spendMtd, currencyFor(r.marketplace), 0) }} of
          {{ formatMoney(r.monthlyBudget, currencyFor(r.marketplace), 0) }} · pace
          {{ formatPercent(r.pace, 0) }}
        </p>
      </li>
    </ul>
    <UButton
      v-if="rows.length > 6"
      color="neutral"
      variant="ghost"
      size="xs"
      :icon="showAll ? 'i-lucide-chevron-up' : 'i-lucide-chevron-down'"
      :label="showAll ? 'Show fewer' : `Show all ${rows.length} campaigns`"
      class="self-start"
      @click="showAll = !showAll"
    />
  </div>
</template>
