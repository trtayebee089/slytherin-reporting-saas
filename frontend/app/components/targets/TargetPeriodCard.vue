<script setup lang="ts">
/**
 * One performance period for the selected metric: target, actual, achievement with a progress
 * bar (the marker shows where the period should be by now), projection, remaining target,
 * required daily pace and days left. Ratios (ACOS, TACoS) show the ratio vs its ceiling instead.
 */
import type { Currency, PeriodPerformance, TargetMetricDef } from '~/types/api'

const props = defineProps<{
  perf: PeriodPerformance
  def: TargetMetricDef
  currency: Currency
}>()

const m = computed(() => props.perf.metrics.find((x) => x.metric === props.def.key))
const isRatio = computed(() => props.def.kind === 'ratio')
const fmt = (v: number | null | undefined, compact = false) =>
  formatTargetValue(props.def, v, props.currency, { compact })

const progress = computed(() => Math.max(0, Math.min(1, m.value?.achievement ?? 0)))
const expectedShare = computed(() =>
  props.perf.period.days ? props.perf.elapsedDays / props.perf.period.days : 0,
)
/** Ratio gauge: actual as a share of 1.5 × the ceiling, with the ceiling marked */
const ratioScale = computed(() => (m.value?.target ?? 0) * 1.5 || 1)
const ratioFill = computed(() => Math.min(1, (m.value?.actual ?? 0) / ratioScale.value))
const ratioMark = computed(() => (m.value?.target ?? 0) / ratioScale.value)

interface DetailRow {
  label: string
  value: string
  sub?: string | null
  help?: string
}

const rows = computed<DetailRow[]>(() => {
  const x = m.value
  if (!x) return []
  if (isRatio.value) {
    return [
      { label: 'Variance', value: formatPoints(x.variance) },
      {
        label: 'Required for the rest',
        value: fmt(x.requiredRatio ?? null),
        help: 'Ratio the remaining days must run at so the whole period lands on the target',
      },
      { label: 'Days remaining', value: formatNumber(props.perf.remainingDays) },
    ]
  }
  return [
    {
      label: 'Projected final',
      value: fmt(x.projected),
      sub: x.projectedAchievement !== null ? formatPercent(x.projectedAchievement, 0) : null,
    },
    { label: 'Remaining target', value: fmt(x.remaining) },
    {
      label: 'Required daily',
      value: fmt(x.requiredDaily),
      sub: x.currentDaily !== null ? `now ${fmt(x.currentDaily, true)}/day` : null,
    },
    { label: 'Days remaining', value: formatNumber(props.perf.remainingDays) },
  ]
})
</script>

<template>
  <article
    class="card p-4 flex flex-col gap-3 min-w-0"
    :aria-label="`Period ${perf.period.number}`"
  >
    <header class="flex items-start justify-between gap-2">
      <div class="min-w-0">
        <p class="text-sm font-semibold text-highlighted">Period {{ perf.period.number }}</p>
        <p class="text-xs text-muted num">
          {{ formatPeriod(perf.period.start, perf.period.end) }} · {{ perf.period.days }} days ·
          {{ PERIOD_STATE_LABEL[perf.state] }}
        </p>
      </div>
      <TargetStatusBadge v-if="m" :status="m.status" size="sm" />
    </header>

    <template v-if="m">
      <p class="num">
        <span class="text-2xl font-semibold tracking-tight text-highlighted">{{
          fmt(m.actual)
        }}</span>
        <span class="text-sm text-muted">
          / {{ m.target !== null ? fmt(m.target) : 'no target'
          }}{{ isRatio ? ' ceiling' : '' }}</span
        >
      </p>

      <div
        v-if="!isRatio"
        class="relative h-2.5 rounded-full bg-elevated"
        role="progressbar"
        :aria-label="`${def.label} achievement, period ${perf.period.number}`"
        :aria-valuenow="Math.round(progress * 100)"
        aria-valuemin="0"
        aria-valuemax="100"
        :aria-valuetext="`${formatPercent(m.achievement, 0)} of target, ${TARGET_STATUS[m.status].label}`"
      >
        <div
          class="absolute inset-y-0 left-0 rounded-full transition-[width]"
          :class="TARGET_STATUS[m.status].bar"
          :style="{ width: `${progress * 100}%` }"
        />
        <div
          v-if="perf.state === 'in_progress'"
          class="absolute -inset-y-1 w-0.5 rounded bg-highlighted"
          :style="{ left: `calc(${expectedShare * 100}% - 1px)` }"
          :title="`Expected by now: ${fmt(m.expectedToDate)}`"
          aria-hidden="true"
        />
      </div>
      <div
        v-else-if="m.target !== null"
        class="relative h-2.5 rounded-full bg-elevated"
        role="meter"
        :aria-label="`${def.label}, period ${perf.period.number}`"
        :aria-valuenow="Math.round((m.actual ?? 0) * 1000) / 10"
        aria-valuemin="0"
        :aria-valuemax="Math.round(ratioScale * 1000) / 10"
        :aria-valuetext="`${fmt(m.actual)} against a ${fmt(m.target)} ceiling`"
      >
        <div
          class="absolute inset-y-0 left-0 rounded-full"
          :class="TARGET_STATUS[m.status].bar"
          :style="{ width: `${ratioFill * 100}%` }"
        />
        <div
          class="absolute -inset-y-1 w-0.5 rounded bg-highlighted"
          :style="{ left: `calc(${ratioMark * 100}% - 1px)` }"
          aria-hidden="true"
        />
      </div>

      <p class="text-xs text-muted num">
        <template v-if="isRatio">
          {{
            m.actual === null
              ? 'No sales to compute the ratio yet'
              : `${m.status === 'ahead' || m.status === 'on_track' || m.status === 'achieved' ? 'Within' : 'Above'} the ceiling`
          }}
        </template>
        <template v-else-if="m.achievement !== null">
          {{ formatPercent(m.achievement, 0) }} achieved · {{ perf.elapsedDays }} of
          {{ perf.period.days }} days elapsed
        </template>
        <template v-else>{{ perf.elapsedDays }} of {{ perf.period.days }} days elapsed</template>
      </p>

      <dl class="grid grid-cols-2 gap-x-4 gap-y-2 border-t border-default pt-3">
        <div v-for="r in rows" :key="r.label" class="min-w-0">
          <dt class="text-xs text-muted truncate" :title="r.help">{{ r.label }}</dt>
          <dd class="text-sm font-medium text-highlighted num truncate">
            {{ r.value }}
            <span v-if="r.sub" class="text-xs font-normal text-muted">· {{ r.sub }}</span>
          </dd>
        </div>
      </dl>
    </template>
  </article>
</template>
