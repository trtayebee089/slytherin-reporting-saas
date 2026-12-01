<script setup lang="ts">
/**
 * The 10-day performance report, laid out like the agency's "Overall USA Performance WoW & YoY"
 * sheet: Previous 10 days · WoW Δ · Prediction ★ · Actual vs forecast · Actual 10 days · YoY Δ ·
 * Same period last year. WoW and YoY compare the prediction until the actual period is complete,
 * then the actual. Costs show as negative amounts like the sheet.
 */
import type { MarketplaceCode } from '~/config/app'
import type { TenDayBlock, TenDayReport, TenDayRow, TenDaySource } from '~/types/api'
import { MARKETPLACES } from '~/config/app'

const props = defineProps<{ report: TenDayReport }>()

const ranges = computed(() => props.report.ranges)
const multi = computed(() => props.report.blocks.length > 1)

const nameOf = (code: string) => MARKETPLACES.find((m) => m.code === code)?.name ?? code

function cell(v: number | null, row: TenDayRow, block: TenDayBlock) {
  if (v === null) return '—'
  if (row.format === 'money') return formatMoney(row.cost ? -v : v, block.currency, 2)
  if (row.format === 'percent') return formatPercent(v, 2)
  return formatNumber(v, Number.isInteger(v) ? 0 : 2)
}

function period(r: { from: string; to: string }) {
  return formatPeriod(r.from, r.to)
}

const STATUS: Record<
  TenDayBlock['status'],
  { label: string; color: 'success' | 'warning' | 'neutral' }
> = {
  complete: { label: 'Actual complete', color: 'success' },
  partial: { label: 'In progress', color: 'warning' },
  pending: { label: 'Actual pending', color: 'neutral' },
}

const SOURCE: Record<NonNullable<TenDaySource>, string> = {
  sellerboard: 'Sellerboard (by parent)',
  facts: 'Daily data',
}
function sourceLine(b: TenDayBlock) {
  const s = b.sources
  const parts = [
    `Previous: ${s.previous ? SOURCE[s.previous] : 'no data'}`,
    `Actual: ${s.current ? SOURCE[s.current] : 'no data yet'}`,
    `Last year: ${s.lastYear ? SOURCE[s.lastYear] : 'no data'}`,
  ]
  return parts.join(' · ')
}
function predictionLine(b: TenDayBlock) {
  if (b.predictionSource === 'targets')
    return 'Prediction: Target Planner targets; other rows at the previous period’s ratios'
  if (b.predictionSource === 'run_rate')
    return 'Prediction: previous period’s run rate (no Target Planner targets for this period)'
  return 'No prediction: no previous period data and no targets'
}

const highlight = ['sales', 'contribution', 'margin']
const profitRow = (k: string) => k === 'contribution' || k === 'margin'

/** Achievement colouring: at or above the forecast is good (below for costs and "down" ratios) */
function achievementClass(row: TenDayRow) {
  const a = row.achievement
  if (a === null) return ''
  const good = row.better === 'down' ? a <= 1 : a >= 1
  return good ? 'text-success' : 'text-error'
}
</script>

