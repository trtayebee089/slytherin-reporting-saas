<script setup lang="ts">
import type {
  DateFormatChoice,
  ImportBatchDetail,
  ImportRowOutcome,
  ImportSource,
  ImportType,
} from '~/types/api'

useHead({ title: 'Import Data · Data Feeder' })

const route = useRoute()
const router = useRouter()
const toast = useToast()
const ui = useUiStore()
const canImport = useCan('feeder.import')
const canConfirm = useCan('feeder.confirm')
const actions = useDataFeederActions()
const { data: meta } = useDataFeederMeta()

/** Header-only CSV with the product catalog columns (public/templates) */
const PRODUCT_TEMPLATE = '/templates/product-catalog-template.csv?v=2'

/* ── Step 1: choose what the file is ── */
/** Select sentinels (select options cannot have empty values) */
const NONE = 'none'
const UNMAPPED = -1
/** Import types that can take a period for the whole file */
const PERIOD_TYPES: ImportType[] = ['marketplace_period_metrics', 'shopify_period_costs']
const opt = (v: string) => (v === NONE ? undefined : v)
// "Import products" on the Products page links here with ?type=products; the Shopify
// Financials page with ?type=shopify_period_costs&source=template
const productsLink = route.query.type === 'products' && !route.query.id
const templateLink = route.query.source === 'template' && !route.query.id
const form = reactive({
  importType: (productsLink
    ? 'products'
    : templateLink
      ? 'shopify_period_costs'
      : 'marketplace_daily_metrics') as ImportType,
  source: (productsLink ? 'generic' : templateLink ? 'template' : 'scale_insights') as ImportSource,
  market: NONE,
  currency: NONE,
  periodStart: '',
  periodEnd: '',
  dateFormat: 'auto' as DateFormatChoice,
})
const file = ref<File | null>(null)
const busy = ref<'upload' | 'preview' | 'confirm' | 'retry' | null>(null)
const fieldErrors = ref<Record<string, string>>({})
const problem = ref('')

const typeItems = computed(() =>
  (meta.value?.types ?? []).map((t) => ({ value: t.key, label: t.label })),
)
const sourceItems = computed(() =>
  (meta.value?.sources ?? [])
    .filter((s) => s.types.includes(form.importType))
    .map((s) => ({ value: s.key, label: s.label })),
)
watch(
  () => form.importType,
  () => {
    if (!sourceItems.value.some((s) => s.value === form.source))
      form.source = sourceItems.value[0]?.value ?? 'generic'
  },
)
const sourceNote = computed(() => meta.value?.sources.find((s) => s.key === form.source)?.note)

async function downloadTemplate() {
  try {
    await actions.downloadShopifyTemplate()
  } catch (e) {
    toast.add({ title: apiError(e).message, color: 'error', icon: 'i-lucide-circle-alert' })
  }
}
const marketItems = computed(() => [
  { value: NONE, label: 'Not set' },
  ...(meta.value?.markets ?? []).map((m) => ({
    value: m.code,
    label: `${m.code} · ${m.currency}`,
  })),
])
const currencyItems = computed(() => [
  { value: NONE, label: 'Marketplace default' },
  ...(meta.value?.currencies ?? []).map((c) => ({ value: c, label: c })),
])
const DATE_FORMATS = [
  { value: 'auto', label: 'Automatic (YYYY-MM-DD or DD.MM.YYYY)' },
  { value: 'm/d/Y', label: 'MM/DD/YYYY (US)' },
  { value: 'd/m/Y', label: 'DD/MM/YYYY (European)' },
]
const maxMb = computed(() => Math.round((meta.value?.limits.maxFileBytes ?? 20971520) / 1048576))

function onFile(e: Event) {
  file.value = (e.target as HTMLInputElement).files?.[0] ?? null
}

/* ── Batch state (steps 2 and 3) ── */
const batch = ref<ImportBatchDetail | null>(null)
/** field => column index, UNMAPPED (-1) when not mapped */
const mapping = ref<Record<string, number>>({})
const sheet = ref<string | undefined>(undefined)
const headerRow = ref<number | null>(null)

