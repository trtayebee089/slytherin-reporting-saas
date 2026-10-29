<script setup lang="ts">
import type { AdType } from '~/types/api'

useHead({ title: 'Advertising' })

const filters = useFiltersStore()
const periodLabel = usePeriodLabel()
const compareLabel = useCompareLabel()
const { data, pending, error, refresh } = useAdvertising()

const currency = computed(() => data.value?.period.currency ?? 'USD')
const k = computed(() => data.value?.kpis)
const isEmpty = computed(() => !!data.value && data.value.kpis.spend.value === 0)

/* Spend (bars by type) vs sales line: ad sales or total sales, or ACoS */
const lineMode = ref<'adSales' | 'totalSales' | 'acos'>('adSales')
const LINE_MODES = [
  { value: 'adSales', label: 'Ad sales' },
  { value: 'totalSales', label: 'Total sales' },
  { value: 'acos', label: 'ACoS' },
]
const TYPE_LABEL: Record<AdType, string> = {
  SP: 'Sponsored Products',
  SB: 'Sponsored Brands',
  SD: 'Sponsored Display',
}

const combo = computed(() => {
  const d = data.value?.daily ?? []
  const adSales = d.map((x) => x.sales.SP + x.sales.SB + x.sales.SD)
  const spend = d.map((x) => x.spend.SP + x.spend.SB + x.spend.SD)
  const line =
    lineMode.value === 'acos'
      ? adSales.map((s, i) => (s ? spend[i]! / s : null))
      : lineMode.value === 'totalSales'
        ? d.map((x) => x.totalSales)
        : adSales
  return {
    categories: d.map((x) => x.date),
    bars: (['SP', 'SB', 'SD'] as const).map((t) => ({
      name: `${t} spend`,
      data: d.map((x) => x.spend[t]),
    })),
    lines: [{ name: LINE_MODES.find((m) => m.value === lineMode.value)!.label, data: line }],
  }
})
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Advertising" :subtitle="periodLabel" />

    <div v-if="error && !data" class="card">
      <ErrorState :message="friendlyError(error)" :retrying="pending" @retry="refresh()" />
    </div>

    <div v-else-if="isEmpty" class="card">
      <EmptyState
        icon="i-lucide-megaphone-off"
        title="No ad spend in this period"
        description="No campaigns spent for the selected marketplace and products."
      />
    </div>

    <template v-else>
      <section
        data-present-section
        aria-label="Advertising metrics"
        class="grid grid-cols-1 min-[420px]:grid-cols-2 lg:grid-cols-4 2xl:grid-cols-7 gap-4"
      >
        <template v-if="k">
          <KpiCard
            label="Ad spend"
            :metric="k.spend"
            format="money"
            :currency="currency"
            invert
            :compare-label="compareLabel"
          />
          <KpiCard
            label="Ad sales"
            :metric="k.adSales"
            format="money"
            :currency="currency"
            :compare-label="compareLabel"
          />
          <KpiCard
            label="ACoS"
            :metric="k.acos"
            format="percent"
            invert
            help="Ad spend ÷ ad-attributed sales."
            :compare-label="compareLabel"
          />
          <KpiCard
            label="ROAS"
            :metric="k.roas"
            format="decimal"
            help="Ad sales ÷ ad spend."
            :compare-label="compareLabel"
          />
          <KpiCard
            label="TACoS"
            :metric="k.tacos"
            format="percent"
            invert
            :target="{ value: 0.165, kind: 'max' }"
            help="Ad spend ÷ total sales (ads + organic)."
            :compare-label="compareLabel"
          />
          <KpiCard
            label="CPC"
            :metric="k.cpc"
            format="money"
            :decimals="2"
            :currency="currency"
            invert
            :compare-label="compareLabel"
          />
          <KpiCard
            label="CTR"
            :metric="k.ctr"
            format="percent"
            :decimals="2"
            :compare-label="compareLabel"
          />
        </template>
        <template v-else>
          <SkeletonCard v-for="i in 7" :key="i" variant="kpi" />
        </template>
      </section>

      <div class="grid grid-cols-1 xl:grid-cols-3 gap-6">
        <SectionCard
          title="Spend vs sales"
          description="Daily spend by ad type, with the selected line on the right axis"
          class="xl:col-span-2"
          :loading="pending"
          :error="error"
          :empty="!combo.categories.length"
          :skeleton-height="300"
          @retry="refresh()"
        >
          <template #actions>
            <UFieldGroup size="xs" role="radiogroup" aria-label="Line metric">
              <UButton
                v-for="m in LINE_MODES"
                :key="m.value"
                :label="m.label"
                color="neutral"
                :variant="lineMode === m.value ? 'solid' : 'outline'"
                role="radio"
                :aria-checked="lineMode === m.value"
                @click="lineMode = m.value as typeof lineMode"
              />
            </UFieldGroup>
          </template>
          <ComboChart
            :categories="combo.categories"
            :bars="combo.bars"
            :lines="combo.lines"
            bar-format="money"
            :line-format="lineMode === 'acos' ? 'percent' : 'money'"
            :currency="currency"
            summary="Daily ad spend by Sponsored Products, Brands and Display, with ad sales"
          />
          <dl v-if="data" class="mt-4 grid grid-cols-3 gap-3 border-t border-default pt-4">
            <div v-for="t in data.byType" :key="t.type">
              <dt class="text-xs text-muted truncate" :title="TYPE_LABEL[t.type]">
                {{ TYPE_LABEL[t.type] }}
              </dt>
              <dd class="text-sm font-semibold text-highlighted num">
                {{ formatMoney(t.spend, currency, 0) }}
              </dd>
              <dd class="text-xs text-muted num">ACoS {{ formatPercent(t.acos) }}</dd>
            </div>
          </dl>
        </SectionCard>

        <SectionCard
          title="Budget pacing"
          description="Month-to-date spend vs monthly budget"
          :loading="pending"
          :error="error"
          :empty="!data?.budgetPacing.length"
          skeleton="list"
          @retry="refresh()"
        >
          <BudgetPacing v-if="data" :rows="data.budgetPacing" />
        </SectionCard>
      </div>

      <SectionCard
        title="Campaign drill-down"
        description="Sort, filter and click a campaign to see its ad groups"
        flush
      >
        <AdTables :key="filters.client" />
      </SectionCard>

      <SectionCard
        title="Wasted spend"
        description="Targets and search terms with spend but no sales in this period"
        :loading="pending"
        :error="error"
        :empty="!data"
        skeleton="list"
        @retry="refresh()"
      >
        <WastedSpend
          v-if="data"
          :rows="data.wastedSpend"
          :total="data.wastedTotal"
          :currency="currency"
        />
      </SectionCard>
    </template>
  </div>
</template>
