<script setup lang="ts">
/** FBA storage capacity: current use vs limit, plus the next months' limits vs projected use. */
import type { FbaCapacity } from '~/types/api'

defineProps<{ capacity: FbaCapacity }>()
</script>

<template>
  <div class="flex flex-col gap-3">
    <p class="flex items-center gap-1.5 text-sm font-medium text-highlighted">
      <MarketplaceFlag :code="capacity.marketplace" />{{ capacity.marketplace }}
    </p>
    <GaugeChart
      :value="capacity.used"
      :max="capacity.limit"
      :height="140"
      :summary="`FBA capacity used in ${capacity.marketplace}, cubic feet`"
    />
    <ul class="flex flex-col gap-1 text-xs" aria-label="Monthly limits">
      <li
        v-for="m in capacity.months"
        :key="m.month"
        class="flex items-center justify-between gap-2"
      >
        <span class="text-muted">{{ formatDate(`${m.month}-01`, 'MMM YYYY') }}</span>
        <span
          class="num"
          :class="
            m.projectedUse > m.limit ? 'text-(--metric-negative) font-medium' : 'text-default'
          "
        >
          <UIcon
            v-if="m.projectedUse > m.limit"
            name="i-lucide-triangle-alert"
            class="size-3.5 align-[-2px]"
          />
          {{ formatCompact(m.projectedUse) }} / {{ formatCompact(m.limit) }} ft³
          <span v-if="m.projectedUse > m.limit" class="sr-only">(over limit)</span>
        </span>
      </li>
    </ul>
  </div>
</template>
