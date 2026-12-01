<script lang="ts">
/** One cell of the breakdown grid: plain text, or a progress bar for actual vs forecast */
export interface BreakdownCell {
  text: string
  cls?: string
  /** Actual ÷ forecast (1 = 100 %); drawn as a bar when set */
  bar?: number | null
  /** Whether the bar is on pace (green) or not (red) */
  good?: boolean | null
}
</script>

<script setup lang="ts">
defineProps<{ cell: BreakdownCell }>()
</script>

<template>
  <span v-if="cell.bar === undefined || cell.bar === null">{{ cell.text }}</span>
  <span v-else class="inline-flex items-center justify-end gap-2 w-full">
    <span class="relative h-2 w-16 overflow-hidden rounded-full bg-accented/60" role="presentation">
      <span
        class="absolute inset-y-0 left-0 rounded-full"
        :class="cell.good ? 'bg-(--metric-positive)' : 'bg-(--metric-negative)'"
        :style="{ width: `${Math.max(0, Math.min(1, cell.bar)) * 100}%` }"
      />
    </span>
    <span
      class="min-w-12 font-medium"
      :class="cell.good ? 'text-(--metric-positive)' : 'text-(--metric-negative)'"
      >{{ cell.text }}</span
    >
  </span>
</template>
