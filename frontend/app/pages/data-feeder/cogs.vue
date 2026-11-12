<script setup lang="ts">
import type { CogsHistoryResponse, CogsProductRow, CogsStatus, MarketplaceCode } from '~/types/api'
import { currencyFor } from '~/config/app'

useHead({ title: 'Product COGS · Data Feeder' })

const toast = useToast()
const ui = useUiStore()
const filters = useFiltersStore()
const canEdit = useCan('feeder.cogs')

/** Imported costs without a date are stored from 2000-01-01: they apply to all dates */
const sinceLabel = (date: string, word = 'since') =>
  date <= '2000-01-01' ? 'all dates' : `${word} ${formatDate(date, 'MMM D, YYYY')}`
const actions = useDataFeederActions()

const search = ref('')
const debounced = refDebounced(search, 300)
const status = ref<CogsStatus | 'all'>('all')
const page = ref(1)
watch([debounced, status, () => filters.marketplace, () => filters.client], () => (page.value = 1))

const { data, pending, error, refresh } = useCogs(() => ({
  search: debounced.value,
  status: status.value,
  page: page.value,
}))

const STATUS_ITEMS = [
  { value: 'all', label: 'All products' },
  { value: 'unconfigured', label: 'No cost' },
  { value: 'partial', label: 'Some marketplaces missing' },
  { value: 'configured', label: 'Configured' },
]
const STATUS_CHIP: Record<CogsStatus, { label: string; color: 'success' | 'warning' | 'error' }> = {
  configured: { label: 'Configured', color: 'success' },
  partial: { label: 'Partial', color: 'warning' },
  unconfigured: { label: 'No cost', color: 'error' },
}

/* ── Set or correct a cost ── */
const editOpen = ref(false)
const saving = ref(false)
const editError = ref('')
const editFields = ref<Record<string, string>>({})
const edit = reactive({
  asin: '',
  title: '',
  marketplaces: [] as MarketplaceCode[],
  /** 'ALL' = default cost for every marketplace (sent as null) */
  marketplace: 'ALL' as MarketplaceCode | 'ALL',
  unitCost: null as number | null,
  effectiveFrom: new Date().toISOString().slice(0, 10),
  supplierCost: null as number | null,
  notes: '',
  reference: '',
  reason: '',
})
const editCurrency = computed(() =>
  edit.marketplace === 'ALL' ? 'USD' : currencyFor(edit.marketplace),
)
const marketplaceItems = computed(() => [
  { value: 'ALL', label: 'All marketplaces (default, USD)' },
  ...edit.marketplaces.map((m) => ({ value: m, label: `${m} only (${currencyFor(m)})` })),
])
const needsReason = computed(() => 'reason' in editFields.value)

function openEdit(row: CogsProductRow, mp: MarketplaceCode | 'ALL' = 'ALL') {
  Object.assign(edit, {
    asin: row.asin,
    title: row.title,
    marketplaces: row.marketplaces,
    marketplace: mp,
    unitCost: null,
    effectiveFrom: new Date().toISOString().slice(0, 10),
    supplierCost: null,
    notes: '',
    reference: '',
    reason: '',
  })
  editError.value = ''
  editFields.value = {}
  editOpen.value = true
}

async function save() {
  if (saving.value || edit.unitCost === null) return
  saving.value = true
  editError.value = ''
  try {
    const entry = await actions.saveCost({
      asin: edit.asin,
      marketplace: edit.marketplace === 'ALL' ? null : edit.marketplace,
      unitCost: edit.unitCost,
      currency: editCurrency.value,
      effectiveFrom: edit.effectiveFrom,
      supplierCost: edit.supplierCost,
      notes: edit.notes || null,
      reference: edit.reference || null,
      reason: edit.reason || null,
    })
    editOpen.value = false
    toast.add({
      title: `Cost saved: ${formatMoney(entry.unitCost, entry.currency as never, 2)} from ${formatDate(entry.effectiveFrom, 'MMM D, YYYY')}`,
      color: 'success',
      icon: 'i-lucide-check',
    })
    await refresh()
  } catch (e) {
    const { message, fields } = apiError(e)
    editError.value = message
    editFields.value = fields
  } finally {
    saving.value = false
  }
}

/* ── History ── */
const historyOpen = ref(false)
const history = ref<CogsHistoryResponse | null>(null)
const historyError = ref('')
async function openHistory(asin: string) {
  history.value = null
  historyError.value = ''
  historyOpen.value = true
  try {
    history.value = await actions.costHistory(asin)
  } catch (e) {
    historyError.value = apiError(e).message
  }
}

/** "8 → 9.25" for cost audit events */
function costChange(a: {
  before: Record<string, unknown> | null
  after: Record<string, unknown> | null
}) {
  return a.before && a.after ? ` (${a.before.unitCost} → ${a.after.unitCost})` : ''
}

