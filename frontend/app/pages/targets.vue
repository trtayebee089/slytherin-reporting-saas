<script setup lang="ts">
/**
 * Target Planner: monthly targets split into performance periods (default 1–10, 11–20,
 * 21–end), tracked against actual reporting data. Client and marketplace come from the global
 * filters; the month is this page's own (?month=YYYY-MM). The global period filter does not apply.
 */
import type { TargetMetricKey } from '~/types/api'
import { addMonths } from '#shared/utils/targets'

useHead({ title: 'Target Planner' })

const route = useRoute()
const router = useRouter()
const filters = useFiltersStore()
const mockMode = useTargetsMockMode()

const MONTH = /^20\d{2}-(0[1-9]|1[0-2])$/
const thisMonth = () => todayIso().slice(0, 7)
const month = computed<string>({
  get: () => {
    const m = route.query.month
    return typeof m === 'string' && MONTH.test(m) ? m : thisMonth()
  },
  set: (m) =>
    router.replace({ query: { ...route.query, month: m === thisMonth() ? undefined : m } }),
})

const TABS = [
  { label: 'Performance', value: 'performance', icon: 'i-lucide-gauge' },
  { label: 'Parent breakdown', value: 'breakdown', icon: 'i-lucide-table-2' },
  { label: 'Forecasts', value: 'forecasts', icon: 'i-lucide-sparkles' },
  { label: 'Plan targets', value: 'plan', icon: 'i-lucide-target' },
  { label: 'History', value: 'history', icon: 'i-lucide-history' },
]
const tab = computed<string>({
  get: () =>
    typeof route.query.tab === 'string' && TABS.some((t) => t.value === route.query.tab)
      ? route.query.tab
      : 'performance',
  set: (t) =>
    router.replace({ query: { ...route.query, tab: t === 'performance' ? undefined : t } }),
})

const perf = useTargetPerformance(month)
// Loaded only while its tab is open: one block per parent ASIN is the heaviest query here
const breakdown = useTargetBreakdown(month, () => tab.value === 'breakdown')
const forecasts = useTargetForecasts(month, () => tab.value === 'forecasts')

/** Saved forecasts change the breakdown: refresh it when it is next opened */
async function onForecastsSaved() {
  await Promise.all([forecasts.refresh(), breakdown.refresh()])
}
const plan = useTargetPlan(month)
const data = computed(() => perf.data.value)

const selected = ref<TargetMetricKey>('sales')
const metricItems = computed(() =>
  (data.value?.metrics ?? []).map((m) => ({ label: m.label, value: m.key })),
)
const def = computed(
  () => data.value?.metrics.find((m) => m.key === selected.value) ?? data.value?.metrics[0],
)
watch(metricItems, (items) => {
  if (items.length && !items.some((i) => i.value === selected.value))
    selected.value = items[0]!.value
})

const hasTargets = computed(() => !!data.value?.plan?.targets.length)

// Sellerboard import straight from this page (same pipeline as Data Feeder › Import)
const canImport = useCan('feeder.import')
const importOpen = ref(false)
async function onImported() {
  // The rows feed every report: refresh this page and drop other pages' cached results
  await Promise.all([refreshAll(), breakdown.refresh(), forecasts.refresh()])
  clearNuxtData((key) => key.startsWith('api:') && !key.includes('/targets/'))
}

