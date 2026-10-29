<script setup lang="ts">
const filters = useFiltersStore()
const { data: options, pending } = useProductOptions()

const items = computed(() =>
  (options.value ?? []).map((o) => ({
    label: o.title,
    value: o.asin,
    asin: o.asin,
    sku: o.sku ?? '',
    isParent: o.isParent,
    isChild: !!o.parentAsin,
  })),
)

const selected = computed({
  get: () => filters.asins,
  set: (v: string[]) => filters.setAsins(v),
})

const summary = computed(() => {
  const n = filters.asins.length
  if (!n) return 'All products'
  if (n === 1) {
    const o = options.value?.find((x) => x.asin === filters.asins[0])
    return o ? o.title.replace(/^\S+\s\S+\s/, '') : filters.asins[0]
  }
  return `${n} products`
})
</script>

<template>
  <USelectMenu
    v-model="selected"
    :items="items"
    value-key="value"
    multiple
    size="sm"
    icon="i-lucide-package"
    :loading="pending"
    :search-input="{ placeholder: 'Search title, ASIN or SKU…' }"
    :filter-fields="['label', 'asin', 'sku']"
    :content="{ align: 'start' }"
    :ui="{ content: 'min-w-96' }"
    aria-label="Filter products"
    class="w-48"
  >
    <template #default>
      <span class="truncate" :class="filters.asins.length ? 'text-highlighted' : 'text-muted'">{{
        summary
      }}</span>
    </template>
    <template #item-label="{ item }">
      <span class="flex flex-col min-w-0" :class="item.isChild ? 'ps-4' : ''">
        <span class="truncate" :class="item.isParent ? 'font-medium' : ''">{{ item.label }}</span>
        <span class="text-xs text-dimmed font-mono">
          {{ item.asin }}<template v-if="item.isParent"> · parent</template
          ><template v-else-if="item.sku"> · {{ item.sku }}</template>
        </span>
      </span>
    </template>
  </USelectMenu>
</template>
