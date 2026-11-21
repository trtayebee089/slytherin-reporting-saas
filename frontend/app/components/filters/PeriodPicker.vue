<script setup lang="ts">
import { PERIOD_PRESETS } from '~/stores/filters'
import type { PeriodPreset } from '~/types/api'
import { comparisonRange, daysBetween } from '#shared/utils/period'

withDefaults(defineProps<{ block?: boolean }>(), { block: false })

const filters = useFiltersStore()
const open = ref(false)

const presetLabel = computed(
  () => PERIOD_PRESETS.find((p) => p.value === filters.preset)?.short ?? '',
)
const rangeLabel = computed(() => formatPeriod(filters.range.from, filters.range.to))

// Custom range draft, applied on submit
const draft = reactive({ from: '', to: '' })
watch(open, (isOpen) => {
  if (isOpen) Object.assign(draft, filters.range)
})

function choose(p: PeriodPreset) {
  if (p === 'custom') {
    filters.setPreset('custom')
    return
  }
  filters.setPreset(p)
  open.value = false
}

/**
 * Any day up to today can be picked (in the user's timezone); days after "data through" show
 * a notice instead of being blocked, since some marketplaces may already have later data.
 */
const today = computed(() => todayIso())
const draftDays = computed(() =>
  draft.from && draft.to && draft.from <= draft.to ? daysBetween(draft.from, draft.to) + 1 : 0,
)
const draftComparison = computed(() =>
  draftDays.value
    ? comparisonRange({ from: draft.from, to: draft.to }, filters.compare, 'custom')
    : null,
)
const draftError = computed(() =>
  draft.from && draft.to && draft.from > draft.to ? 'The start must be on or before the end.' : '',
)

function applyCustom() {
  if (!draft.from || !draft.to || draftError.value) return
  filters.setCustomRange({ from: draft.from, to: draft.to })
  open.value = false
}
</script>

<template>
  <div class="inline-flex items-center gap-1" :class="block ? 'w-full' : ''">
    <UButton
      color="neutral"
      variant="ghost"
      size="sm"
      icon="i-lucide-chevron-left"
      aria-label="Previous period"
      :disabled="filters.preset === 'custom'"
      @click="filters.step(-1)"
    />
    <UPopover v-model:open="open" :content="{ align: 'start', sideOffset: 6 }">
      <UButton
        color="neutral"
        variant="outline"
        size="sm"
        icon="i-lucide-calendar"
        class="whitespace-nowrap"
        :class="block ? 'flex-1' : ''"
        :aria-label="`Period: ${presetLabel}, ${rangeLabel}. Change period`"
      >
        <span class="text-muted">{{ presetLabel }}</span>
        <span class="font-medium text-highlighted">{{ rangeLabel }}</span>
      </UButton>

      <template #content>
        <div class="w-72 p-2">
          <ul role="listbox" aria-label="Period presets" class="flex flex-col">
            <li v-for="p in PERIOD_PRESETS" :key="p.value">
              <button
                type="button"
                role="option"
                :aria-selected="filters.preset === p.value"
                class="flex w-full items-center justify-between rounded-md px-2.5 py-1.5 text-sm text-default hover:bg-elevated aria-selected:text-primary aria-selected:font-medium"
                @click="choose(p.value)"
              >
                {{ p.label }}
                <UIcon v-if="filters.preset === p.value" name="i-lucide-check" class="size-4" />
              </button>
            </li>
          </ul>
          <form
            v-if="filters.preset === 'custom'"
            class="mt-2 border-t border-default pt-3 px-1 flex flex-col gap-2"
            @submit.prevent="applyCustom"
          >
            <div class="grid grid-cols-2 gap-2">
              <UFormField label="From" size="xs">
                <UInput
                  v-model="draft.from"
                  type="date"
                  size="sm"
                  :max="draft.to || today"
                  class="w-full"
                />
              </UFormField>
              <UFormField label="To" size="xs">
                <UInput
                  v-model="draft.to"
                  type="date"
                  size="sm"
                  :min="draft.from || undefined"
                  :max="today"
                  class="w-full"
                />
              </UFormField>
            </div>
            <p v-if="draftError" class="text-xs text-error" role="alert">{{ draftError }}</p>
            <template v-else-if="draftDays">
              <p class="text-xs text-muted num">
                {{ draftDays }} {{ draftDays === 1 ? 'day' : 'days' }}
                <template v-if="draftComparison">
                  · compared with {{ formatPeriod(draftComparison.from, draftComparison.to) }}
                </template>
              </p>
              <p v-if="draft.to > filters.anchor" class="text-xs text-(--metric-warning)">
                Days after {{ formatDate(filters.anchor, 'MMM D') }} may be incomplete for some
                marketplaces.
              </p>
            </template>
            <UButton
              type="submit"
              size="sm"
              block
              label="Apply range"
              :disabled="!draft.from || !draft.to || !!draftError"
            />
          </form>
          <p class="mt-2 px-2.5 text-xs text-dimmed">
            Data through {{ formatDate(filters.anchor, 'MMM D, YYYY') }}
          </p>
        </div>
      </template>
    </UPopover>
    <UButton
      color="neutral"
      variant="ghost"
      size="sm"
      icon="i-lucide-chevron-right"
      aria-label="Next period"
      :disabled="!filters.canStepForward"
      @click="filters.step(1)"
    />
  </div>
</template>
