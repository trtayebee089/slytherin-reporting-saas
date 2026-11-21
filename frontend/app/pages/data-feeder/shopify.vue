<script setup lang="ts">
/**
 * Shopify period financials: the bi-weekly sheet's SHOPIFY PROFIT tab as a form. Shopify Sales and
 * the store costs (from Sellerboard and Meta/Google Ads) per period; Contribution Profit is
 * Shopify Sales minus every cost. Typed-in figures win over imported ones for the same period.
 * The Overview's Shopify (US) block uses periods that exactly cover its windows.
 */
import type { ShopifyFinancialsEntry, ShopifyFinancialsInput } from '~/types/api'

useHead({ title: 'Shopify Financials · Data Feeder' })

const toast = useToast()
const ui = useUiStore()
const filters = useFiltersStore()
const canEdit = useCan('feeder.fees')
const canImport = useCan('feeder.import')
const actions = useDataFeederActions()
const { data, pending, error, refresh } = useShopifyFinancials()

/* The fill-in workbook: the last six dashboard bi-weeks, already dated, for the team to fill */
const downloading = ref(false)
async function downloadTemplate() {
  downloading.value = true
  try {
    await actions.downloadShopifyTemplate()
  } catch (e) {
    toast.add({ title: apiError(e).message, color: 'error', icon: 'i-lucide-circle-alert' })
  } finally {
    downloading.value = false
  }
}

/** Rows in the sheet's order; `cost` rows are subtracted from Shopify Sales */
const FIELDS = [
  { key: 'shopifySales', label: 'Shopify Sales', hint: 'Sellerboard, Shopify store', cost: false },
  { key: 'shippingCosts', label: 'Shipping costs', hint: 'Sellerboard', cost: true },
  { key: 'paymentFees', label: 'Payment fees', hint: 'Sellerboard', cost: true },
  { key: 'costOfGoods', label: 'Cost of goods', hint: 'Sellerboard', cost: true },
  { key: 'taxes', label: 'Tax', hint: 'Sellerboard', cost: true },
  { key: 'metaAdSpend', label: 'Advertising cost (Facebook)', hint: 'Meta Ads', cost: true },
  { key: 'googleAdSpend', label: 'Advertising cost (Google)', hint: 'Sellerboard', cost: true },
  {
    key: 'mcfFees',
    label: 'Amazon fees → FBA fee (MCF)',
    hint: 'Sellerboard, all marketplaces',
    cost: true,
  },
] as const
const META_FIELDS = [
  { key: 'metaAdSales', label: 'Meta ad sales (purchases value)', money: true },
  { key: 'metaAdOrders', label: 'Meta ad orders (purchases)', money: false },
  { key: 'metaClicks', label: 'Meta clicks (all)', money: false },
  { key: 'metaImpressions', label: 'Meta impressions', money: false },
  { key: 'metaAddsToCart', label: 'Meta adds to cart', money: false },
  { key: 'metaContentViews', label: 'Meta content views', money: false },
] as const
type AmountKey = (typeof FIELDS)[number]['key'] | (typeof META_FIELDS)[number]['key']

const blank = () => ({
  periodStart: filters.range.from,
  periodEnd: filters.range.to,
  notes: '',
  values: Object.fromEntries([...FIELDS, ...META_FIELDS].map((f) => [f.key, ''])) as Record<
    AmountKey,
    string
  >,
})
const form = reactive(blank())
const saving = ref(false)
const formError = ref('')
const fieldErrors = ref<Record<string, string>>({})
const showMeta = ref(false)

const num = (v: string) => (v.trim() === '' ? null : Number(v.replace(/[$,\s]/g, '')))
const preview = computed(() => {
  const vals = FIELDS.map((f) => num(form.values[f.key]))
  if (vals.some((v) => v === null || Number.isNaN(v))) return null
  const [sales, ...costs] = vals as number[]
  const profit = sales! - costs.reduce((a, b) => a + b, 0)
  return { profit, margin: sales ? profit / sales : null }
})

function edit(e: ShopifyFinancialsEntry) {
  form.periodStart = e.periodStart
  form.periodEnd = e.periodEnd
  form.notes = e.notes ?? ''
  for (const f of [...FIELDS, ...META_FIELDS]) {
    const v = e[f.key]
    form.values[f.key] = v === null || v === undefined ? '' : String(v)
  }
  showMeta.value = META_FIELDS.some((f) => e[f.key] !== null)
  window.scrollTo({ top: 0, behavior: 'smooth' })
}

function reset() {
  Object.assign(form, blank())
  formError.value = ''
  fieldErrors.value = {}
}