function load(b: ImportBatchDetail) {
  batch.value = b
  mapping.value = Object.fromEntries(b.fields.map((f) => [f.key, f.column ?? UNMAPPED]))
  sheet.value = b.sheet ?? undefined
  headerRow.value = b.headerRow
  form.market = b.market ?? form.market
  form.currency = b.currency ?? NONE
  form.periodStart = b.periodStart ?? ''
  form.periodEnd = b.periodEnd ?? ''
  form.dateFormat = b.dateFormat
  if (route.query.id !== b.id) router.replace({ query: { ...route.query, id: b.id } })
}

function fail(e: unknown) {
  const { message, fields } = apiError(e)
  fieldErrors.value = fields
  problem.value = message
}

async function upload() {
  if (!file.value || busy.value) return
  busy.value = 'upload'
  fieldErrors.value = {}
  problem.value = ''
  try {
    load(
      await actions.upload(file.value, {
        importType: form.importType,
        source: form.source,
        market: opt(form.market),
        currency: opt(form.currency),
        periodStart: form.periodStart || undefined,
        periodEnd: form.periodEnd || undefined,
        dateFormat: form.dateFormat,
      }),
    )
  } catch (e) {
    fail(e)
  } finally {
    busy.value = null
  }
}

async function validate() {
  if (!batch.value || busy.value) return
  busy.value = 'preview'
  fieldErrors.value = {}
  problem.value = ''
  try {
    load(
      await actions.preview(batch.value.id, {
        mapping: Object.fromEntries(
          Object.entries(mapping.value).map(([k, v]) => [k, v === UNMAPPED ? null : v]),
        ),
        sheet: sheet.value ?? null,
        headerRow: headerRow.value,
        market: opt(form.market) ?? null,
        currency: opt(form.currency) ?? null,
        periodStart: form.periodStart || null,
        periodEnd: form.periodEnd || null,
        dateFormat: form.dateFormat,
      }),
    )
    rowsTab.value = batch.value!.counts.rejected ? 'invalid,duplicate' : 'valid'
    await loadRows()
  } catch (e) {
    fail(e)
  } finally {
    busy.value = null
  }
}

async function confirm() {
  if (!batch.value?.previewHash || busy.value) return
  busy.value = 'confirm'
  problem.value = ''
  try {
    const b = await actions.confirm(batch.value.id, batch.value.previewHash)
    load(b)
    // Shown only after the API confirmed the rows were stored
    toast.add({
      title: `Imported ${plural(b.counts.imported, 'row')}`,
      description: b.counts.identical
        ? `${b.counts.identical} rows were already stored and skipped.`
        : undefined,
      color: 'success',
      icon: 'i-lucide-check-circle',
    })
    await loadRows()
  } catch (e) {
    fail(e)
  } finally {
    busy.value = null
  }
}

async function retry() {
  if (!batch.value || busy.value) return
  busy.value = 'retry'
  try {
    load(await actions.retry(batch.value.id))
    rows.value = []
  } catch (e) {
    fail(e)
  } finally {
    busy.value = null
  }
}

function startOver() {
  batch.value = null
  file.value = null
  rows.value = []
  problem.value = ''
  fieldErrors.value = {}
  router.replace({ query: { ...route.query, id: undefined } })
}

/* ── Row outcomes ── */
const rowsTab = ref('invalid,duplicate')
const rows = ref<ImportRowOutcome[]>([])
const rowsTotal = ref(0)
const rowsPage = ref(1)
const ROW_TABS = computed(() => {
  const c = batch.value?.counts
  return [
    { value: 'invalid,duplicate', label: `Rejected (${c?.rejected ?? 0})` },
    { value: 'conflict', label: `Conflicts (${c?.conflict ?? 0})` },
    { value: 'identical', label: `Already stored (${c?.identical ?? 0})` },
    { value: 'replaced', label: 'Overridden in file' },
    {
      value: batch.value?.status === 'committed' ? 'imported' : 'valid',
      label:
        batch.value?.status === 'committed'
          ? `Imported (${c?.imported ?? 0})`
          : `Ready (${c?.valid ?? 0})`,
    },
  ]
})
async function loadRows() {
  if (!batch.value || batch.value.status === 'uploaded') return
  try {
    const res = await actions.rows(batch.value.id, rowsTab.value, rowsPage.value)
    rows.value = res.items
    rowsTotal.value = res.total
  } catch (e) {
    fail(e)
  }
}
watch([rowsTab, rowsPage], loadRows)
watch(rowsTab, () => (rowsPage.value = 1))

