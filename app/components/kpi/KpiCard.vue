<script setup lang="ts">
/**
 * Headline metric: value, change vs comparison, previous value, sparkline and an optional
 * target (e.g. TACoS ceiling). Pass `metric` straight from any KpiMetric in the API.
 */
import type { Currency, KpiMetric, MetricValue } from '~/types/api'

const props = withDefaults(
  defineProps<{
    label: string
    metric?: (MetricValue & { spark?: number[] }) | KpiMetric | null
    format?: ValueFormat
    currency?: Currency
    /** Lower is better (ACoS, TACoS, refunds) */
    invert?: boolean
    /** Target line: `max` = stay under (ceiling), `min` = stay above (floor) */
    target?: { value: number; kind: 'max' | 'min'; label?: string } | null
    help?: string
    loading?: boolean
    compareLabel?: string
    decimals?: number
  }>(),
  {
    metric: null,
    format: 'number',
    currency: 'USD',
    invert: false,
    target: null,
    help: undefined,
    loading: false,
    compareLabel: 'vs comparison',
    decimals: undefined,
  },
)

const fmt = (v: number | null | undefined) =>
  formatValue(v, props.format, { currency: props.currency, decimals: props.decimals })

const tone = computed(() => {
  const c = props.metric?.change
  if (c === null || c === undefined || Math.abs(c) < 0.0005) return 'neutral' as const
  return c > 0 !== props.invert ? ('positive' as const) : ('negative' as const)
})

const targetState = computed(() => {
  if (!props.target || !props.metric) return null
  const v = props.metric.value
  const ok = props.target.kind === 'max' ? v <= props.target.value : v >= props.target.value
  const verdict = props.target.kind === 'max' ? (ok ? 'Within' : 'Over') : ok ? 'Above' : 'Below'
  return {
    ok,
    verdict,
    text: `${props.target.label ?? (props.target.kind === 'max' ? 'Ceiling' : 'Target')} ${props.target.kind === 'max' ? '<' : '>'} ${fmt(props.target.value)}`,
    // Marker position on a 0 → 2×target scale, clamped
    fill: Math.min(1, v / (props.target.value * 2)),
  }
})
</script>

<template>
  <UCard :ui="{ body: 'p-4 sm:p-4 flex flex-col gap-2 h-full' }" class="h-full">
    <div class="flex items-center gap-1.5 text-sm text-muted">
      <span class="truncate">{{ label }}</span>
      <UTooltip v-if="help" :text="help">
        <UButton
          icon="i-lucide-info"
          color="neutral"
          variant="link"
          size="xs"
          class="p-0 text-dimmed"
          :aria-label="`About ${label}`"
        />
      </UTooltip>
    </div>

    <template v-if="loading && !metric">
      <USkeleton class="h-8 w-32" />
      <USkeleton class="h-4 w-24" />
      <USkeleton class="h-8 w-full" />
    </template>

    <template v-else-if="metric">
      <div class="flex items-end justify-between gap-2">
        <p class="text-2xl font-semibold tracking-tight text-highlighted num leading-none">
          {{ fmt(metric.value) }}
        </p>
        <DeltaBadge :change="metric.change" :invert="invert" :context="compareLabel" />
      </div>
      <p class="text-xs text-muted num truncate">
        <template v-if="metric.previous !== null"
          >{{ compareLabel }}: {{ fmt(metric.previous) }}</template
        >
        <template v-else>No comparison</template>
      </p>

      <div v-if="targetState" class="flex flex-col gap-1">
        <div class="relative h-1.5 rounded-full bg-elevated overflow-hidden" aria-hidden="true">
          <div
            class="absolute inset-y-0 left-0 rounded-full"
            :class="targetState.ok ? 'bg-(--metric-positive)' : 'bg-(--metric-negative)'"
            :style="{ width: `${targetState.fill * 100}%` }"
          />
          <div class="absolute inset-y-0 left-1/2 w-0.5 bg-(--metric-warning)" />
        </div>
        <p
          class="flex items-center gap-1 text-xs"
          :class="targetState.ok ? 'text-(--metric-positive)' : 'text-(--metric-negative)'"
        >
          <UIcon
            :name="targetState.ok ? 'i-lucide-circle-check' : 'i-lucide-circle-alert'"
            class="size-3.5"
          />
          {{ targetState.verdict }} · {{ targetState.text }}
        </p>
      </div>

      <Sparkline
        v-if="metric && 'spark' in metric && metric.spark?.length"
        :data="metric.spark"
        :tone="tone"
        :reference="target?.value ?? null"
        class="mt-auto"
      />
    </template>

    <p v-else class="text-2xl font-semibold text-dimmed">—</p>
  </UCard>
</template>
