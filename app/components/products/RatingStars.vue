<script setup lang="ts">
const props = withDefaults(
  defineProps<{ rating: number; count?: number | null; size?: 'xs' | 'sm' }>(),
  { count: null, size: 'sm' },
)

const STAR =
  'M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01z'

/** Fill per star, 0–1 */
const fills = computed(() =>
  Array.from({ length: 5 }, (_, i) => Math.max(0, Math.min(1, props.rating - i))),
)

const label = computed(
  () =>
    `Rated ${props.rating.toFixed(1)} out of 5${props.count !== null ? `, ${props.count} reviews` : ''}`,
)
</script>

<template>
  <span class="inline-flex items-center gap-1" role="img" :aria-label="label">
    <span class="inline-flex gap-px" aria-hidden="true">
      <span
        v-for="(f, i) in fills"
        :key="i"
        class="relative inline-block"
        :class="size === 'xs' ? 'size-3' : 'size-3.5'"
      >
        <svg viewBox="0 0 24 24" class="absolute inset-0 size-full fill-(--ui-border-accented)">
          <path :d="STAR" />
        </svg>
        <span class="absolute inset-y-0 left-0 overflow-hidden" :style="{ width: `${f * 100}%` }">
          <svg
            viewBox="0 0 24 24"
            class="fill-amber-400"
            :class="size === 'xs' ? 'size-3' : 'size-3.5'"
          >
            <path :d="STAR" />
          </svg>
        </span>
      </span>
    </span>
    <span class="text-xs font-medium text-default num" aria-hidden="true">{{
      rating.toFixed(1)
    }}</span>
    <span v-if="count !== null" class="text-xs text-muted num" aria-hidden="true">
      ({{ formatNumber(count) }})
    </span>
  </span>
</template>
