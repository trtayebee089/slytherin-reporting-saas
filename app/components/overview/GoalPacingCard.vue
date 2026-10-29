<script setup lang="ts">
/**
 * Month-to-date progress against monthly goals. The bar shows progress toward the full-month
 * target; the marker shows where the month should be by now (elapsed share of the month).
 */
import type { Currency, GoalPacing } from '~/types/api'

const props = defineProps<{ goals: GoalPacing[]; currency: Currency }>()

const month = computed(() => {
  const m = props.goals[0]?.month
  return m ? formatDate(`${m}-01`, 'MMMM YYYY') : ''
})

function fmt(g: GoalPacing, v: number) {
  return g.format === 'money' ? formatMoney(v, props.currency, 0) : formatPercent(v)
}

const rows = computed(() =>
  props.goals.map((g) => {
    // Sales accumulate through the month; margin is a rate, so compare it to the target directly
    const progress = g.metric === 'sales' ? (g.target ? g.actual / g.target : 0) : g.pace
    const expected = g.metric === 'sales' ? g.elapsed : 1
    const remaining = g.metric === 'sales' ? Math.max(0, g.target - g.actual) : null
    const daysLeft = Math.round((1 - g.elapsed) * 30.5)
    return { g, progress: Math.min(1, progress), expected, remaining, daysLeft }
  }),
)

const barColor = (s: GoalPacing['status']) =>
  ({
    on_track: 'bg-(--metric-positive)',
    at_risk: 'bg-(--metric-warning)',
    behind: 'bg-(--metric-negative)',
  })[s]
</script>

<template>
  <div class="flex flex-col gap-5">
    <p class="text-xs text-muted">{{ month }} · month to date</p>
    <div
      v-for="{ g, progress, expected, remaining, daysLeft } in rows"
      :key="g.id"
      class="flex flex-col gap-2"
    >
      <div class="flex items-center justify-between gap-2">
        <p class="text-sm font-medium text-highlighted">{{ g.label }}</p>
        <StatusChip :status="g.status" size="xs" />
      </div>
      <p class="text-sm num">
        <span class="text-xl font-semibold text-highlighted">{{ fmt(g, g.actual) }}</span>
        <span class="text-muted">
          / {{ fmt(g, g.target) }}{{ g.metric === 'margin' ? ' target' : '' }}</span
        >
      </p>
      <div
        class="relative h-2 rounded-full bg-elevated"
        role="progressbar"
        :aria-label="`${g.label} progress`"
        :aria-valuenow="Math.round(progress * 100)"
        aria-valuemin="0"
        aria-valuemax="100"
        :aria-valuetext="`${fmt(g, g.actual)} of ${fmt(g, g.target)}, ${g.status.replace('_', ' ')}`"
      >
        <div
          class="absolute inset-y-0 left-0 rounded-full"
          :class="barColor(g.status)"
          :style="{ width: `${progress * 100}%` }"
        />
        <div
          v-if="g.metric === 'sales'"
          class="absolute -inset-y-1 w-0.5 rounded bg-highlighted"
          :style="{ left: `calc(${expected * 100}% - 1px)` }"
          aria-hidden="true"
        />
      </div>
      <p class="text-xs text-muted num">
        <template v-if="g.metric === 'sales'">
          Pacing at {{ formatPercent(g.pace, 0) }} of plan · {{ formatPercent(g.elapsed, 0) }} of
          month elapsed
          <template v-if="remaining">
            · {{ fmt(g, remaining) }} to go in {{ daysLeft }} days</template
          >
        </template>
        <template v-else>
          {{ g.actual >= g.target ? 'At or above' : `${formatPercent(g.target - g.actual)} below` }}
          the margin target
        </template>
      </p>
    </div>
  </div>
</template>
