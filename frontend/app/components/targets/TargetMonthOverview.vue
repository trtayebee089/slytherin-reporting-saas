<script setup lang="ts">
/** Monthly headline: sales target vs actual, achievement, profit target vs actual, overall status */
import type { TargetMetricKey, TargetPerformanceResponse } from '~/types/api'

const props = defineProps<{ data: TargetPerformanceResponse }>()

const metric = (k: TargetMetricKey) => props.data.summary.metrics.find((m) => m.metric === k)
const def = (k: TargetMetricKey) => props.data.metrics.find((m) => m.key === k)
const money = (v: number | null | undefined) => formatMoney(v, props.data.currency, 0)

const sales = computed(() => metric('sales'))
const profit = computed(() => metric('netProfit'))
const s = computed(() => props.data.summary)
const monthShare = computed(() => (s.value.days ? s.value.elapsedDays / s.value.days : 0))
</script>

<template>
  <section
    data-present-section
    aria-label="Monthly overview"
    class="grid grid-cols-1 min-[420px]:grid-cols-2 xl:grid-cols-5 gap-4"
  >
    <div class="card p-4 flex flex-col gap-1">
      <p class="text-sm text-muted">Monthly sales target</p>
      <p class="text-2xl font-semibold text-highlighted num tracking-tight">
        {{ sales?.target !== null && sales?.target !== undefined ? money(sales.target) : '—' }}
      </p>
      <p class="text-xs text-muted">
        {{
          sales?.target === null
            ? 'Set all periods to get a monthly total'
            : 'Sum of the period targets'
        }}
      </p>
    </div>

    <div class="card p-4 flex flex-col gap-1">
      <p class="text-sm text-muted">Actual sales</p>
      <p class="text-2xl font-semibold text-highlighted num tracking-tight">
        {{ money(sales?.actual) }}
      </p>
      <p class="text-xs text-muted num">
        {{ s.elapsedDays }} of {{ s.days }} days · {{ formatPercent(monthShare, 0) }} of the month
      </p>
    </div>

    <div class="card p-4 flex flex-col gap-1">
      <p class="text-sm text-muted">Monthly achievement</p>
      <p class="text-2xl font-semibold text-highlighted num tracking-tight">
        {{ formatPercent(sales?.achievement, 0) }}
      </p>
      <p class="text-xs text-muted num">
        Projected {{ money(sales?.projected) }}
        <template
          v-if="sales?.projectedAchievement !== null && sales?.projectedAchievement !== undefined"
        >
          ({{ formatPercent(sales.projectedAchievement, 0) }})</template
        >
      </p>
    </div>

    <div v-if="def('netProfit')" class="card p-4 flex flex-col gap-1">
      <p class="text-sm text-muted">Net profit vs target</p>
      <p
        class="text-2xl font-semibold num tracking-tight"
        :class="(profit?.actual ?? 0) < 0 ? 'text-(--metric-negative)' : 'text-highlighted'"
      >
        {{ money(profit?.actual) }}
      </p>
      <p class="text-xs text-muted num">
        Target {{ profit?.target !== null ? money(profit?.target) : '—' }}
        <template v-if="profit?.achievement !== null && profit?.achievement !== undefined">
          · {{ formatPercent(profit.achievement, 0) }}</template
        >
      </p>
    </div>

    <div class="card p-4 flex flex-col gap-2" :class="def('netProfit') ? '' : 'xl:col-span-2'">
      <p class="text-sm text-muted">Overall status</p>
      <div><TargetStatusBadge :status="s.status" size="md" /></div>
      <p class="text-xs text-muted">
        {{ PERIOD_STATE_LABEL[s.state] }} · {{ s.remainingDays }}
        {{ s.remainingDays === 1 ? 'day' : 'days' }} left
        <template v-if="sales?.requiredDaily">
          · needs {{ money(sales.requiredDaily) }}/day</template
        >
      </p>
    </div>
  </section>
</template>
