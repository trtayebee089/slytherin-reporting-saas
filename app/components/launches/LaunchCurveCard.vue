<script setup lang="ts">
/** Cumulative sales since launch vs the average of past launches, with day-30/60/90 checkpoints. */
import type { Launch } from '~/types/api'
import type { ChartSeries } from '~/utils/chart'

const props = defineProps<{ launch: Launch }>()

const { data, pending, error, refresh } = useLaunchCurve(() => props.launch.asin)
const curve = computed(() => (data.value?.asin === props.launch.asin ? data.value : null))
const currency = computed(() => curve.value?.currency ?? 'USD')

const categories = computed(() => curve.value?.days.map((d) => `Day ${d}`) ?? [])
const series = computed<ChartSeries[]>(() => [
  { name: 'This launch', role: 'current', kind: 'area', data: curve.value?.launch ?? [] },
  {
    name: 'Average of past launches',
    role: 'previous',
    dashed: true,
    data: curve.value?.benchmark ?? [],
  },
])
const markX = computed(() => [30, 60, 90].map((d) => ({ value: `Day ${d}`, label: `Day ${d}` })))
</script>

<template>
  <SectionCard
    :title="launch.title"
    :description="`Launched ${formatDate(launch.launchDate)} · day ${launch.daysSinceLaunch}`"
    :loading="pending"
    :error="error"
    :empty="!curve"
    :skeleton-height="300"
    @retry="refresh()"
  >
    <template #actions>
      <StatusChip :status="launch.stage" size="sm" />
    </template>
    <template v-if="curve">
      <TrendChart
        :categories="categories"
        :series="series"
        :mark-x="markX"
        format="money"
        :currency="currency"
        :height="300"
        :summary="`Cumulative sales of ${launch.title} since launch compared with the average of ${curve.benchmarkSampleSize} past launches`"
      />
      <div class="mt-4 grid grid-cols-1 sm:grid-cols-3 gap-3 border-t border-default pt-4">
        <div v-for="m in curve.milestones" :key="m.day" class="flex flex-col gap-1">
          <p class="text-xs font-medium text-muted">Day {{ m.day }}</p>
          <template v-if="m.launch !== null">
            <p class="text-lg font-semibold text-highlighted num">
              {{ formatMoney(m.launch, currency, 0) }}
            </p>
            <p class="flex items-center gap-1.5 text-xs text-muted num">
              vs {{ formatMoney(m.benchmark, currency, 0) }}
              <DeltaBadge
                :change="m.benchmark ? m.launch / m.benchmark - 1 : null"
                size="xs"
                context="vs past launches"
              />
            </p>
          </template>
          <p v-else class="text-sm text-dimmed">
            Not reached yet · benchmark {{ formatMoney(m.benchmark, currency, 0) }}
          </p>
        </div>
      </div>
      <p class="mt-3 text-xs text-dimmed">
        Benchmark: average cumulative sales of {{ curve.benchmarkSampleSize }} launches from the
        last three years.
      </p>
    </template>
  </SectionCard>
</template>