<template>
  <div class="flex flex-col gap-4">
    <article
      v-for="block in report.blocks"
      :key="block.marketplace"
      class="overflow-hidden rounded-lg ring ring-default bg-default"
    >
      <header
        class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 border-b border-amber-300/60 bg-amber-100 px-4 py-2 dark:border-amber-400/20 dark:bg-amber-400/10"
      >
        <div class="flex items-center gap-2">
          <MarketplaceFlag :code="block.marketplace as MarketplaceCode" size="md" />
          <h3 class="text-base font-semibold text-amber-950 dark:text-amber-100">
            Overall {{ block.marketplace }} Performance WoW &amp; YoY · {{ block.currency }}
          </h3>
          <span
            v-if="multi"
            class="hidden sm:inline text-xs text-amber-900/70 dark:text-amber-200/70"
          >
            {{ nameOf(block.marketplace) }}
          </span>
        </div>
        <div class="flex items-center gap-2 text-xs text-amber-900/80 dark:text-amber-200/80">
          <UBadge
            :color="STATUS[block.status].color"
            variant="subtle"
            size="sm"
            :label="STATUS[block.status].label"
          />
          <span v-if="block.dataThrough" class="num"
            >Data through {{ formatDate(block.dataThrough) }}</span
          >
        </div>
      </header>

      <div class="overflow-x-auto">
        <table class="w-full min-w-[980px] text-sm num">
          <caption class="sr-only">
            {{
              nameOf(block.marketplace)
            }}: previous 10 days, prediction, actual 10 days and the same period last year, with
            week-over-week and year-over-year change
          </caption>
          <thead>
            <tr class="text-xs font-semibold">
              <th
                scope="col"
                rowspan="2"
                class="bg-brand-900 px-3 py-2 text-left text-white align-middle dark:bg-brand-950"
              >
                Metrics
              </th>
              <th
                scope="col"
                class="bg-emerald-100 px-3 pt-2 pb-0.5 text-right text-emerald-950 dark:bg-emerald-400/15 dark:text-emerald-100"
              >
                Previous 10 days
              </th>
              <th
                scope="col"
                rowspan="2"
                class="bg-yellow-200 px-3 py-2 text-right text-yellow-950 align-middle dark:bg-yellow-400/20 dark:text-yellow-100"
              >
                WoW % Δ<br /><span class="font-normal">with Actual / Proj</span>
              </th>
              <th
                scope="col"
                class="bg-amber-100 px-3 pt-2 pb-0.5 text-right text-amber-950 dark:bg-amber-400/15 dark:text-amber-100"
              >
                Prediction ★
              </th>
              <th
                scope="col"
                rowspan="2"
                class="bg-yellow-200 px-3 py-2 text-right text-yellow-950 align-middle dark:bg-yellow-400/20 dark:text-yellow-100"
              >
                Actual vs.<br />Forecast (%)
              </th>
              <th
                scope="col"
                class="bg-amber-50 px-3 pt-2 pb-0.5 text-right text-amber-950 dark:bg-amber-400/10 dark:text-amber-100"
              >
                Actual 10 days
              </th>
              <th
                scope="col"
                rowspan="2"
                class="bg-yellow-200 px-3 py-2 text-right text-yellow-950 align-middle dark:bg-yellow-400/20 dark:text-yellow-100"
              >
                YoY % Δ<br /><span class="font-normal">with Actual / Proj</span>
              </th>
              <th
                scope="col"
                class="bg-violet-200 px-3 pt-2 pb-0.5 text-right text-violet-950 dark:bg-violet-400/20 dark:text-violet-100"
              >
                Same period last year
              </th>
            </tr>
            <tr class="text-[11px]">
              <th
                scope="col"
                class="bg-emerald-100 px-3 pb-2 text-right font-normal whitespace-nowrap text-emerald-900 dark:bg-emerald-400/15 dark:text-emerald-200"
              >
                {{ period(ranges.previous) }}
              </th>
              <th
                scope="col"
                class="bg-amber-100 px-3 pb-2 text-right font-normal whitespace-nowrap text-amber-900 dark:bg-amber-400/15 dark:text-amber-200"
              >
                {{ period(ranges.current) }}
              </th>
              <th
                scope="col"
                class="bg-amber-50 px-3 pb-2 text-right font-normal whitespace-nowrap text-amber-900 dark:bg-amber-400/10 dark:text-amber-200"
              >
                {{ period(ranges.current)
                }}<template v-if="block.status === 'partial'"> · to date</template>
              </th>
              <th
                scope="col"
                class="bg-violet-200 px-3 pb-2 text-right font-normal whitespace-nowrap text-violet-900 dark:bg-violet-400/20 dark:text-violet-200"
              >
                {{ period(ranges.lastYear) }}
              </th>
            </tr>
          </thead>
          <tbody class="divide-y divide-default">
            <tr
              v-for="row in block.rows"
              :key="row.key"
              class="hover:bg-elevated/40"
              :class="highlight.includes(row.key) ? 'font-medium' : ''"
            >
              <th
                scope="row"
                class="px-3 py-1.5 text-left font-semibold text-highlighted"
                :class="
                  profitRow(row.key)
                    ? 'bg-orange-100 dark:bg-orange-400/15'
                    : row.cost
                      ? 'bg-orange-50 dark:bg-orange-400/8'
                      : ''
                "
              >
                {{ row.label }}
              </th>
              <td class="px-3 py-1.5 text-right text-muted">
                {{ cell(row.previous, row, block) }}
              </td>
              <td class="px-3 py-1.5 text-right">
                <span class="inline-flex items-center gap-1">
                  <DeltaBadge
                    :change="row.previousChange"
                    :invert="row.better === 'down'"
                    variant="text"
                    size="sm"
                    :context="`${row.basis === 'actual' ? 'actual' : 'prediction'} vs previous 10 days`"
                  />
                  <span
                    v-if="row.basis === 'prediction' && row.previousChange !== null"
                    class="text-[10px] text-dimmed"
                    title="Compared with the prediction until the actual period is complete"
                    >proj</span
                  >
                </span>
              </td>
              <td class="bg-amber-50/60 px-3 py-1.5 text-right dark:bg-amber-400/5">
                {{ cell(row.prediction, row, block) }}
              </td>
              <td class="px-3 py-1.5 text-right" :class="achievementClass(row)">
                {{ row.achievement === null ? '' : formatPercent(row.achievement, 2) }}
              </td>
              <td
                class="bg-primary/8 px-3 py-1.5 text-right font-semibold"
                :class="block.status === 'partial' ? 'text-muted italic' : 'text-highlighted'"
              >
                {{ row.actual === null ? '' : cell(row.actual, row, block) }}
              </td>
              <td class="px-3 py-1.5 text-right">
                <span class="inline-flex items-center gap-1">
                  <DeltaBadge
                    :change="row.lastYearChange"
                    :invert="row.better === 'down'"
                    variant="text"
                    size="sm"
                    :context="`${row.basis === 'actual' ? 'actual' : 'prediction'} vs same period last year`"
                  />
                  <span
                    v-if="row.basis === 'prediction' && row.lastYearChange !== null"
                    class="text-[10px] text-dimmed"
                    title="Compared with the prediction until the actual period is complete"
                    >proj</span
                  >
                </span>
              </td>
              <td class="px-3 py-1.5 text-right text-muted">
                {{ cell(row.lastYear, row, block) }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <footer class="flex flex-col gap-0.5 border-t border-default px-4 py-2 text-xs text-muted">
        <p>{{ predictionLine(block) }}</p>
        <p>{{ sourceLine(block) }}</p>
      </footer>
    </article>
  </div>
</template>
