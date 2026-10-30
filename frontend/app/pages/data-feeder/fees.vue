<script setup lang="ts">
import type { AmazonFeeEntry, FeeHistoryResponse, SaveFeeRequest } from '~/types/api'

useHead({ title: 'Amazon Fees · Data Feeder' })

const toast = useToast()
const ui = useUiStore()
const filters = useFiltersStore()
/** Fees have no comparison: show only the selected period */
const periodLabel = computed(() => formatPeriod(filters.range.from, filters.range.to))
const canEdit = useCan('feeder.fees')
const actions = useDataFeederActions()
const { data: meta } = useDataFeederMeta()

const status = ref<'active' | 'void' | 'all'>('active')
const page = ref(1)
const { data, pending, error, refresh } = useFees(() => ({
  status: status.value,
  page: page.value,
}))

const marketItems = computed(() =>
  (meta.value?.markets ?? []).map((m) => ({ value: m.code, label: `${m.code} · ${m.currency}` })),
)
const currencyFor = (code: string) =>
  meta.value?.markets.find((m) => m.code === code)?.currency ?? 'USD'
const REF_TYPES = [
  { value: 'none', label: 'None' },
  { value: 'order', label: 'Order id' },
  { value: 'sku', label: 'SKU' },
  { value: 'asin', label: 'ASIN' },
  { value: 'settlement', label: 'Settlement id' },
  { value: 'other', label: 'Other' },
]

/* ── Form (new entry or correction) ── */
const formOpen = ref(false)
const correcting = ref<AmazonFeeEntry | null>(null)
const saving = ref(false)
const formError = ref('')
const formFields = ref<Record<string, string>>({})
const duplicateWarning = ref('')
const blank = (): SaveFeeRequest => ({
  market:
    filters.marketplace === 'ALL' ? (ui.activeClient.marketplaces[0] ?? 'US') : filters.marketplace,
  category: 'other',
  periodStart: filters.range.from,
  periodEnd: filters.range.to,
  amount: 0,
  currency: 'USD',
  referenceType: null,
  reference: '',
  notes: '',
  sourceDescription: 'Scale Insights fee screen',
  reason: '',
})
const fee = reactive<SaveFeeRequest>(blank())
/** Reference type select ('none' because select options cannot be empty) */
const refType = ref<string>('none')
watch(
  () => fee.market,
  (m) => {
    if (!correcting.value) fee.currency = currencyFor(m)
  },
)
const categoryItems = computed(() =>
  (meta.value?.feeCategories ?? [])
    .filter((c) => !c.markets || c.markets.includes(fee.market))
    .map((c) => ({
      value: c.key,
      label: c.coveredByAsinFacts ? `${c.label} (reconciliation only)` : c.label,
    })),
)
const categoryNote = computed(() =>
  meta.value?.feeCategories.find((c) => c.key === fee.category)?.coveredByAsinFacts
    ? 'This fee is already part of the per-ASIN figures from the data source. A manual entry is kept for reconciliation and is not added to Profit.'
    : undefined,
)

function openNew() {
  Object.assign(fee, blank())
  refType.value = 'none'
  fee.currency = currencyFor(fee.market)
  correcting.value = null
  formError.value = ''
  formFields.value = {}
  duplicateWarning.value = ''
  formOpen.value = true
}
function openCorrect(e: AmazonFeeEntry) {
  Object.assign(fee, {
    market: e.market,
    category: e.category,
    periodStart: e.periodStart,
    periodEnd: e.periodEnd,
    amount: e.amount,
    currency: e.currency,
    referenceType: e.referenceType,
    reference: e.reference ?? '',
    notes: e.notes ?? '',
    sourceDescription: e.sourceDescription ?? '',
    reason: '',
  })
  correcting.value = e
  refType.value = e.referenceType ?? 'none'
  formError.value = ''
  formFields.value = {}
  duplicateWarning.value = ''
  formOpen.value = true
}