async function refreshAll() {
  await Promise.all([perf.refresh(), plan.refresh()])
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Target Planner">
      <template #subtitle>
        {{ scopeLabel(filters.marketplace) }} · {{ monthLabel(month) }}
        <template v-if="data"> · {{ data.currency }}</template>
      </template>
      <template #actions>
        <UButton
          v-if="canImport && !mockMode"
          size="sm"
          icon="i-lucide-file-up"
          label="Import Sellerboard report"
          @click="importOpen = true"
        />
        <UFieldGroup size="sm">
          <UButton
            icon="i-lucide-chevron-left"
            color="neutral"
            variant="outline"
            aria-label="Previous month"
            @click="month = addMonths(month, -1)"
          />
          <UButton
            color="neutral"
            variant="outline"
            class="min-w-36 justify-center num"
            :label="monthLabel(month)"
            @click="month = thisMonth()"
          />
          <UButton
            icon="i-lucide-chevron-right"
            color="neutral"
            variant="outline"
            aria-label="Next month"
            @click="month = addMonths(month, 1)"
          />
        </UFieldGroup>
      </template>
    </PageHeader>

    <UAlert
      v-if="mockMode"
      color="info"
      variant="subtle"
      icon="i-lucide-flask-conical"
      title="Mock mode"
      description="Targets and actuals on this page are sample data held in this browser tab, not the database."
    />

    <!-- Data freshness -->
    <p v-if="data" class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted -mt-3">
      <span class="inline-flex items-center gap-1.5">
        <UIcon name="i-lucide-database" class="size-3.5" />
        Actuals through {{ data.asOf ? formatDate(data.asOf, 'MMM D, YYYY') : '—' }}
      </span>
      <span v-if="data.lastUpdatedAt">Data updated {{ formatRelative(data.lastUpdatedAt) }}</span>
      <span>Days counted in {{ data.timezone }}; today is never counted as elapsed</span>
    </p>

    <UAlert
      v-if="data?.currencyMismatch"
      color="warning"
      variant="subtle"
      icon="i-lucide-triangle-alert"
      title="Currency changed"
      :description="`These targets were set in ${data.plan?.currency}; actuals are now reported in ${data.currency} because the client's marketplaces changed.`"
    />

    <UTabs v-model="tab" :items="TABS" :content="false" variant="link" class="-mt-2" />

    <!-- ───────── Performance ───────── -->
    <template v-if="tab === 'performance'">
      <div v-if="perf.error.value && !data" class="card">
        <ErrorState
          :message="friendlyError(perf.error.value)"
          :retrying="perf.pending.value"
          @retry="perf.refresh()"
        />
      </div>

      <template v-else-if="!data">
        <div class="grid grid-cols-1 min-[420px]:grid-cols-2 xl:grid-cols-5 gap-4">
          <SkeletonCard v-for="i in 5" :key="i" variant="kpi" />
        </div>
        <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
          <SkeletonCard v-for="i in 3" :key="i" variant="list" />
        </div>
      </template>

      <template v-else>
        <UAlert
          v-if="!hasTargets"
          color="neutral"
          variant="subtle"
          icon="i-lucide-target"
          :title="`No targets for ${monthLabel(month)}`"
          description="Actual performance is shown below. Set targets for each period to track progress."
          :actions="
            data.canEdit
              ? [{ label: 'Plan targets', icon: 'i-lucide-target', onClick: () => (tab = 'plan') }]
              : []
          "
        />

        <!-- 1. Summary -->
        <TargetMonthOverview :data="data" />

        <!-- 2. Period-wise view -->
        <section aria-label="Performance periods" class="flex flex-col gap-3">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-sm font-semibold text-highlighted">Periods</h2>
            <USelect
              v-model="selected"
              :items="metricItems"
              size="sm"
              class="w-44"
              aria-label="Metric shown in the period cards and charts"
            />
          </div>
          <div v-if="def" class="grid grid-cols-1 lg:grid-cols-3 gap-4">
            <TargetPeriodCard
              v-for="p in data.periods"
              :key="p.period.number"
              :perf="p"
              :def="def"
              :currency="data.currency"
            />
          </div>
        </section>

        <!-- 3. Graphs -->
        <TargetCharts v-if="def" :data="data" :def="def" />
      </template>
    </template>

    <!-- ───────── Parent breakdown ───────── -->
    <template v-else-if="tab === 'breakdown'">
      <div v-if="mockMode" class="card">
        <EmptyState
          icon="i-lucide-flask-conical"
          title="Not available in mock mode"
          description="The parent breakdown reads the product catalog and per-ASIN data from the API."
        />
      </div>
      <div v-else-if="breakdown.error.value && !breakdown.data.value" class="card">
        <ErrorState
          :message="friendlyError(breakdown.error.value)"
          :retrying="breakdown.pending.value"
          @retry="breakdown.refresh()"
        />
      </div>
      <SkeletonCard v-else-if="!breakdown.data.value" variant="table" />
      <TargetBreakdownGrid v-else :data="breakdown.data.value" @changed="breakdown.refresh()" />
    </template>

    <!-- ───────── Forecasts ───────── -->
    <template v-else-if="tab === 'forecasts'">
      <div v-if="mockMode" class="card">
        <EmptyState
          icon="i-lucide-flask-conical"
          title="Not available in mock mode"
          description="Forecasts are built from the product catalog and per-ASIN data in the API."
        />
      </div>
      <div v-else-if="forecasts.error.value && !forecasts.data.value" class="card">
        <ErrorState
          :message="friendlyError(forecasts.error.value)"
          :retrying="forecasts.pending.value"
          @retry="forecasts.refresh()"
        />
      </div>
      <SkeletonCard v-else-if="!forecasts.data.value" variant="table" />
      <TargetForecastEditor
        v-else
        :data="forecasts.data.value"
        :month="month"
        @saved="onForecastsSaved"
      />
    </template>

    <!-- ───────── Plan ───────── -->
    <template v-else-if="tab === 'plan'">
      <div v-if="plan.error.value && !plan.data.value" class="card">
        <ErrorState
          :message="friendlyError(plan.error.value)"
          :retrying="plan.pending.value"
          @retry="plan.refresh()"
        />
      </div>
      <SkeletonCard v-else-if="!plan.data.value" variant="table" />
      <TargetEditor v-else :data="plan.data.value" :month="month" @saved="refreshAll" />
    </template>

    <!-- ───────── History ───────── -->
    <template v-else>
      <SkeletonCard v-if="!plan.data.value && plan.pending.value" variant="list" />
      <div v-else-if="!plan.data.value?.plan" class="card">
        <EmptyState
          icon="i-lucide-history"
          :title="`No plan for ${monthLabel(month)}`"
          description="The change history starts when targets are first saved."
        />
      </div>
      <TargetHistory
        v-else
        :plan="plan.data.value.plan"
        :metrics="plan.data.value.metrics"
        :can-edit="plan.data.value.canEdit"
      />
    </template>

    <SellerboardImportModal
      v-if="canImport && !mockMode"
      v-model:open="importOpen"
      @imported="onImported"
    />
  </div>
</template>
