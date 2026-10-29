<script setup lang="ts">
import { COMPARE_OPTIONS } from '~/stores/filters'
import type { CompareMode } from '~/types/api'

const filters = useFiltersStore()

const value = computed({
  get: () => filters.compare,
  set: (v: CompareMode) => filters.setCompare(v),
})
</script>

<template>
  <USelect
    v-model="value"
    :items="COMPARE_OPTIONS"
    value-key="value"
    size="sm"
    icon="i-lucide-git-compare-arrows"
    aria-label="Compare to"
    class="min-w-52"
  />
</template>