async function save(confirmDuplicate = false) {
  if (saving.value) return
  saving.value = true
  formError.value = ''
  formFields.value = {}
  const body: SaveFeeRequest = {
    ...fee,
    notes: fee.notes || null,
    sourceDescription: fee.sourceDescription || null,
    referenceType:
      refType.value === 'none' ? null : (refType.value as SaveFeeRequest['referenceType']),
    reference: refType.value === 'none' ? null : fee.reference || null,
    confirmDuplicate,
  }
  try {
    const saved = correcting.value
      ? await actions.correctFee(correcting.value.entryId, body)
      : await actions.createFee(body)
    formOpen.value = false
    toast.add({
      title: correcting.value ? `Fee corrected (version ${saved.version})` : 'Fee recorded',
      description: `${saved.categoryLabel}: ${formatMoney(saved.amount, saved.currency as never, 2)}`,
      color: 'success',
      icon: 'i-lucide-check',
    })
    await refresh()
  } catch (e) {
    const status =
      (e as { statusCode?: number; status?: number }).statusCode ??
      (e as { status?: number }).status
    const { message, fields } = apiError(e)
    if (status === 409 && !confirmDuplicate) duplicateWarning.value = message
    else {
      formError.value = message
      formFields.value = fields
    }
  } finally {
    saving.value = false
  }
}

/* ── Void ── */
const voiding = ref<AmazonFeeEntry | null>(null)
const voidReason = ref('')
const voidBusy = ref(false)
async function doVoid() {
  if (!voiding.value || voidReason.value.trim().length < 3) return
  voidBusy.value = true
  try {
    await actions.voidFee(voiding.value.entryId, voidReason.value.trim())
    toast.add({
      title: 'Fee voided; the entry stays in the history',
      color: 'neutral',
      icon: 'i-lucide-ban',
    })
    voiding.value = null
    await refresh()
  } catch (e) {
    toast.add({ title: apiError(e).message, color: 'error', icon: 'i-lucide-circle-alert' })
  } finally {
    voidBusy.value = false
  }
}

/* ── History ── */
const historyOpen = ref(false)
const history = ref<FeeHistoryResponse | null>(null)
async function openHistory(e: AmazonFeeEntry) {
  history.value = null
  historyOpen.value = true
  try {
    history.value = await actions.feeHistory(e.entryId)
  } catch (err) {
    historyOpen.value = false
    toast.add({ title: apiError(err).message, color: 'error' })
  }
}

