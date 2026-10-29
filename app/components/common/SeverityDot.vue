<script setup lang="ts">
import type { Severity } from '~/types/api'

const props = withDefaults(defineProps<{ severity: Severity; showLabel?: boolean }>(), {
  showLabel: false,
})

const STYLE: Record<Severity, { dot: string; label: string; ring: string }> = {
  critical: { dot: 'bg-error', ring: 'ring-error/25', label: 'Critical' },
  high: { dot: 'bg-warning', ring: 'ring-warning/25', label: 'High' },
  medium: { dot: 'bg-info', ring: 'ring-info/25', label: 'Medium' },
  low: { dot: 'bg-(--metric-neutral)', ring: 'ring-neutral-400/25', label: 'Low' },
}

const s = computed(() => STYLE[props.severity])
</script>

<template>
  <span class="inline-flex items-center gap-1.5">
    <span
      class="size-2.5 shrink-0 rounded-full ring-4"
      :class="[s.dot, s.ring, severity === 'critical' ? 'animate-pulse' : '']"
      aria-hidden="true"
    />
    <span v-if="showLabel" class="text-xs font-medium text-default">{{ s.label }}</span>
    <span v-else class="sr-only">{{ s.label }} severity</span>
  </span>
</template>