const mappedColumnsUsed = computed(() => {
  const used = new Map<number, number>()
  for (const v of Object.values(mapping.value))
    if (v !== UNMAPPED) used.set(v, (used.get(v) ?? 0) + 1)
  return used
})
const columnItems = computed(() => [
  { value: UNMAPPED, label: '— Not mapped —' },
  ...(batch.value?.columns ?? []).map((c) => ({
    value: c.index,
    label: `${c.index + 1}. ${c.header || '(blank header)'}${c.status === 'ignored' ? ' · ignored by default' : ''}`,
  })),
])
const missingRequired = computed(() =>
  (batch.value?.fields ?? []).filter((f) => f.required && mapping.value[f.key] === UNMAPPED),
)
const stage = computed(() =>
  !batch.value
    ? 1
    : batch.value.status === 'uploaded'
      ? 2
      : batch.value.status === 'failed'
        ? 2
        : 3,
)

onMounted(async () => {
  const id = route.query.id
  if (typeof id === 'string' && id) {
    try {
      load(await actions.getImport(id))
      if (batch.value!.status !== 'uploaded') await loadRows()
    } catch (e) {
      fail(e)
    }
  }
})

// A different client means a different tenant: drop the open batch
watch(
  () => ui.activeClient.id,
  (next, prev) => prev && next !== prev && startOver(),
)