const STATUS_ITEMS = [
  { value: 'active', label: 'Active' },
  { value: 'void', label: 'Voided' },
  { value: 'all', label: 'Active and voided' },
]
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader
      title="Amazon Fees"
      :subtitle="`${ui.activeClient.name} · entries overlapping ${periodLabel}`"
    >
      <template v-if="canEdit" #actions>
        <UButton icon="i-lucide-plus" label="Record a fee" @click="openNew" />
      </template>
    </PageHeader>

    <UAlert
      color="neutral"
      variant="subtle"
      icon="i-lucide-info"
      title="For fees an export leaves out"
      description="Charges are positive, credits and reimbursements negative. Corrections create a new version and keep the old one; voided entries stay in the history. Manual fees are stored for reporting review and are not yet added to the Profit waterfall (see docs/data-feeder.md)."
    />

    <div class="flex flex-wrap items-center gap-2">
      <USelect
        v-model="status"
        :items="STATUS_ITEMS"
        value-key="value"
        size="sm"
        class="w-48"
        aria-label="Status"
      />
      <div class="ms-auto flex flex-wrap gap-3 text-sm text-muted num">
        <span v-for="t in data?.totals ?? []" :key="t.currency">
          {{ t.count }} active ·
          <span class="font-medium text-highlighted">{{
            formatMoney(t.total, t.currency as never, 2)
          }}</span>
        </span>
      </div>
    </div>

    <SectionCard
      flush
      skeleton="table"
      :loading="pending && !data"
      :error="error"
      :empty="!data?.items.length"
      empty-icon="i-lucide-receipt"
      empty-title="No fees recorded for this period"
      :empty-description="
        canEdit ? 'Record a fee the export does not include.' : 'Nothing has been recorded yet.'
      "
      @retry="refresh()"
    >
      <div class="overflow-x-auto">
        <table class="w-full text-sm">
          <thead class="bg-elevated/50 text-left text-xs uppercase text-muted">
            <tr>
              <th class="px-4 py-2 font-medium">Fee</th>
              <th class="px-4 py-2 font-medium">Period</th>
              <th class="px-4 py-2 font-medium text-right">Amount</th>
              <th class="px-4 py-2 font-medium">Reference</th>
              <th class="px-4 py-2 font-medium">Recorded</th>
              <th class="px-4 py-2"><span class="sr-only">Actions</span></th>
            </tr>
          </thead>
          <tbody class="divide-y divide-default">
            <tr
              v-for="e in data?.items ?? []"
              :key="e.id"
              class="align-top"
              :class="e.status === 'void' ? 'opacity-60' : ''"
            >
              <td class="px-4 py-3">
                <p class="text-highlighted">{{ e.categoryLabel }}</p>
                <p class="text-xs text-muted">
                  {{ e.market }} · entry #{{ e.entryId
                  }}<template v-if="e.version > 1"> · v{{ e.version }}</template>
                  <UBadge
                    v-if="e.status === 'void'"
                    size="sm"
                    color="neutral"
                    variant="outline"
                    label="Void"
                    class="ms-1"
                  />
                  <UBadge
                    v-if="e.coveredByAsinFacts"
                    size="sm"
                    color="neutral"
                    variant="subtle"
                    label="Reconciliation only"
                    class="ms-1"
                  />
                </p>
              </td>
              <td class="px-4 py-3 whitespace-nowrap">
                {{ formatPeriod(e.periodStart, e.periodEnd) }}
              </td>
              <td
                class="px-4 py-3 text-right num whitespace-nowrap"
                :class="e.amount < 0 ? 'text-success' : ''"
              >
                {{ formatMoney(e.amount, e.currency as never, 2) }}
              </td>
              <td class="px-4 py-3 text-xs text-muted">
                <template v-if="e.reference"
                  >{{ e.referenceType }}: {{ e.reference }}<br
                /></template>
                {{ e.notes }}
              </td>
              <td class="px-4 py-3 text-xs text-muted whitespace-nowrap">
                {{ e.createdBy }}<br />{{ formatDate(e.createdAt, 'MMM D, HH:mm') }}
              </td>
              <td class="px-4 py-3 text-right whitespace-nowrap">
                <UButton
                  size="xs"
                  color="neutral"
                  variant="ghost"
                  icon="i-lucide-history"
                  :aria-label="`History of entry ${e.entryId}`"
                  @click="openHistory(e)"
                />
                <template v-if="canEdit && e.status === 'active'">
                  <UButton
                    size="xs"
                    color="neutral"
                    variant="ghost"
                    icon="i-lucide-pencil"
                    label="Correct"
                    @click="openCorrect(e)"
                  />
                  <UButton
                    size="xs"
                    color="error"
                    variant="ghost"
                    icon="i-lucide-ban"
                    :aria-label="`Void entry ${e.entryId}`"
                    @click="((voiding = e), (voidReason = ''))"
                  />
                </template>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <template v-if="(data?.total ?? 0) > 50" #footer>
        <UPagination v-model:page="page" :total="data!.total" :items-per-page="50" />
      </template>
    </SectionCard>

    <UModal
      v-model:open="formOpen"
      :title="correcting ? `Correct entry #${correcting.entryId}` : 'Record an Amazon fee'"
      :description="
        correcting
          ? 'Saves a new version; the current one is kept in the history.'
          : ui.activeClient.name
      "
    >
      <template #body>
        <form id="fee-form" class="grid gap-4 sm:grid-cols-2" @submit.prevent="save(false)">
          <UAlert
            v-if="formError"
            class="sm:col-span-2"
            color="error"
            variant="subtle"
            :title="formError"
          />
          <UAlert
            v-if="duplicateWarning"
            class="sm:col-span-2"
            color="warning"
            variant="subtle"
            icon="i-lucide-triangle-alert"
            :title="duplicateWarning"
          >
            <template #actions>
              <UButton
                size="xs"
                color="warning"
                label="Record anyway"
                :loading="saving"
                @click="save(true)"
              />
            </template>
          </UAlert>
          <UFormField label="Marketplace" required :error="formFields.market">
            <USelect v-model="fee.market" :items="marketItems" value-key="value" class="w-full" />
          </UFormField>
          <UFormField
            label="Fee category"
            required
            :error="formFields.category"
            :description="categoryNote"
          >
            <USelect
              v-model="fee.category"
              :items="categoryItems"
              value-key="value"
              class="w-full"
            />
          </UFormField>
          <UFormField label="Period start" required :error="formFields.periodStart">
            <UInput v-model="fee.periodStart" type="date" class="w-full" />
          </UFormField>
          <UFormField label="Period end" required :error="formFields.periodEnd">
            <UInput v-model="fee.periodEnd" type="date" class="w-full" />
          </UFormField>
          <UFormField
            label="Amount"
            required
            :error="formFields.amount"
            description="Charge positive, credit negative"
          >
            <UInputNumber v-model="fee.amount" :step="0.01" class="w-full" />
          </UFormField>
          <UFormField label="Currency" required :error="formFields.currency">
            <USelect v-model="fee.currency" :items="meta?.currencies ?? []" class="w-full" />
          </UFormField>
          <UFormField label="Reference type">
            <USelect v-model="refType" :items="REF_TYPES" value-key="value" class="w-full" />
          </UFormField>
          <UFormField label="Reference" :error="formFields.reference">
            <UInput
              v-model="fee.reference as string"
              maxlength="120"
              class="w-full"
              :disabled="refType === 'none'"
            />
          </UFormField>
          <UFormField label="Source" class="sm:col-span-2" description="Where the number came from">
            <UInput v-model="fee.sourceDescription as string" maxlength="200" class="w-full" />
          </UFormField>
          <UFormField label="Notes" class="sm:col-span-2">
            <UTextarea v-model="fee.notes as string" :rows="2" maxlength="2000" class="w-full" />
          </UFormField>
          <UFormField
            v-if="correcting"
            label="Reason for the correction"
            required
            class="sm:col-span-2"
            :error="formFields.reason"
          >
            <UInput v-model="fee.reason" maxlength="500" class="w-full" />
          </UFormField>
        </form>
      </template>
      <template #footer>
        <div class="flex w-full justify-end gap-2">
          <UButton color="neutral" variant="ghost" label="Cancel" @click="formOpen = false" />
          <UButton
            type="submit"
            form="fee-form"
            icon="i-lucide-check"
            :label="correcting ? 'Save new version' : 'Record fee'"
            :loading="saving"
            :disabled="!fee.amount || (!!correcting && (fee.reason ?? '').length < 3)"
          />
        </div>
      </template>
    </UModal>

    <UModal
      :open="!!voiding"
      title="Void this fee?"
      description="The entry stays in the history with your reason."
      @update:open="(v: boolean) => !v && (voiding = null)"
    >
      <template #body>
        <UFormField label="Reason" required>
          <UInput v-model="voidReason" maxlength="500" class="w-full" autofocus />
        </UFormField>
      </template>
      <template #footer>
        <div class="flex w-full justify-end gap-2">
          <UButton color="neutral" variant="ghost" label="Cancel" @click="voiding = null" />
          <UButton
            color="error"
            icon="i-lucide-ban"
            label="Void fee"
            :loading="voidBusy"
            :disabled="voidReason.trim().length < 3"
            @click="doVoid"
          />
        </div>
      </template>
    </UModal>

    <USlideover
      v-model:open="historyOpen"
      :title="history ? `Entry #${history.entryId} history` : 'History'"
      side="right"
      :ui="{ content: 'max-w-lg' }"
    >
      <template #body>
        <div v-if="!history" class="text-sm text-muted">Loading…</div>
        <div v-else class="flex flex-col gap-3">
          <div
            v-for="v in history.versions"
            :key="v.id"
            class="rounded-md border border-default p-3"
            :class="v.status === 'active' ? '' : 'opacity-70'"
          >
            <div class="flex items-center gap-2">
              <span class="font-medium">v{{ v.version }}</span>
              <span class="num">{{ formatMoney(v.amount, v.currency as never, 2) }}</span>
              <span class="text-sm text-muted">{{ formatPeriod(v.periodStart, v.periodEnd) }}</span>
              <UBadge
                size="sm"
                variant="subtle"
                :color="v.status === 'active' ? 'success' : 'neutral'"
                :label="v.status"
                class="ms-auto"
              />
            </div>
            <p class="mt-1 text-xs text-muted">
              {{ v.categoryLabel }} · {{ v.createdBy }} ·
              {{ formatDate(v.createdAt, 'MMM D, YYYY HH:mm') }}
            </p>
            <p v-if="v.changeReason" class="mt-1 text-xs">Reason: {{ v.changeReason }}</p>
          </div>
          <h3 class="mt-3 text-sm font-semibold text-highlighted">Audit trail</h3>
          <ul class="flex flex-col gap-1 text-xs text-muted">
            <li v-for="a in history.audit" :key="a.id">
              {{ formatDate(a.at, 'MMM D, YYYY HH:mm') }} · {{ a.actor }} · {{ a.event }}
            </li>
          </ul>
        </div>
      </template>
    </USlideover>
  </div>
</template>
