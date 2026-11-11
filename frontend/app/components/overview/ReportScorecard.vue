<script setup lang="ts">
/**
 * The agency's bi-weekly report grid: one block per marketplace with each metric for the
 * previous period, the current period and the same period last year, plus the change of the
 * current period against both. Changes are coloured by whether the move is good for that metric
 * (spend and ACoS going down is green). Clicking a marketplace block's title drills into it.
 */
import type { OverviewScorecard, ScorecardBlock, ScorecardRow } from '~/types/api'
import type { MarketplaceCode } from '~/config/app'
import { MARKETPLACES } from '~/config/app'

const props = defineProps<{ scorecard: OverviewScorecard }>()
const filters = useFiltersStore()

const ranges = computed(() => props.scorecard.ranges)
const multi = computed(() => props.scorecard.blocks.length > 1)

/** Two decimals like the sheet, for money and percentages alike */
function cell(v: number | null, row: ScorecardRow, block: ScorecardBlock) {
  if (v === null) return '—'
  if (row.format === 'money') return formatMoney(v, block.currency, 2)
  if (row.format === 'percent') return formatPercent(v, 2)
  if (row.format === 'decimal') return formatNumber(v, 2)
  return formatNumber(v, Number.isInteger(v) ? 0 : 2)
}

const nameOf = (code: string) =>
  code === 'ALL' ? 'All marketplaces' : (MARKETPLACES.find((m) => m.code === code)?.name ?? code)

/** Amazon marketplace blocks drill into that marketplace; the ALL and Shopify blocks do not */
const amazonBlocks = computed(
  () => props.scorecard.blocks.filter((b) => b.channel === 'amazon').length,
)
const drills = (b: ScorecardBlock) =>
  b.channel === 'amazon' && b.marketplace !== 'ALL' && amazonBlocks.value > 1
const title = (b: ScorecardBlock) =>
  b.channel === 'shopify'
    ? `Shopify (US · ${b.currency})`
    : `Amazon (${b.marketplace === 'ALL' ? 'All' : b.marketplace} · ${b.currency})`

function period(r: { from: string; to: string } | null) {
  return r ? formatPeriod(r.from, r.to) : 'No data loaded'
}
</script>

<template>
  <div class="grid grid-cols-1 gap-4" :class="multi ? '2xl:grid-cols-2' : ''">
    <article
      v-for="block in scorecard.blocks"
      :key="`${block.channel}-${block.marketplace}`"
      class="overflow-hidden rounded-lg ring ring-default bg-default"
      :class="
        block.channel === 'amazon' && block.marketplace === 'ALL' && multi ? '2xl:col-span-2' : ''
      "
    >
      <!-- Block title band (the sheet's yellow "Amazon (US-$USD)" bar) -->
      <header
        class="flex items-center justify-between gap-3 border-b border-amber-300/60 bg-amber-100 px-4 py-2 dark:border-amber-400/20 dark:bg-amber-400/10"
      >
        <component
          :is="drills(block) ? 'button' : 'div'"
          class="flex items-center gap-2 text-left"
          :class="drills(block) ? 'hover:underline underline-offset-4 cursor-pointer' : ''"
          :type="drills(block) ? 'button' : undefined"
          @click="
            drills(block) ? filters.setMarketplace(block.marketplace as MarketplaceCode) : undefined
          "
        >
          <UIcon
            v-if="block.channel === 'shopify'"
            name="i-lucide-shopping-bag"
            class="size-4 text-amber-900 dark:text-amber-200"
          />
          <MarketplaceFlag
            v-else-if="block.marketplace !== 'ALL'"
            :code="block.marketplace as MarketplaceCode"
            size="md"
          />
          <UIcon v-else name="i-lucide-globe" class="size-4 text-amber-900 dark:text-amber-200" />
          <h3 class="text-base font-semibold text-amber-950 dark:text-amber-100">
            {{ title(block) }}
          </h3>
          <span
            v-if="block.channel === 'amazon'"
            class="hidden sm:inline text-xs text-amber-900/70 dark:text-amber-200/70"
          >
            {{ nameOf(block.marketplace) }}
          </span>
        </component>
        <span
          v-if="block.channel === 'amazon' && block.marketplace === 'ALL'"
          class="text-xs text-amber-900/70 dark:text-amber-200/70"
          >Converted to USD at fixed rates</span
        >
        <span
          v-else-if="block.channel === 'shopify'"
          class="text-xs text-amber-900/70 dark:text-amber-200/70"
          >Shopify report · Meta Ads · Sellerboard costs</span
        >
      </header>

      <div class="overflow-x-auto">
        <table class="w-full min-w-[640px] text-sm num">
          <caption class="sr-only">
            {{
              nameOf(block.marketplace)
            }}: previous period, current period and same period last year
          </caption>
          <thead>
            <tr class="bg-brand-900 text-white dark:bg-brand-950">
              <th scope="col" rowspan="2" class="px-3 py-2 text-left font-semibold align-middle">
                Metric
              </th>
              <th scope="col" class="px-3 pt-2 pb-0.5 text-right font-semibold">Previous</th>
              <th scope="col" rowspan="2" class="px-3 py-2 text-right font-semibold align-middle">
                Δ vs previous
              </th>
              <th
                scope="col"
                class="bg-brand-700 px-3 pt-2 pb-0.5 text-right font-semibold dark:bg-brand-800"
              >
                Current
              </th>
              <th scope="col" rowspan="2" class="px-3 py-2 text-right font-semibold align-middle">
                YoY Δ
              </th>
              <th scope="col" class="px-3 pt-2 pb-0.5 text-right font-semibold">Last year</th>
            </tr>
            <tr class="bg-brand-900 text-[11px] font-normal text-white/75 dark:bg-brand-950">
              <th scope="col" class="px-3 pb-2 text-right font-normal whitespace-nowrap">
                {{ period(ranges.previous) }}
              </th>
              <th
                scope="col"
                class="bg-brand-700 px-3 pb-2 text-right font-normal whitespace-nowrap text-white/90 dark:bg-brand-800"
              >
                {{ period(ranges.current) }}
              </th>
              <th scope="col" class="px-3 pb-2 text-right font-normal whitespace-nowrap">
                {{ period(ranges.lastYear) }}
              </th>
            </tr>
          </thead>
          <tbody class="divide-y divide-default">
            <tr
              v-for="row in block.rows"
              :key="row.key"
              class="hover:bg-elevated/40"
              :class="
                ['contribution', 'sales', 'totalSales'].includes(row.key) ? 'font-medium' : ''
              "
            >
              <th scope="row" class="px-3 py-1.5 text-left font-semibold text-highlighted">
                {{ row.label }}
              </th>
              <td class="px-3 py-1.5 text-right text-muted">
                {{ cell(row.previous, row, block) }}
              </td>
              <td class="px-3 py-1.5 text-right">
                <DeltaBadge
                  :change="row.previousChange"
                  :invert="row.better === 'down'"
                  variant="text"
                  size="sm"
                  context="vs previous period"
                />
              </td>
              <td class="bg-primary/8 px-3 py-1.5 text-right font-semibold text-highlighted">
                {{ cell(row.current, row, block) }}
              </td>
              <td class="px-3 py-1.5 text-right">
                <DeltaBadge
                  :change="row.lastYearChange"
                  :invert="row.better === 'down'"
                  variant="text"
                  size="sm"
                  context="vs same period last year"
                />
              </td>
              <td class="px-3 py-1.5 text-right text-muted">
                {{ cell(row.lastYear, row, block) }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </article>
  </div>
</template>