async function save() {
  formError.value = ''
  fieldErrors.value = {}
  const req: ShopifyFinancialsInput = {
    periodStart: form.periodStart,
    periodEnd: form.periodEnd,
    notes: form.notes.trim() || null,
  } as ShopifyFinancialsInput
  for (const f of [...FIELDS, ...META_FIELDS]) {
    const v = num(form.values[f.key])
    if (v !== null && Number.isNaN(v)) {
      fieldErrors.value[f.key] = 'Enter a number'
      return
    }
    ;(req as unknown as Record<string, number | null>)[f.key] = v
  }
  saving.value = true
  try {
    await actions.saveShopifyFinancials(req)
    toast.add({ title: 'Shopify figures saved', icon: 'i-lucide-check', color: 'success' })
    await refresh()
  } catch (e) {
    const { message, fields } = apiError(e)
    formError.value = message
    fieldErrors.value = fields
  } finally {
    saving.value = false
  }
}

async function remove(e: ShopifyFinancialsEntry) {
  if (
    !window.confirm(`Delete the figures typed in for ${formatPeriod(e.periodStart, e.periodEnd)}?`)
  )
    return
  try {
    await actions.deleteShopifyFinancials(e.id)
    toast.add({ title: 'Entry deleted', icon: 'i-lucide-trash-2' })
    await refresh()
  } catch (err) {
    toast.add({ title: apiError(err).message, color: 'error', icon: 'i-lucide-circle-alert' })
  }
}