const STATUS_CHIP: Record<string, 'neutral' | 'success' | 'error' | 'warning' | 'info'> = {
  valid: 'info',
  imported: 'success',
  invalid: 'error',
  duplicate: 'error',
  conflict: 'warning',
  identical: 'neutral',
  replaced: 'neutral',
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader
      title="Import Data"
      :subtitle="`Into ${ui.activeClient.name} · upload, map, validate, then confirm`"
    >
      <template #actions>
        <UButton
          to="/data-feeder/history"
          color="neutral"
          variant="outline"
          icon="i-lucide-list-checks"
          label="Import history"
        />
      </template>
    </PageHeader>

    <ol class="flex flex-wrap gap-2 text-sm" aria-label="Import steps">
      <li
        v-for="(s, i) in ['Upload', 'Map & validate', 'Review & confirm']"
        :key="s"
        class="flex items-center gap-2 rounded-full border px-3 py-1"
        :class="
          stage === i + 1
            ? 'border-primary text-primary'
            : stage > i + 1
              ? 'border-default text-muted'
              : 'border-default text-dimmed'
        "
        :aria-current="stage === i + 1 ? 'step' : undefined"
      >
        <UIcon v-if="stage > i + 1" name="i-lucide-check" class="size-4" />
        <span v-else class="num">{{ i + 1 }}</span>
        {{ s }}
      </li>
    </ol>

    <UAlert
      v-if="problem"
      color="error"
      variant="subtle"
      icon="i-lucide-circle-alert"
      :title="problem"
      role="alert"
    >
      <template v-if="Object.keys(fieldErrors).length > 1" #description>
        <ul class="list-disc ps-5">
          <li v-for="(m, k) in fieldErrors" :key="k">{{ m }}</li>
        </ul>
      </template>
    </UAlert>

    <!-- Step 1 -->
    <SectionCard v-if="!batch" flush title="1. What are you importing?" :loading="!meta">
      <form class="grid gap-4 p-4 md:grid-cols-2" @submit.prevent="upload">
        <UFormField label="Data" required>
          <USelect v-model="form.importType" :items="typeItems" value-key="value" class="w-full" />
        </UFormField>
        <UFormField label="Source" required :description="sourceNote">
          <USelect v-model="form.source" :items="sourceItems" value-key="value" class="w-full" />
        </UFormField>
        <UFormField
          label="Marketplace"
          :required="
            [
              'marketplace_daily_metrics',
              'product_daily_metrics',
              'product_order_lines',
              'product_period_report',
            ].includes(form.importType)
          "
          :error="fieldErrors.market"
          description="The marketplace the whole file covers (or map a column later)."
        >
          <USelect v-model="form.market" :items="marketItems" value-key="value" class="w-full" />
        </UFormField>
        <UFormField label="Currency" :error="fieldErrors.currency">
          <USelect
            v-model="form.currency"
            :items="currencyItems"
            value-key="value"
            class="w-full"
          />
        </UFormField>
        <template v-if="PERIOD_TYPES.includes(form.importType)">
          <UFormField label="Period start" description="Unless the file has period columns">
            <UInput v-model="form.periodStart" type="date" class="w-full" />
          </UFormField>
          <UFormField label="Period end" :error="fieldErrors.periodEnd">
            <UInput v-model="form.periodEnd" type="date" class="w-full" />
          </UFormField>
        </template>
        <UFormField label="Date format">
          <USelect
            v-model="form.dateFormat"
            :items="DATE_FORMATS"
            value-key="value"
            class="w-full"
          />
        </UFormField>
        <UFormField
          label="File"
          required
          :error="fieldErrors.file"
          :description="`.csv (UTF-8) or .xlsx, up to ${maxMb} MB and ${(meta?.limits.maxRows ?? 100000).toLocaleString()} rows. Macros and formulas are not imported.`"
        >
          <input
            type="file"
            accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
            class="block w-full text-sm file:me-3 file:rounded-md file:border-0 file:bg-elevated file:px-3 file:py-1.5 file:text-sm file:font-medium"
            aria-label="File to import"
            @change="onFile"
          />
        </UFormField>
        <UAlert
          v-if="form.importType === 'shopify_period_costs'"
          class="md:col-span-2"
          color="neutral"
          variant="subtle"
          icon="i-lucide-file-spreadsheet"
          title="Shopify costs template"
          description='Meta, Google and Sellerboard figures with no export: download the template, fill it in Excel or Google Sheets, download it as XLSX or CSV and import it here with source "Shopify costs template". Rows left without amounts are skipped.'
          :actions="[
            {
              label: 'Download template (XLSX)',
              icon: 'i-lucide-download',
              color: 'neutral',
              variant: 'outline',
              onClick: downloadTemplate,
            },
          ]"
        />
        <UAlert
          v-if="form.importType === 'products'"
          class="md:col-span-2"
          color="neutral"
          variant="subtle"
          icon="i-lucide-file-spreadsheet"
          title="Product catalog template"
          :actions="[
            {
              label: 'Download template (CSV)',
              icon: 'i-lucide-download',
              color: 'neutral',
              variant: 'outline',
              href: PRODUCT_TEMPLATE,
              external: true,
              download: 'product-catalog-template.csv',
            },
          ]"
        >
          <template #description>
            <ul class="list-disc ps-4 space-y-0.5">
              <li>
                <strong>ASIN</strong> and <strong>Title</strong> are required; every other column
                may stay empty.
              </li>
              <li>
                One row per ASIN, or one per ASIN and marketplace when prices differ.
                <strong>Marketplace</strong>: US, UK, CA or AU; empty = the marketplace chosen
                above, else all of the client's.
              </li>
              <li>
                <strong>Price</strong> in the marketplace's currency (24.99);
                <strong>Launch Date</strong> as YYYY-MM-DD; <strong>Image URL</strong> starting with
                https://.
              </li>
              <li>
                <strong>Parent ASIN</strong> groups variations; <strong>Parent Title</strong> names
                a parent that is not in the catalog yet.
              </li>
            </ul>
          </template>
        </UAlert>
        <div class="md:col-span-2 flex justify-end">
          <UButton
            v-if="canImport"
            type="submit"
            icon="i-lucide-file-up"
            label="Upload and inspect"
            :loading="busy === 'upload'"
            :disabled="!file"
          />
          <p v-else class="text-sm text-muted">Your role can view imports but not upload them.</p>
        </div>
      </form>
    </SectionCard>

    <template v-else>
      <!-- Batch header -->
      <div class="flex flex-wrap items-center gap-3 rounded-lg border border-default p-4">
        <UIcon name="i-lucide-file-spreadsheet" class="size-6 text-muted" />
        <div class="min-w-0 flex-1">
          <p class="truncate font-medium text-highlighted">{{ batch.filename }}</p>
          <p class="text-sm text-muted">
            Import #{{ batch.id }} ·
            {{ meta?.types.find((t) => t.key === batch!.importType)?.label }} ·
            {{ meta?.sources.find((s) => s.key === batch!.source)?.label }} · uploaded by
            {{ batch.uploadedBy }}
          </p>
        </div>
        <UBadge
          :color="IMPORT_STATUS_LABELS[batch.status]?.color"
          variant="subtle"
          :label="IMPORT_STATUS_LABELS[batch.status]?.label"
        />
        <UButton
          color="neutral"
          variant="ghost"
          icon="i-lucide-plus"
          label="New import"
          @click="startOver"
        />
      </div>
      <UAlert
        v-if="batch.errorSummary && batch.status !== 'preview_ready'"
        color="warning"
        variant="subtle"
        icon="i-lucide-triangle-alert"
        :title="batch.errorSummary"
      />

      <!-- Step 2: mapping -->
      <SectionCard
        v-if="batch.status !== 'committed'"
        flush
        title="2. Map columns"
        description="Detected from the header row. Required fields must be mapped; columns left unmapped are not imported."
      >
        <div class="grid gap-4 p-4 md:grid-cols-4">
          <UFormField v-if="batch.sheets.length" label="Sheet">
            <USelect v-model="sheet" :items="batch.sheets" class="w-full" />
          </UFormField>
          <UFormField label="Header row" description="Row with the column names">
            <UInputNumber v-model="headerRow" :min="1" :max="1000" class="w-full" />
          </UFormField>
          <UFormField label="Marketplace" :error="fieldErrors.market">
            <USelect v-model="form.market" :items="marketItems" value-key="value" class="w-full" />
          </UFormField>
          <UFormField label="Currency">
            <USelect
              v-model="form.currency"
              :items="currencyItems"
              value-key="value"
              class="w-full"
            />
          </UFormField>
          <template v-if="PERIOD_TYPES.includes(batch.importType)">
            <UFormField label="Period start" :error="fieldErrors.periodStart">
              <UInput v-model="form.periodStart" type="date" class="w-full" />
            </UFormField>
            <UFormField label="Period end" :error="fieldErrors.periodEnd">
              <UInput v-model="form.periodEnd" type="date" class="w-full" />
            </UFormField>
          </template>
          <UFormField label="Date format">
            <USelect
              v-model="form.dateFormat"
              :items="DATE_FORMATS"
              value-key="value"
              class="w-full"
            />
          </UFormField>
        </div>

        <div class="overflow-x-auto">
          <table class="w-full text-sm">
            <thead class="bg-elevated/50 text-left text-xs uppercase text-muted">
              <tr>
                <th class="px-4 py-2 font-medium">Field</th>
                <th class="px-4 py-2 font-medium">Column in the file</th>
                <th class="px-4 py-2 font-medium">Status</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-default">
              <tr v-for="f in batch.fields" :key="f.key">
                <td class="px-4 py-2">
                  <span class="text-highlighted">{{ f.label }}</span>
                  <UBadge
                    v-if="f.required"
                    size="sm"
                    color="neutral"
                    variant="outline"
                    label="Required"
                    class="ms-2"
                  />
                </td>
                <td class="px-4 py-2 min-w-64">
                  <USelect
                    v-model="mapping[f.key]"
                    :items="columnItems"
                    value-key="value"
                    size="sm"
                    class="w-full"
                    :aria-label="`Column for ${f.label}`"
                    :disabled="!canImport"
                  />
                </td>
                <td class="px-4 py-2 text-xs">
                  <span v-if="fieldErrors[`mapping.${f.key}`]" class="text-error">{{
                    fieldErrors[`mapping.${f.key}`]
                  }}</span>
                  <span
                    v-else-if="
                      mapping[f.key] !== UNMAPPED &&
                      (mappedColumnsUsed.get(mapping[f.key]!) ?? 0) > 1
                    "
                    class="text-warning"
                    >Column used twice</span
                  >
                  <span v-else-if="mapping[f.key] !== UNMAPPED" class="text-success">Mapped</span>
                  <span v-else-if="f.required" class="text-error">Missing</span>
                  <span v-else class="text-dimmed">Optional, not mapped</span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div class="flex flex-wrap gap-1.5 p-4" aria-label="Columns in the file">
          <UBadge
            v-for="c in batch.columns"
            :key="c.index"
            size="sm"
            :color="
              c.status === 'mapped' ? 'success' : c.status === 'ignored' ? 'neutral' : 'warning'
            "
            variant="subtle"
            :label="`${c.header || '(blank)'} · ${c.status}`"
          />
        </div>

        <details class="border-t border-default">
          <summary class="cursor-pointer px-4 py-2 text-sm text-muted">
            Sample rows ({{ batch.sampleRows.length }})
          </summary>
          <div class="overflow-x-auto px-4 pb-4">
            <table class="text-xs">
              <thead>
                <tr class="text-left text-muted">
                  <th class="pe-3">Row</th>
                  <th v-for="c in batch.columns" :key="c.index" class="pe-3 whitespace-nowrap">
                    {{ c.header }}
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="r in batch.sampleRows" :key="r.row">
                  <td class="pe-3 num text-muted">{{ r.row }}</td>
                  <td v-for="(cell, i) in r.cells" :key="i" class="pe-3 whitespace-nowrap num">
                    {{ cell }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </details>

        <template #footer>
          <div class="flex w-full flex-wrap items-center justify-end gap-2">
            <span v-if="missingRequired.length" class="me-auto text-sm text-error">
              Map {{ missingRequired.map((f) => f.label).join(', ') }} first.
            </span>
            <UButton
              v-if="batch.status === 'failed' && canImport"
              color="neutral"
              variant="outline"
              icon="i-lucide-rotate-ccw"
              label="Retry"
              :loading="busy === 'retry'"
              @click="retry"
            />
            <UButton
              v-if="canImport"
              icon="i-lucide-scan-search"
              :label="batch.status === 'preview_ready' ? 'Validate again' : 'Validate'"
              :loading="busy === 'preview'"
              :disabled="batch.status === 'failed' || !!missingRequired.length"
              @click="validate"
            />
          </div>
        </template>
      </SectionCard>

      <!-- Step 3: review -->
      <SectionCard
        v-if="batch.status === 'preview_ready' || batch.status === 'committed'"
        flush
        :title="batch.status === 'committed' ? 'Result' : '3. Review and confirm'"
      >
        <dl
          class="grid grid-cols-2 gap-px bg-default sm:grid-cols-3 lg:grid-cols-6 border-b border-default"
        >
          <div
            v-for="[label, value, tone] in [
              ['Rows', batch.counts.total, ''],
              [
                batch.status === 'committed' ? 'Imported' : 'Ready',
                batch.status === 'committed' ? batch.counts.imported : batch.counts.valid,
                'text-success',
              ],
              ['Rejected', batch.counts.rejected, 'text-error'],
              ['Conflicts', batch.counts.conflict, 'text-warning'],
              ['Already stored', batch.counts.identical, 'text-muted'],
              ...(batch.counts.removed
                ? [['Old rows removed', batch.counts.removed, 'text-warning'] as const]
                : []),
              ['Mapping', `v${batch.mappingVersion}`, ''],
            ]"
            :key="String(label)"
            class="bg-default p-4"
          >
            <dt class="text-xs text-muted">{{ label }}</dt>
            <dd class="mt-1 text-xl font-semibold num" :class="tone">{{ value }}</dd>
          </div>
        </dl>
        <p v-if="batch.errorSummary" class="px-4 pt-3 text-sm text-muted">
          {{ batch.errorSummary }}
        </p>
        <p v-if="batch.counts.conflict" class="px-4 pt-2 text-sm text-warning">
          Conflicting rows already exist with different values. They are never overwritten; correct
          them at the source or record a correction.
        </p>

        <div class="flex flex-wrap items-center gap-2 px-4 pt-4">
          <UTabs v-model="rowsTab" :items="ROW_TABS" :content="false" size="sm" variant="pill" />
          <UButton
            v-if="batch.counts.rejected || batch.counts.conflict"
            class="ms-auto"
            size="sm"
            color="neutral"
            variant="outline"
            icon="i-lucide-download"
            label="Error report (CSV)"
            @click="actions.downloadErrors(batch.id).catch(fail)"
          />
        </div>
        <div class="overflow-x-auto p-4">
          <table v-if="rows.length" class="w-full text-sm">
            <thead class="text-left text-xs uppercase text-muted">
              <tr>
                <th class="py-1 pe-3 font-medium">Row</th>
                <th class="py-1 pe-3 font-medium">Outcome</th>
                <th class="py-1 pe-3 font-medium">Details</th>
                <th class="py-1 font-medium">Values in the file</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-default">
              <tr v-for="r in rows" :key="r.rowNumber" class="align-top">
                <td class="py-2 pe-3 num">{{ r.rowNumber }}</td>
                <td class="py-2 pe-3">
                  <UBadge
                    size="sm"
                    variant="subtle"
                    :color="STATUS_CHIP[r.status]"
                    :label="ROW_STATUS_LABELS[r.status]"
                  />
                </td>
                <td class="py-2 pe-3 min-w-64">
                  <p v-for="e in r.errors" :key="e" class="text-error">{{ e }}</p>
                  <p v-for="w in r.warnings" :key="w" class="text-warning">{{ w }}</p>
                  <p v-if="!r.errors.length && !r.warnings.length" class="text-muted">—</p>
                </td>
                <td class="py-2 text-xs text-muted">
                  <span v-for="(v, k) in r.sourceValues" :key="k" class="me-3 whitespace-nowrap"
                    >{{ k }}: <span class="text-default">{{ v || '∅' }}</span></span
                  >
                </td>
              </tr>
            </tbody>
          </table>
          <p v-else class="py-6 text-center text-sm text-muted">No rows in this group.</p>
          <UPagination
            v-if="rowsTotal > 50"
            v-model:page="rowsPage"
            :total="rowsTotal"
            :items-per-page="50"
            class="mt-3"
          />
        </div>

        <template v-if="batch.status === 'preview_ready'" #footer>
          <div class="flex w-full flex-wrap items-center justify-end gap-3">
            <p class="me-auto text-sm text-muted">
              Confirming stores {{ batch.counts.valid }} rows for {{ ui.activeClient.name }}.
              <template v-if="batch.counts.removed">
                It also removes {{ batch.counts.removed }} rows an earlier import of this report
                stored for these dates that this file no longer has.
              </template>
              <template v-if="batch.importType.startsWith('marketplace_')">
                Values already stored for the same marketplace and date are replaced; rejected and
                unchanged rows are skipped.
              </template>
              <template v-else>Rejected, conflicting and already stored rows are skipped.</template>
            </p>
            <UButton
              v-if="canConfirm"
              color="primary"
              icon="i-lucide-check"
              :label="
                batch.counts.valid
                  ? `Confirm import of ${plural(batch.counts.valid, 'row')}`
                  : batch.counts.removed
                    ? `Remove ${plural(batch.counts.removed, 'old row')}`
                    : 'Nothing new to import'
              "
              :loading="busy === 'confirm'"
              :disabled="!(batch.counts.valid || batch.counts.removed)"
              @click="confirm"
            />
            <p v-else class="text-sm text-muted">A team lead or admin confirms imports.</p>
          </div>
        </template>
      </SectionCard>
    </template>
  </div>
</template>