const money = (v: number | null, c: string | null) =>
  v === null ? '—' : formatMoney(v, (c ?? 'USD') as never, 2)
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader
      title="Product COGS"
      :subtitle="`${ui.activeClient.name} · unit costs that apply today, ${filters.marketplace === 'ALL' ? 'all marketplaces' : filters.marketplace}`"
    />

    <UAlert
      color="neutral"
      variant="subtle"
      icon="i-lucide-info"
      title="How costs apply"
      description="A cost applies from its effective date until the next one; earlier reports keep the earlier cost. A marketplace-specific cost (in that marketplace's currency) wins over the default USD cost. Products without a cost are listed in Profit as missing COGS, never estimated."
    />

    <div class="flex flex-wrap items-center gap-2">
      <UInput
        v-model="search"
        icon="i-lucide-search"
        placeholder="Search title, ASIN, SKU or product id"
        size="sm"
        class="w-72"
        aria-label="Search products"
      />
      <USelect
        v-model="status"
        :items="STATUS_ITEMS"
        value-key="value"
        size="sm"
        class="w-56"
        aria-label="Cost status"
      />
      <span class="ms-auto text-sm text-muted num">{{ plural(data?.total ?? 0, 'product') }}</span>
    </div>

    <SectionCard
      flush
      skeleton="table"
      :loading="pending && !data"
      :error="error"
      :empty="!data?.items.length"
      empty-icon="i-lucide-coins"
      empty-title="No products match"
      empty-description="Try another search or status."
      @retry="refresh()"
    >
      <div class="overflow-x-auto">
        <table class="w-full text-sm">
          <thead class="bg-elevated/50 text-left text-xs uppercase text-muted">
            <tr>
              <th class="px-4 py-2 font-medium min-w-64">Product</th>
              <th class="px-4 py-2 font-medium">Status</th>
              <th class="px-4 py-2 font-medium">Unit cost today</th>
              <th class="px-4 py-2 font-medium">Last change</th>
              <th class="px-4 py-2 font-medium"><span class="sr-only">Actions</span></th>
            </tr>
          </thead>
          <tbody class="divide-y divide-default">
            <tr v-for="r in data?.items ?? []" :key="r.asin" class="align-top">
              <td class="px-4 py-3">
                <p class="text-highlighted line-clamp-2">{{ r.title }}</p>
                <p class="text-xs text-muted num">
                  {{ r.asin }}<template v-if="r.sku"> · {{ r.sku }}</template>
                </p>
              </td>
              <td class="px-4 py-3">
                <UBadge
                  size="sm"
                  variant="subtle"
                  :color="STATUS_CHIP[r.status].color"
                  :label="STATUS_CHIP[r.status].label"
                />
                <p v-if="r.scheduled" class="mt-1 text-xs text-muted">{{ r.scheduled }} upcoming</p>
              </td>
              <td class="px-4 py-3">
                <ul class="flex flex-col gap-0.5">
                  <li
                    v-for="c in r.costs"
                    :key="c.marketplace"
                    class="flex items-center gap-2 whitespace-nowrap"
                  >
                    <MarketplaceFlag :code="c.marketplace" />
                    <span
                      class="num"
                      :class="c.unitCost === null ? 'text-error' : 'text-default'"
                      >{{ money(c.unitCost, c.currency) }}</span
                    >
                    <span v-if="c.effectiveFrom" class="text-xs text-dimmed">
                      {{ sinceLabel(c.effectiveFrom)
                      }}{{ c.appliesFrom === 'default' ? ' · default' : '' }}
                    </span>
                  </li>
                </ul>
              </td>
              <td class="px-4 py-3 text-xs text-muted whitespace-nowrap">
                <template v-if="r.lastUpdatedAt"
                  >{{ formatDate(r.lastUpdatedAt, 'MMM D, YYYY') }}<br />{{
                    r.lastUpdatedBy
                  }}</template
                >
                <template v-else>—</template>
              </td>
              <td class="px-4 py-3 text-right whitespace-nowrap">
                <UButton
                  size="xs"
                  color="neutral"
                  variant="ghost"
                  icon="i-lucide-history"
                  :aria-label="`Cost history for ${r.title}`"
                  @click="openHistory(r.asin)"
                />
                <UButton
                  v-if="canEdit"
                  size="xs"
                  color="neutral"
                  variant="outline"
                  icon="i-lucide-pencil"
                  label="Set cost"
                  @click="openEdit(r, filters.marketplace as MarketplaceCode | 'ALL')"
                />
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <template v-if="(data?.total ?? 0) > 50" #footer>
        <UPagination v-model:page="page" :total="data!.total" :items-per-page="50" />
      </template>
    </SectionCard>

    <UModal v-model:open="editOpen" title="Set unit cost" :description="edit.title">
      <template #body>
        <form id="cost-form" class="grid gap-4 sm:grid-cols-2" @submit.prevent="save">
          <UAlert
            v-if="editError"
            class="sm:col-span-2"
            color="error"
            variant="subtle"
            :title="editError"
          />
          <UFormField label="Applies to" class="sm:col-span-2" :error="editFields.marketplace">
            <USelect
              v-model="edit.marketplace"
              :items="marketplaceItems"
              value-key="value"
              class="w-full"
            />
          </UFormField>
          <UFormField
            :label="`Unit cost (${editCurrency})`"
            required
            :error="editFields.unitCost || editFields.currency"
          >
            <UInputNumber
              v-model="edit.unitCost"
              :min="0"
              :step="0.01"
              :format-options="{ minimumFractionDigits: 2, maximumFractionDigits: 4 }"
              class="w-full"
            />
          </UFormField>
          <UFormField
            label="Effective from"
            required
            :error="editFields.effectiveFrom"
            description="Reports from this date use the new cost"
          >
            <UInput v-model="edit.effectiveFrom" type="date" class="w-full" />
          </UFormField>
          <UFormField label="Supplier cost (optional)">
            <UInputNumber v-model="edit.supplierCost" :min="0" :step="0.01" class="w-full" />
          </UFormField>
          <UFormField label="Reference (optional)" description="PO or invoice number">
            <UInput v-model="edit.reference" maxlength="120" class="w-full" />
          </UFormField>
          <UFormField label="Notes (optional)" class="sm:col-span-2">
            <UTextarea v-model="edit.notes" :rows="2" maxlength="2000" class="w-full" />
          </UFormField>
          <UFormField
            v-if="needsReason"
            label="Reason for the correction"
            required
            class="sm:col-span-2"
            :error="editFields.reason"
          >
            <UInput v-model="edit.reason" maxlength="500" class="w-full" autofocus />
          </UFormField>
        </form>
      </template>
      <template #footer>
        <div class="flex w-full justify-end gap-2">
          <UButton color="neutral" variant="ghost" label="Cancel" @click="editOpen = false" />
          <UButton
            type="submit"
            form="cost-form"
            icon="i-lucide-check"
            :label="needsReason ? 'Save correction' : 'Save cost'"
            :loading="saving"
            :disabled="edit.unitCost === null || !edit.effectiveFrom"
          />
        </div>
      </template>
    </UModal>

    <USlideover
      v-model:open="historyOpen"
      :title="history ? `Cost history · ${history.asin}` : 'Cost history'"
      side="right"
      :ui="{ content: 'max-w-lg' }"
    >
      <template #body>
        <UAlert v-if="historyError" color="error" variant="subtle" :title="historyError" />
        <div v-else-if="!history" class="text-sm text-muted">Loading…</div>
        <div v-else class="flex flex-col gap-6">
          <p class="text-sm text-muted">{{ history.title }}</p>
          <p v-if="!history.entries.length" class="text-sm text-muted">
            No cost has been recorded for this product.
          </p>
          <ol class="flex flex-col gap-3">
            <li
              v-for="e in history.entries"
              :key="e.id"
              class="rounded-md border border-default p-3"
              :class="e.active ? '' : 'opacity-60'"
            >
              <div class="flex items-center gap-2">
                <span class="font-medium num">{{ money(e.unitCost, e.currency) }}</span>
                <span class="text-sm text-muted"
                  >{{ e.marketplace ?? 'All marketplaces' }} ·
                  {{ sinceLabel(e.effectiveFrom, 'from') }}</span
                >
                <UBadge
                  v-if="!e.active"
                  size="sm"
                  color="neutral"
                  variant="outline"
                  label="Superseded"
                  class="ms-auto"
                />
                <UBadge
                  v-else
                  size="sm"
                  :color="e.source === 'import' ? 'info' : 'neutral'"
                  variant="subtle"
                  :label="e.source === 'import' ? `Import #${e.importBatchId}` : 'Manual'"
                  class="ms-auto"
                />
              </div>
              <p class="mt-1 text-xs text-muted">
                {{ e.createdBy }} · {{ formatDate(e.createdAt, 'MMM D, YYYY HH:mm') }}
              </p>
              <p v-if="e.changeReason" class="mt-1 text-xs">Reason: {{ e.changeReason }}</p>
              <p v-if="e.notes" class="mt-1 text-xs text-muted">{{ e.notes }}</p>
            </li>
          </ol>
          <div v-if="history.audit.length">
            <h3 class="mb-2 text-sm font-semibold text-highlighted">Audit trail</h3>
            <ul class="flex flex-col gap-1 text-xs text-muted">
              <li v-for="a in history.audit" :key="a.id">
                {{ formatDate(a.at, 'MMM D, YYYY HH:mm') }} · {{ a.actor }} · {{ a.event
                }}{{ costChange(a) }}
              </li>
            </ul>
          </div>
        </div>
      </template>
    </USlideover>
  </div>
</template>