const SOURCE_LABELS: Record<string, string> = {
  manual: 'Typed in',
  sellerboard: 'Sellerboard import',
  meta_ads: 'Meta Ads import',
  meta_api: 'Meta API (auto-sync)',
  generic: 'File import',
}
const money = (v: number | null | undefined) =>
  v === null || v === undefined ? '—' : formatMoney(v, 'USD', 2)
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader
      title="Shopify Financials"
      :subtitle="`Shopify Sales and store costs per period for ${ui.activeClient.name} (the sheet's SHOPIFY PROFIT tab)`"
    >
      <template #actions>
        <UButton
          color="neutral"
          variant="outline"
          size="sm"
          icon="i-lucide-download"
          label="Download template"
          :loading="downloading"
          @click="downloadTemplate"
        />
        <UButton
          v-if="canImport"
          to="/data-feeder/import?type=shopify_period_costs&source=template"
          color="neutral"
          variant="outline"
          size="sm"
          icon="i-lucide-file-up"
          label="Import filled template"
        />
      </template>
    </PageHeader>

    <UAlert
      color="neutral"
      variant="subtle"
      icon="i-lucide-info"
      title="How these figures are used"
      description="Contribution Profit = Shopify Sales − shipping − payment fees − COGS − tax − Facebook ads − Google ads − MCF fees. The Overview's Shopify (US) block uses periods that cover its date range exactly (one bi-weekly period, or daily rows), so enter the same dates as the report period. Store sessions, orders and conversion come from the Shopify daily report import."
    />

    <SectionCard v-if="canEdit" title="Enter a period" flush :present-section="false">
      <form class="flex flex-col gap-4 p-4" @submit.prevent="save">
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <UFormField label="Period start" required :error="fieldErrors.periodStart">
            <UInput v-model="form.periodStart" type="date" class="w-full" />
          </UFormField>
          <UFormField label="Period end" required :error="fieldErrors.periodEnd">
            <UInput v-model="form.periodEnd" type="date" class="w-full" />
          </UFormField>
          <UFormField label="Notes" class="sm:col-span-2" :error="fieldErrors.notes">
            <UInput v-model="form.notes" maxlength="500" placeholder="Optional" class="w-full" />
          </UFormField>
        </div>

        <div class="grid gap-x-4 gap-y-3 sm:grid-cols-2 lg:grid-cols-4">
          <UFormField
            v-for="f in FIELDS"
            :key="f.key"
            :label="f.label"
            :hint="f.hint"
            :error="fieldErrors[f.key]"
          >
            <UInput
              v-model="form.values[f.key]"
              :aria-label="f.label"
              inputmode="decimal"
              placeholder="0.00"
              class="w-full"
              :ui="{ base: 'num text-right' }"
            >
              <template #leading><span class="text-xs text-muted">$</span></template>
            </UInput>
          </UFormField>
        </div>

        <button
          type="button"
          class="self-start text-xs font-medium text-muted hover:text-highlighted"
          @click="showMeta = !showMeta"
        >
          <UIcon
            name="i-lucide-chevron-right"
            class="size-3.5 align-[-3px] transition-transform"
            :class="showMeta ? 'rotate-90' : ''"
          />
          Meta Ads results (optional: ad sales, orders, CTR and CPC rows)
        </button>
        <div v-if="showMeta" class="grid gap-x-4 gap-y-3 sm:grid-cols-2 lg:grid-cols-4">
          <UFormField
            v-for="f in META_FIELDS"
            :key="f.key"
            :label="f.label"
            :error="fieldErrors[f.key]"
          >
            <UInput
              v-model="form.values[f.key]"
              :aria-label="f.label"
              inputmode="decimal"
              class="w-full"
              :ui="{ base: 'num text-right' }"
            />
          </UFormField>
        </div>

        <div
          class="flex flex-wrap items-center justify-between gap-3 rounded-md bg-elevated/50 px-3 py-2"
        >
          <p class="text-sm" aria-live="polite">
            <span class="text-muted">Contribution Profit: </span>
            <span
              v-if="preview"
              class="font-semibold num"
              :class="preview.profit < 0 ? 'text-(--metric-negative)' : 'text-(--metric-positive)'"
            >
              {{ money(preview.profit) }}
              <span class="font-normal text-muted">({{ formatPercent(preview.margin, 2) }})</span>
            </span>
            <span v-else class="text-dimmed">enter all eight amounts</span>
          </p>
          <div class="flex gap-2">
            <UButton color="neutral" variant="ghost" label="Clear" @click="reset" />
            <UButton type="submit" icon="i-lucide-save" label="Save period" :loading="saving" />
          </div>
        </div>
        <p v-if="formError" class="text-sm text-error" role="alert">{{ formError }}</p>
      </form>
    </SectionCard>

    <SectionCard
      title="Saved periods"
      description="Typed-in figures win over imported ones for the same period and amount."
      flush
      skeleton="table"
      :loading="pending"
      :error="error"
      :empty="!data?.items.length"
      empty-title="No Shopify figures yet"
      empty-description="Enter a period above, or import a Sellerboard / Meta Ads file."
      @retry="refresh()"
    >
      <div class="overflow-x-auto">
        <table class="w-full min-w-[960px] text-sm num">
          <thead class="bg-elevated/50 text-xs text-muted">
            <tr>
              <th scope="col" class="px-3 py-2 text-left font-medium">Period</th>
              <th scope="col" class="px-3 py-2 text-left font-medium">Source</th>
              <th
                v-for="f in FIELDS"
                :key="f.key"
                scope="col"
                class="px-3 py-2 text-right font-medium whitespace-nowrap"
              >
                {{ f.label.replace('Advertising cost', 'Ads').replace('Amazon fees → ', '') }}
              </th>
              <th scope="col" class="px-3 py-2 text-right font-medium">Contribution</th>
              <th scope="col" class="px-3 py-2"><span class="sr-only">Actions</span></th>
            </tr>
          </thead>
          <tbody class="divide-y divide-default">
            <tr v-for="e in data?.items ?? []" :key="e.id" class="hover:bg-elevated/30">
              <td class="px-3 py-2 whitespace-nowrap text-highlighted">
                {{ formatPeriod(e.periodStart, e.periodEnd) }}
              </td>
              <td class="px-3 py-2 whitespace-nowrap text-muted">
                {{ SOURCE_LABELS[e.source] ?? e.source }}
                <span v-if="e.updatedBy" class="block text-[11px] text-dimmed">{{
                  e.updatedBy
                }}</span>
              </td>
              <td v-for="f in FIELDS" :key="f.key" class="px-3 py-2 text-right">
                {{ money(e[f.key]) }}
              </td>
              <td
                class="px-3 py-2 text-right font-semibold"
                :class="
                  e.contributionProfit === null
                    ? 'text-dimmed'
                    : e.contributionProfit < 0
                      ? 'text-(--metric-negative)'
                      : 'text-(--metric-positive)'
                "
              >
                {{ money(e.contributionProfit) }}
              </td>
              <td class="px-3 py-2 text-right whitespace-nowrap">
                <template v-if="canEdit">
                  <UButton
                    size="xs"
                    color="neutral"
                    variant="ghost"
                    icon="i-lucide-pencil"
                    :aria-label="`Edit ${formatPeriod(e.periodStart, e.periodEnd)}`"
                    @click="edit(e)"
                  />
                  <UButton
                    v-if="e.source === 'manual'"
                    size="xs"
                    color="error"
                    variant="ghost"
                    icon="i-lucide-trash-2"
                    :aria-label="`Delete ${formatPeriod(e.periodStart, e.periodEnd)}`"
                    @click="remove(e)"
                  />
                </template>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </SectionCard>
  </div>
</template>
