<script setup lang="ts">
import type { Currency, Mover } from '~/types/api'

defineProps<{ title: string; movers: Mover[]; currency: Currency }>()
const filters = useFiltersStore()
</script>

<template>
  <div>
    <h3 class="text-sm font-semibold text-highlighted mb-2">{{ title }}</h3>
    <p v-if="!movers.length" class="text-sm text-muted">None this period.</p>
    <ol v-else class="flex flex-col">
      <li
        v-for="(m, i) in movers"
        :key="m.asin"
        class="flex items-center gap-2 py-1.5 border-b border-default last:border-0 text-sm"
      >
        <span class="w-4 text-xs text-dimmed num">{{ i + 1 }}</span>
        <NuxtLink
          :to="{ path: `/products/${m.asin}`, query: filters.urlQuery }"
          class="flex-1 min-w-0 truncate text-default hover:text-primary"
          :title="m.title"
        >
          {{ m.title }}
        </NuxtLink>
        <span
          class="shrink-0 font-medium num"
          :class="m.delta >= 0 ? 'text-(--metric-positive)' : 'text-(--metric-negative)'"
        >
          {{ m.delta >= 0 ? '+' : '−' }}{{ formatMoney(Math.abs(m.delta), currency, 0) }}
        </span>
        <DeltaBadge :change="m.change" size="xs" variant="text" class="w-14 justify-end" />
      </li>
    </ol>
  </div>
</template>
