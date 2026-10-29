<script setup lang="ts">
useHead({ title: 'New Launches' })

const filters = useFiltersStore()
const { data, pending, error, refresh } = useLaunches()

const launches = computed(() => data.value?.launches ?? [])
const currency = computed(() => data.value?.currency ?? 'USD')

const selected = ref<string | null>(null)
watch(
  launches,
  (list) => {
    if (!list.some((l) => l.asin === selected.value)) selected.value = list[0]?.asin ?? null
  },
  { immediate: true },
)
const current = computed(() => launches.value.find((l) => l.asin === selected.value) ?? null)

const vsLabel = (r: number) =>
  `${r >= 1 ? '+' : '−'}${formatPercent(Math.abs(r - 1), 0)} vs past launches`
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader
      title="New Launches"
      subtitle="Products launched in the last ~6 months, tracked against the average curve of past launches"
    />

    <div v-if="error && !data" class="card">
      <ErrorState :message="friendlyError(error)" :retrying="pending" @retry="refresh()" />
    </div>

    <div v-else-if="data && !launches.length" class="card">
      <EmptyState
        icon="i-lucide-rocket"
        title="No recent launches"
        description="No products launched in the last six months for this marketplace and product selection."
      >
        <UButton
          v-if="filters.asins.length"
          color="neutral"
          variant="outline"
          size="sm"
          label="Clear product filter"
          @click="filters.setAsins([])"
        />
      </EmptyState>
    </div>

    <div v-else class="grid grid-cols-1 xl:grid-cols-3 gap-6">
      <section class="flex flex-col gap-3" aria-label="Launches" data-present-section>
        <template v-if="data">
          <button
            v-for="l in launches"
            :key="l.asin"
            type="button"
            class="card p-4 text-left flex flex-col gap-2 transition-shadow hover:ring-1 hover:ring-primary/30 aria-pressed:ring-2 aria-pressed:ring-primary"
            :aria-pressed="selected === l.asin"
            @click="selected = l.asin"
          >
            <div class="flex items-start justify-between gap-2">
              <p class="text-sm font-medium text-highlighted line-clamp-2">{{ l.title }}</p>
              <StatusChip :status="l.stage" size="xs" class="shrink-0" />
            </div>
            <div class="flex items-baseline gap-2">
              <span class="text-2xl font-semibold text-highlighted num"
                >Day {{ l.daysSinceLaunch }}</span
              >
              <span class="text-xs text-muted"
                >since {{ formatDate(l.launchDate, 'MMM D, YYYY') }}</span
              >
            </div>
            <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted num">
              <span>{{ formatMoney(l.cumulativeSales, currency, 0) }} sales</span>
              <span>{{ formatNumber(l.cumulativeUnits) }} units</span>
              <span
                class="inline-flex items-center gap-1 font-medium"
                :class="
                  l.vsBenchmark >= 1 ? 'text-(--metric-positive)' : 'text-(--metric-negative)'
                "
              >
                <UIcon
                  :name="
                    l.vsBenchmark >= 1 ? 'i-lucide-arrow-up-right' : 'i-lucide-arrow-down-right'
                  "
                  class="size-3.5"
                />
                {{ vsLabel(l.vsBenchmark) }}
              </span>
            </div>
          </button>
        </template>
        <template v-else>
          <SkeletonCard v-for="i in 4" :key="i" variant="text" :rows="3" />
        </template>
      </section>

      <div class="xl:col-span-2" data-present-section>
        <LaunchCurveCard v-if="current" :key="current.asin" :launch="current" />
        <SkeletonCard v-else variant="chart" :height="300" />
      </div>
    </div>
  </div>
</template>
