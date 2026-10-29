<script setup lang="ts">
/**
 * Change vs comparison. Arrow + sign + color, so color is never the only signal.
 * `invert` flips good/bad for metrics where lower is better (ACoS, TACoS, refunds…).
 */
const props = withDefaults(
  defineProps<{
    change: number | null | undefined
    invert?: boolean
    size?: 'xs' | 'sm' | 'md'
    /** Treat |change| below this as flat */
    threshold?: number
    variant?: 'subtle' | 'text'
    /** Short context for screen readers, e.g. "vs previous period" */
    context?: string
  }>(),
  { invert: false, size: 'sm', threshold: 0.0005, variant: 'subtle', context: 'vs comparison' },
)

const direction = computed(() => {
  const c = props.change
  if (c === null || c === undefined || Math.abs(c) < props.threshold) return 'flat'
  return c > 0 ? 'up' : 'down'
})

const tone = computed(() => {
  if (direction.value === 'flat') return 'neutral'
  const good = (direction.value === 'up') !== props.invert
  return good ? 'positive' : 'negative'
})

const icon = computed(
  () =>
    ({
      up: 'i-lucide-arrow-up-right',
      down: 'i-lucide-arrow-down-right',
      flat: 'i-lucide-arrow-right',
    })[direction.value],
)

const text = computed(() =>
  props.change === null || props.change === undefined
    ? '—'
    : formatPercent(Math.abs(props.change), 1),
)

const label = computed(() => {
  if (props.change === null || props.change === undefined) return `No comparison ${props.context}`
  const word = { up: 'Up', down: 'Down', flat: 'Flat' }[direction.value]
  const quality =
    tone.value === 'neutral' ? '' : tone.value === 'positive' ? ', favorable' : ', unfavorable'
  return `${word} ${text.value} ${props.context}${quality}`
})

const classes = computed(() => {
  const color = {
    positive: 'text-(--metric-positive)',
    negative: 'text-(--metric-negative)',
    neutral: 'text-muted',
  }[tone.value]
  const bg =
    props.variant === 'subtle'
      ? { positive: 'bg-success/10', negative: 'bg-error/10', neutral: 'bg-elevated' }[tone.value]
      : ''
  const size = {
    xs: 'text-[11px] gap-0.5 px-1 py-0',
    sm: 'text-xs gap-0.5 px-1.5 py-0.5',
    md: 'text-sm gap-1 px-2 py-0.5',
  }[props.size]
  return [color, bg, props.variant === 'text' ? 'px-0' : size, 'rounded-md']
})
</script>

<template>
  <span
    class="inline-flex items-center font-medium num whitespace-nowrap"
    :class="classes"
    :aria-label="label"
    role="img"
  >
    <UIcon v-if="change !== null && change !== undefined" :name="icon" class="size-3.5 shrink-0" />
    {{ text }}
  </span>
</template>
