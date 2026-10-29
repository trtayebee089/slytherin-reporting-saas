<script setup lang="ts">
const filters = useFiltersStore()
const open = ref(false)

const activeCount = computed(
  () =>
    (filters.marketplace !== 'ALL' ? 1 : 0) +
    (filters.asins.length ? 1 : 0) +
    (filters.preset !== 'biweek' || filters.offset ? 1 : 0) +
    (filters.compare !== 'previous' ? 1 : 0),
)

const compactLabel = computed(() => {
  const mp = filters.marketplace === 'ALL' ? 'All' : filters.marketplace
  return `${mp} · ${formatPeriod(filters.range.from, filters.range.to)}`
})
</script>

<template>
  <!-- Wide screens: inline controls -->
  <div class="hidden xl:flex items-center gap-2 min-w-0" role="toolbar" aria-label="Report filters">
    <MarketplaceSwitch />
    <PeriodPicker />
    <CompareSelect />
    <ProductMultiSelect />
  </div>

  <!-- Narrow screens: summary button opening a panel -->
  <div class="xl:hidden min-w-0">
    <UButton
      color="neutral"
      variant="outline"
      size="sm"
      icon="i-lucide-sliders-horizontal"
      class="max-w-full"
      :aria-label="`Filters: ${compactLabel}. Open filters`"
      @click="open = true"
    >
      <span class="truncate">{{ compactLabel }}</span>
      <UBadge v-if="activeCount" :label="String(activeCount)" size="sm" variant="subtle" />
    </UButton>

    <USlideover v-model:open="open" title="Filters" side="right" :ui="{ content: 'max-w-sm' }">
      <template #body>
        <div class="flex flex-col gap-5">
          <UFormField label="Marketplace">
            <MarketplaceSwitch size="md" class="w-full" />
          </UFormField>
          <UFormField label="Period">
            <PeriodPicker block />
          </UFormField>
          <UFormField label="Compare to">
            <CompareSelect class="w-full" />
          </UFormField>
          <UFormField label="Products">
            <ProductMultiSelect class="w-full" />
          </UFormField>
        </div>
      </template>
      <template #footer>
        <div class="flex w-full gap-2">
          <UButton
            color="neutral"
            variant="outline"
            label="Reset"
            class="flex-1 justify-center"
            @click="filters.reset()"
          />
          <UButton label="Done" class="flex-1 justify-center" @click="open = false" />
        </div>
      </template>
    </USlideover>
  </div>
</template>
