<script setup lang="ts">
/** Every metric of one scope (the month or a period): target, actual, pacing and status */
import type { Currency, MetricPerformance, TargetMetricDef } from '~/types/api'

const props = defineProps<{
  metrics: MetricPerformance[]
  defs: TargetMetricDef[]
  currency: Currency
}>()

const rows = computed(() =>
  props.defs
    .map((def) => ({ def, m: props.metrics.find((x) => x.metric === def.key) }))
    .filter((r): r is { def: TargetMetricDef; m: MetricPerformance } => !!r.m),
)
const fmt = (def: TargetMetricDef, v: number | null | undefined) =>
  formatTargetValue(def, v, props.currency)
</script>

<template>
  <div class="overflow-x-auto">
    <table class="w-full text-sm">
      <caption class="sr-only">
        Target versus actual by metric
      </caption>
      <thead>
        <tr class="text-xs text-muted border-b border-default">
          <th scope="col" class="text-left font-medium py-2 px-4">Metric</th>
          <th scope="col" class="text-right font-medium py-2 px-3">Target</th>
          <th scope="col" class="text-right font-medium py-2 px-3">Actual</th>
          <th scope="col" class="text-right font-medium py-2 px-3">Achievement</th>
          <th scope="col" class="text-right font-medium py-2 px-3">Projected</th>
          <th scope="col" class="text-right font-medium py-2 px-3">Variance</th>
          <th scope="col" class="text-right font-medium py-2 px-3">Required</th>
          <th scope="col" class="text-left font-medium py-2 px-4">Status</th>
        </tr>
      </thead>
      <tbody class="divide-y divide-default">
        <tr v-for="{ def, m } in rows" :key="def.key">
          <th
            scope="row"
            class="text-left font-medium text-highlighted py-2.5 px-4 whitespace-nowrap"
          >
            {{ def.label }}
            <span v-if="def.kind === 'ratio'" class="text-xs font-normal text-muted"
              >(lower is better)</span
            >
          </th>
          <td class="text-right num py-2.5 px-3">
            {{ m.target === null ? '—' : fmt(def, m.target) }}
          </td>
          <td class="text-right num py-2.5 px-3 text-highlighted">{{ fmt(def, m.actual) }}</td>
          <td class="text-right num py-2.5 px-3">{{ formatPercent(m.achievement, 0) }}</td>
          <td class="text-right num py-2.5 px-3">
            {{ fmt(def, m.projected) }}
            <span v-if="m.projectedAchievement !== null" class="text-xs text-muted">
              {{ formatPercent(m.projectedAchievement, 0) }}</span
            >
          </td>
          <td
            class="text-right num py-2.5 px-3"
            :class="
              m.variance === null
                ? ''
                : (def.kind === 'ratio' ? m.variance <= 0 : m.variance >= 0)
                  ? 'text-(--metric-positive)'
                  : 'text-(--metric-negative)'
            "
          >
            {{
              def.kind === 'ratio'
                ? formatPoints(m.variance)
                : m.variance === null
                  ? '—'
                  : (m.variance > 0 ? '+' : '') + fmt(def, m.variance)
            }}
          </td>
          <td class="text-right num py-2.5 px-3">
            <template v-if="def.kind === 'ratio'">{{ fmt(def, m.requiredRatio ?? null) }}</template>
            <template v-else-if="m.requiredDaily !== null"
              >{{ fmt(def, m.requiredDaily) }}/day</template
            >
            <template v-else>—</template>
          </td>
          <td class="py-2.5 px-4"><TargetStatusBadge :status="m.status" size="xs" /></td>
        </tr>
      </tbody>
    </table>
  </div>
</template>
