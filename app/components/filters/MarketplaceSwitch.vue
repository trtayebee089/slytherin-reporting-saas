<script setup lang="ts">
import type { MarketplaceFilter } from '~/types/api'

withDefaults(defineProps<{ size?: 'sm' | 'md' }>(), { size: 'sm' })

const ui = useUiStore()
const filters = useFiltersStore()

const options = computed<MarketplaceFilter[]>(() => ['ALL', ...ui.activeClient.marketplaces])
const buttons = useTemplateRef<HTMLButtonElement[]>('buttons')

// Radio-group keyboard pattern: arrows move and select
function onKey(e: KeyboardEvent, i: number) {
  const n = options.value.length
  const next =
    e.key === 'ArrowRight' || e.key === 'ArrowDown'
      ? (i + 1) % n
      : e.key === 'ArrowLeft' || e.key === 'ArrowUp'
        ? (i - 1 + n) % n
        : -1
  if (next < 0) return
  e.preventDefault()
  filters.setMarketplace(options.value[next]!)
  buttons.value?.[next]?.focus()
}
</script>

<template>
  <div
    role="radiogroup"
    aria-label="Marketplace"
    class="inline-flex items-center gap-0.5 rounded-md bg-elevated p-0.5 ring ring-default"
  >
    <button
      v-for="(mp, i) in options"
      ref="buttons"
      :key="mp"
      type="button"
      role="radio"
      :aria-checked="filters.marketplace === mp"
      :tabindex="filters.marketplace === mp ? 0 : -1"
      class="inline-flex items-center gap-1.5 rounded-[calc(var(--ui-radius)*1.25)] font-medium transition-colors text-muted hover:text-highlighted aria-checked:bg-default aria-checked:text-highlighted aria-checked:shadow-xs aria-checked:ring aria-checked:ring-default"
      :class="size === 'sm' ? 'h-7 px-2 text-xs' : 'h-9 px-3 text-sm flex-1 justify-center'"
      @click="filters.setMarketplace(mp)"
      @keydown="onKey($event, i)"
    >
      <UIcon v-if="mp === 'ALL'" name="i-lucide-globe" class="size-3.5" />
      <MarketplaceFlag v-else :code="mp" />
      {{ mp === 'ALL' ? 'All' : mp }}
    </button>
  </div>
</template>
