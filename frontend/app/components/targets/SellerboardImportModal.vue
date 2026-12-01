<script setup lang="ts">
/**
 * Import a Sellerboard Products or Orders report from the Target Planner without leaving the page. It runs
 * the same Data Feeder pipeline as Data Feeder › Import (upload, automatic column mapping,
 * validation, confirm), so the rows land in the shared per-ASIN facts every report reads and
 * the import shows up in the import history. Anything that needs manual mapping is handed over
 * to the full import page.
 */
import type { ImportBatchDetail } from '~/types/api'

const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ imported: [batch: ImportBatchDetail] }>()

const actions = useDataFeederActions()
const filters = useFiltersStore()
const ui = useUiStore()
const toast = useToast()
const canConfirm = useCan('feeder.confirm')

const marketItems = computed(() =>
  (ui.activeClient.marketplaces.length ? ui.activeClient.marketplaces : ['US']).map((m) => ({
    value: m,
    label: m,
  })),
)
const market = ref('US')

/** The two Sellerboard exports this modal takes */
const REPORTS = {
  products: {
    label: 'Products report (per product, date range)',
    importType: 'product_period_report',
    source: 'sellerboard_products',
    hint: 'The Product Performance CSV: Sellerboard › Dashboard › Products, one block per date range stacked in one file (blocks may overlap, "Aug 2026*" = the whole month). SKU rows are summed per ASIN and parent total rows are skipped, so nothing is counted twice. Each range is spread evenly over its days; where ranges overlap, the 1–10 / 11–20 / 21–end block wins, else the shortest. The Dashboard export "Products, group by parent" (XLSX, no date columns) works too: its period comes from the file name (…_01_12_2025-10_12_2025_…).',
  },
  orders: {
    label: 'Orders report (per order line)',
    importType: 'product_order_lines',
    source: 'sellerboard_orders',
    hint: 'Orders › Export. One row per order line with its order number and date, added up per ASIN and day. Ad spend and sessions from Scale Insights are kept.',
  },
} as const
type ReportKind = keyof typeof REPORTS
const report = ref<ReportKind>('products')
const reportItems = (Object.keys(REPORTS) as ReportKind[]).map((k) => ({
  value: k,
  label: REPORTS[k].label,
}))
const file = ref<File | null>(null)
const inputKey = ref(0)
const batch = ref<ImportBatchDetail | null>(null)
const busy = ref<'check' | 'confirm' | null>(null)
const error = ref('')

watch(open, (v) => {
  if (!v) return
  file.value = null
  batch.value = null
  error.value = ''
  inputKey.value++
  market.value =
    filters.marketplace !== 'ALL' ? filters.marketplace : (marketItems.value[0]?.value ?? 'US')
})

/** Required fields the automatic mapping could not find */
const unmapped = computed(() =>
  (batch.value?.fields ?? []).filter((f) => f.required && f.column === null).map((f) => f.label),
)
const committed = computed(() => batch.value?.status === 'committed')

function onFile(e: Event) {
  file.value = (e.target as HTMLInputElement).files?.[0] ?? null
  batch.value = null
  error.value = ''
}

/** Upload, then validate with the detected mapping (nothing is stored yet) */
async function check() {
  if (!file.value || busy.value) return
  busy.value = 'check'
  error.value = ''
  try {
    let b = await actions.upload(file.value, {
      importType: REPORTS[report.value].importType,
      source: REPORTS[report.value].source,
      market: market.value,
      dateFormat: 'auto',
    })
    if (!b.fields.some((f) => f.required && f.column === null)) {
      b = await actions.preview(b.id, {
        mapping: Object.fromEntries(b.fields.map((f) => [f.key, f.column])),
        market: market.value,
        dateFormat: 'auto',
      })
    }
    batch.value = b
  } catch (e) {
    error.value = apiError(e).message
  } finally {
    busy.value = null
  }
}

async function confirm() {
  if (!batch.value?.previewHash || busy.value) return
  busy.value = 'confirm'
  error.value = ''
  try {
    const b = await actions.confirm(batch.value.id, batch.value.previewHash)
    batch.value = b
    toast.add({
      title: `Imported ${plural(b.counts.imported, 'row')} from Sellerboard`,
      description: 'Sales, profit and parent views now include this data.',
      color: 'success',
      icon: 'i-lucide-check-circle',
    })
    emit('imported', b)
    open.value = false
  } catch (e) {
    error.value = apiError(e).message
  } finally {
    busy.value = null
  }
}

