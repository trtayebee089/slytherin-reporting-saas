<script setup lang="ts">
/**
 * Sales trend with a metric selector and day / week / month buckets.
 * The comparison period is drawn as a dashed line aligned bucket by bucket.
 */
import type { CompareMode, Currency, Granularity, SalesTrendPoint } from '~/types/api'
import type { ChartSeries } from '~/utils/chart'

const props = defineProps<{
  trend: SalesTrendPoint[]
  comparisonTrend: SalesTrendPoint[]
  currency: Currency
  compare: CompareMode
}>()

const granularity = defineModel<Granularity>('granularity', { required: true })

type MetricKey = Exclude<keyof SalesTrendPoint, 'date'>

const METRICS: Array<{ value: MetricKey; label: string; format: ValueFormat }> = [
  { value: 'sales', label: 'Sales', format: 'money' },
  { value: 'units', label: 'Units', format: 'number' },
  { value: 'orders', label: 'Orders', format: 'number' },
  { value: 'sessions', label: 'Sessions', format: 'number' },
  { value: 'conversionRate', label: 'Conversion rate', format: 'percent' },
  { value: 'buyBoxPct', label: 'Buy Box %', format: 'percent' },
  { value: 'averageOrderValue', label: 'Avg order value', format: 'money' },
]
const GRANULARITY: Array<{ value: Granularity; label: string }> = [
  { value: 'day', label: 'Day' },
  { value: 'week', label: 'Week' },
  { value: 'month', label: 'Month' },
]

const metric = ref<MetricKey>('sales')
const def = computed(() => METRICS.find((m) => m.value === metric.value)!)

const series = computed<ChartSeries[]>(() => {
  const cur: ChartSeries = {
    name: 'This period',
    role: 'current',
    kind: granularity.value === 'day' ? 'area' : 'bar',
    data: props.trend.map((p) => p[metric.value]),
  }
  if (props.compare === 'none' || !props.comparisonTrend.length) return [cur]
  return [
    cur,
    {
      name: props.compare === 'last_year' ? 'Last year' : 'Previous period',
      role: props.compare === 'last_year' ? 'lastYear' : 'previous',
      dashed: true,
      data: props.trend.map((_, i) => props.comparisonTrend[i]?.[metric.value] ?? null),
      dates: props.trend.map((_, i) => props.comparisonTrend[i]?.date ?? null),
    },
  ]
})
</script>

<template>
  <div class="flex flex-col gap-3">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <USelect
        v-model="metric"
        :items="METRICS"
        value-key="value"
        size="sm"
        class="w-48"
        aria-label="Metric"
      />
      <UFieldGroup size="sm" role="radiogroup" aria-label="Granularity">
        <UButton
          v-for="g in GRANULARITY"
          :key="g.value"
          :label="g.label"
          color="neutral"
          :variant="granularity === g.value ? 'solid' : 'outline'"
          role="radio"
          :aria-checked="granularity === g.value"
          @click="granularity = g.value"
        />
      </UFieldGroup>
    </div>
    <TrendChart
      :categories="trend.map((p) => p.date)"
      :series="series"
      :format="def.format"
      :currency="currency"
      :monthly="granularity === 'month'"
      :height="300"
      :summary="`${def.label} by ${granularity}, this period vs comparison`"
    />
  </div>
</template>
