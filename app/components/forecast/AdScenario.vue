<script setup lang="ts">
/**
 * What-if on ad budget: drag from −50 % to +100 %. Ad sales follow diminishing returns
 * ((1 + Δ)^elasticity) and organic sales get a small halo; see projectScenario().
 */
import type { AdScenarioBaseline, Currency } from '~/types/api'

const props = defineProps<{ baseline: AdScenarioBaseline; currency: Currency; ceiling?: number }>()

const change = ref(0)
const projected = computed(() => projectScenario(props.baseline, change.value / 100))

const rows = computed(() => {
  const b = props.baseline
  const p = projected.value
  const rel = (now: number, base: number) => (base ? (now - base) / base : null)
  return [
    {
      label: 'Ad spend',
      base: b.adSpend,
      now: p.spend,
      change: rel(p.spend, b.adSpend),
      format: 'money' as const,
      invert: true,
    },
    {
      label: 'Ad sales',
      base: b.adSales,
      now: p.adSales,
      change: rel(p.adSales, b.adSales),
      format: 'money' as const,
    },
    {
      label: 'Organic sales',
      base: b.organicSales,
      now: p.organicSales,
      change: rel(p.organicSales, b.organicSales),
      format: 'money' as const,
    },
    {
      label: 'Total sales',
      base: b.sales,
      now: p.sales,
      change: rel(p.sales, b.sales),
      format: 'money' as const,
    },
  ]
})

const tacosOver = computed(() => projected.value.tacos > (props.ceiling ?? 0.165))
const incrementalRoas = computed(() => {
  const extraSpend = projected.value.spend - props.baseline.adSpend
  const extraSales = projected.value.sales - props.baseline.sales
  return extraSpend ? extraSales / extraSpend : null
})
const fmt = (v: number) => formatMoney(v, props.currency, 0)
</script>

<template>
  <div class="flex flex-col gap-5">
    <div>
      <div class="flex items-baseline justify-between">
        <label for="budget-change" class="text-sm font-medium text-highlighted"
          >Ad budget change</label
        >
        <span
          class="text-xl font-semibold num"
          :class="
            change > 0
              ? 'text-primary'
              : change < 0
                ? 'text-(--metric-warning)'
                : 'text-highlighted'
          "
        >
          {{ change > 0 ? '+' : '' }}{{ change }}%
        </span>
      </div>
      <USlider
        id="budget-change"
        v-model="change"
        :min="-50"
        :max="100"
        :step="5"
        class="mt-3"
        aria-label="Ad budget change in percent"
        :aria-valuetext="`${change} percent`"
      />
      <div class="mt-1 flex justify-between text-[11px] text-dimmed num">
        <span>−50%</span><span>0</span><span>+50%</span><span>+100%</span>
      </div>
      <div class="mt-2 flex flex-wrap gap-1">
        <UButton
          v-for="v in [-25, 0, 25, 50]"
          :key="v"
          size="xs"
          color="neutral"
          :variant="change === v ? 'solid' : 'outline'"
          :label="v === 0 ? 'Current' : `${v > 0 ? '+' : ''}${v}%`"
          @click="change = v"
        />
      </div>
    </div>

    <dl class="divide-y divide-default">
      <div v-for="r in rows" :key="r.label" class="flex items-center justify-between gap-3 py-2">
        <dt class="text-sm text-muted">{{ r.label }}</dt>
        <dd class="flex items-center gap-2">
          <span class="text-sm font-semibold text-highlighted num">{{ fmt(r.now) }}</span>
          <DeltaBadge
            :change="change ? r.change : null"
            :invert="r.invert"
            size="xs"
            context="vs current budget"
          />
        </dd>
      </div>
      <div class="flex items-center justify-between gap-3 py-2">
        <dt class="text-sm text-muted">TACoS</dt>
        <dd class="flex items-center gap-2">
          <span
            class="text-sm font-semibold num"
            :class="tacosOver ? 'text-(--metric-negative)' : 'text-highlighted'"
          >
            {{ formatPercent(projected.tacos) }}
          </span>
          <span class="text-xs text-dimmed">from {{ formatPercent(baseline.tacos) }}</span>
        </dd>
      </div>
    </dl>

    <p
      class="flex items-start gap-2 rounded-md p-3 text-xs"
      :class="tacosOver ? 'bg-error/10 text-(--metric-negative)' : 'bg-elevated text-muted'"
      role="status"
    >
      <UIcon
        :name="tacosOver ? 'i-lucide-circle-alert' : 'i-lucide-info'"
        class="size-4 shrink-0"
      />
      <span v-if="change === 0"
        >Next 30 days at the current budget. Move the slider to model a change.</span
      >
      <span v-else>
        {{ change > 0 ? 'Every extra' : 'Every' }} {{ formatMoney(1, currency, 0) }}
        {{ change > 0 ? 'of ad spend returns about' : 'saved on ads costs about' }}
        <strong class="num">{{
          incrementalRoas !== null ? formatMoney(incrementalRoas, currency, 2) : '—'
        }}</strong>
        in total sales.
        <template v-if="tacosOver">
          TACoS would exceed the {{ formatPercent(ceiling ?? 0.165) }} ceiling.</template
        >
      </span>
    </p>
  </div>
</template>