const stats = computed(() => {
  const c = batch.value?.counts
  if (!c) return []
  return [
    { label: report.value === 'products' ? 'Product-days' : 'Rows', value: c.total, tone: '' },
    { label: 'Ready', value: c.valid, tone: 'text-success' },
    { label: 'Rejected', value: c.rejected, tone: c.rejected ? 'text-error' : 'text-muted' },
    { label: 'Conflicts', value: c.conflict, tone: c.conflict ? 'text-warning' : 'text-muted' },
    { label: 'Already stored', value: c.identical, tone: 'text-muted' },
    ...(c.removed ? [{ label: 'Old rows removed', value: c.removed, tone: 'text-warning' }] : []),
  ]
})
</script>

<template>
  <UModal
    v-model:open="open"
    title="Import Sellerboard report"
    description="Sellerboard Products or Orders export (CSV or XLSX), one marketplace per file"
    :ui="{ content: 'sm:max-w-xl' }"
  >
    <template #body>
      <div class="flex flex-col gap-4">
        <UFormField label="Report" required>
          <USelect
            v-model="report"
            :items="reportItems"
            value-key="value"
            class="w-full"
            :disabled="!!batch"
          />
        </UFormField>
        <UAlert
          color="neutral"
          variant="subtle"
          icon="i-lucide-info"
          :description="`${REPORTS[report].hint} Re-importing replaces those figures for the days in the file. Import last year's months too for the year-on-year columns.`"
        />

        <div class="grid gap-4 sm:grid-cols-3">
          <UFormField label="Marketplace" required>
            <USelect
              v-model="market"
              :items="marketItems"
              value-key="value"
              class="w-full"
              :disabled="!!batch"
            />
          </UFormField>
          <UFormField label="File" required class="sm:col-span-2">
            <input
              :key="inputKey"
              type="file"
              accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
              class="block w-full text-sm file:me-3 file:rounded-md file:border-0 file:bg-elevated file:px-3 file:py-1.5 file:text-sm file:font-medium"
              aria-label="Sellerboard report file"
              @change="onFile"
            />
          </UFormField>
        </div>

        <UAlert
          v-if="error"
          color="error"
          variant="subtle"
          icon="i-lucide-circle-alert"
          :title="error"
          role="alert"
        />

        <template v-if="batch">
          <UAlert
            v-if="unmapped.length"
            color="warning"
            variant="subtle"
            icon="i-lucide-triangle-alert"
            title="Some columns need mapping by hand"
            :description="`Not found in the file: ${unmapped.join(', ')}. Finish this import in Data Feeder.`"
            :actions="[
              {
                label: 'Open in Data Feeder',
                icon: 'i-lucide-external-link',
                color: 'neutral',
                variant: 'outline',
                to: `/data-feeder/import?id=${batch.id}`,
              },
            ]"
          />
          <template v-else>
            <dl
              class="grid grid-cols-3 sm:grid-cols-6 gap-px overflow-hidden rounded-lg border border-default bg-default"
            >
              <div v-for="s in stats" :key="s.label" class="bg-default p-3">
                <dt class="text-xs text-muted">{{ s.label }}</dt>
                <dd class="mt-0.5 text-lg font-semibold num" :class="s.tone">
                  {{ formatNumber(s.value) }}
                </dd>
              </div>
            </dl>
            <p v-if="batch.errorSummary" class="text-sm text-muted">{{ batch.errorSummary }}</p>
            <p class="text-xs text-muted">
              <ULink :to="`/data-feeder/import?id=${batch.id}`" class="underline"
                >Review rows in Data Feeder</ULink
              >
              <template v-if="batch.counts.rejected || batch.counts.conflict">
                ·
                <button
                  type="button"
                  class="underline"
                  @click="
                    actions.downloadErrors(batch.id).catch((e) => (error = apiError(e).message))
                  "
                >
                  Error report (CSV)
                </button>
              </template>
            </p>
          </template>
        </template>
      </div>
    </template>

    <template #footer>
      <div class="flex w-full items-center justify-end gap-2">
        <p v-if="batch && !unmapped.length && !canConfirm" class="me-auto text-sm text-muted">
          A team lead or admin confirms imports.
        </p>
        <UButton color="neutral" variant="ghost" label="Cancel" @click="open = false" />
        <UButton
          v-if="!batch || unmapped.length"
          icon="i-lucide-scan-search"
          label="Check file"
          :loading="busy === 'check'"
          :disabled="!file || !!batch"
          @click="check"
        />
        <UButton
          v-else-if="canConfirm && !committed"
          icon="i-lucide-check"
          :label="
            batch.counts.valid
              ? `Import ${plural(batch.counts.valid, 'row')}`
              : batch.counts.removed
                ? `Remove ${plural(batch.counts.removed, 'old row')}`
                : 'Nothing new to import'
          "
          :loading="busy === 'confirm'"
          :disabled="!(batch.counts.valid || batch.counts.removed) || !batch.previewHash"
          @click="confirm"
        />
      </div>
    </template>
  </UModal>
</template>
