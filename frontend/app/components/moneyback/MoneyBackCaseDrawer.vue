<script setup lang="ts">
/**
 * One claim: what Sellerboard reported, how the product was matched, and the case tracking the
 * team keeps (status, Seller Support case ID, amount reimbursed, comments).
 */
import type {
  MoneyBackCaseStatus,
  MoneyBackDisposition,
  MoneyBackItem,
  MoneyBackType,
} from '~/types/api'

const props = defineProps<{ type: MoneyBackType; item: MoneyBackItem | null }>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ saved: [item: MoneyBackItem] }>()

const canEdit = useCan('feeder.import')
const actions = useMoneyBackActions()
const toast = useToast()

const form = reactive({
  caseStatus: 'new' as MoneyBackCaseStatus,
  caseId: '',
  reimbursedAmount: null as number | null,
  comments: '',
  productAsin: '',
  disposition: 'none' as MoneyBackDisposition | 'none',
})
const saving = ref(false)
const error = ref('')
const fields = ref<Record<string, string>>({})

watch(
  () => [open.value, props.item?.id],
  () => {
    const i = props.item
    if (!open.value || !i) return
    Object.assign(form, {
      caseStatus: i.caseStatus,
      caseId: i.caseId ?? '',
      reimbursedAmount: i.reimbursedAmount,
      comments: i.comments ?? '',
      productAsin: i.product.asin ?? '',
      disposition: i.disposition ?? 'none',
    })
    error.value = ''
    fields.value = {}
  },
  { immediate: true },
)

const STATUS_ITEMS = computed(() =>
  caseStatusesFor(props.type, props.item?.caseStatus).map((s) => ({
    value: s,
    label: CASE_STATUS[s].label,
    icon: CASE_STATUS[s].icon,
  })),
)
const DISPOSITION_ITEMS = [
  { value: 'none', label: 'Not set' },
  ...DISPOSITION_ORDER.map((d) => ({ value: d, label: DISPOSITION[d].label })),
]
const showAmount = computed(() =>
  ['reimbursed', 'partially_reimbursed', 'quantity_reimbursed'].includes(form.caseStatus),
)
const claimValue = computed(() => props.item?.estimatedAmount ?? props.item?.refundedAmount ?? null)

async function save() {
  const i = props.item
  if (!i || saving.value) return
  saving.value = true
  error.value = ''
  fields.value = {}
  try {
    const patch: Record<string, unknown> = {
      caseStatus: form.caseStatus,
      caseId: form.caseId || null,
      disposition: form.disposition === 'none' ? null : form.disposition,
      reimbursedAmount: showAmount.value ? form.reimbursedAmount : null,
      comments: form.comments || null,
    }
    const asin = form.productAsin.trim().toUpperCase()
    // Only a changed ASIN re-maps the product (it must exist in the catalog)
    if (asin && asin !== (i.product.asin ?? '')) patch.productAsin = asin
    const saved = await actions.updateItem(i.id, patch)
    toast.add({ title: 'Case saved', color: 'success', icon: 'i-lucide-check' })
    emit('saved', saved)
    open.value = false
  } catch (e) {
    const { message, fields: f } = apiError(e)
    error.value = message
    fields.value = f
  } finally {
    saving.value = false
  }
}

/** Ready-to-paste text for the Seller Support case */
const template = computed(() => {
  const i = props.item
  if (!i) return ''
  const p = i.product
  if (props.type === 'returns') {
    return [
      'Hello Seller Support,',
      '',
      `The customer was refunded for the order below, but the item was not returned to the fulfillment center within the return window and I have not been reimbursed. Please investigate and reimburse.`,
      '',
      `Order ID: ${i.orderId ?? ''}`,
      `ASIN: ${p.asin ?? ''}${p.sku ? `  SKU: ${p.sku}` : ''}`,
      `Refund date: ${i.refundDate ? formatDate(i.refundDate, 'MMM D, YYYY') : ''}`,
      `Units refunded: ${i.unitsToReturn ?? ''}   Units returned: ${i.unitsReceived ?? 0}`,
      `Amount refunded to buyer: ${formatMoney(i.refundedAmount, 'USD', 2)}`,
      '',
      'Thank you.',
    ].join('\n')
  }
  const ev = i.events
    .filter((e) => e.type === 'lost' || e.type === 'damaged')
    .map(
      (e) =>
        `- ${formatDate(e.date, 'MMM D, YYYY')} · ${e.type} · ${e.units} unit(s) · transaction ${e.transactionId}`,
    )
  return [
    'Hello Seller Support,',
    '',
    'The units below were lost or damaged in the FBA warehouse and have neither been found nor reimbursed. Please investigate and reimburse.',
    '',
    `ASIN: ${p.asin ?? ''}${p.sku ? `  SKU: ${p.sku}` : ''}`,
    `Units missing: ${i.units?.missing ?? ''}`,
    'Transactions:',
    ...ev,
    '',
    'Thank you.',
  ].join('\n')
})

async function copyTemplate() {
  await navigator.clipboard.writeText(template.value)
  toast.add({ title: 'Case text copied', icon: 'i-lucide-clipboard-check', color: 'success' })
}

const EVENT_COLOR = {
  lost: 'error',
  damaged: 'warning',
  found: 'success',
  reimbursed: 'info',
} as const
const MATCH_LABEL = {
  asin: 'Matched by ASIN',
  sku: 'Matched by SKU',
  title: 'Matched by title',
  manual: 'Mapped by hand',
  none: 'Not in catalog',
} as const
</script>

<template>
  <USlideover
    v-model:open="open"
    side="right"
    :title="type === 'returns' ? `Return claim · ${item?.orderId ?? ''}` : 'Lost & damaged claim'"
    :ui="{ content: 'max-w-xl' }"
  >
    <template #body>
      <div v-if="item" class="flex flex-col gap-6">
        <!-- Product -->
        <div class="flex gap-3">
          <ProductImage
            :src="item.product.image"
            category="other"
            :title="item.product.name"
            size="sm"
          />
          <div class="min-w-0 flex-1">
            <p class="text-sm font-medium text-highlighted line-clamp-2">
              {{ item.product.catalogTitle ?? item.product.name }}
            </p>
            <p class="text-xs text-muted num">
              {{ item.product.asin ?? 'No ASIN'
              }}<template v-if="item.product.sku"> · {{ item.product.sku }}</template>
            </p>
            <UBadge
              class="mt-1"
              size="sm"
              variant="subtle"
              :color="item.product.match === 'none' ? 'warning' : 'success'"
              :label="MATCH_LABEL[item.product.match]"
            />
          </div>
        </div>
        <p
          v-if="item.product.catalogTitle && item.product.catalogTitle !== item.product.name"
          class="-mt-4 text-xs text-dimmed"
        >
          Sellerboard name: {{ item.product.name }}
        </p>

        <!-- Report figures -->
        <div>
          <h3 class="mb-2 text-xs font-semibold uppercase text-muted">Sellerboard report</h3>
          <dl v-if="type === 'returns'" class="grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
            <dt class="text-muted">Order date</dt>
            <dd class="num">{{ item.orderDate ? formatDate(item.orderDate) : '—' }}</dd>
            <dt class="text-muted">Refund date</dt>
            <dd class="num">{{ item.refundDate ? formatDate(item.refundDate) : '—' }}</dd>
            <dt class="text-muted">Days since claim</dt>
            <dd class="num">{{ item.daysSinceClaim ?? '—' }}</dd>
            <dt class="text-muted">Units sold / to return / received</dt>
            <dd class="num">
              {{ item.unitsSold ?? '—' }} / {{ item.unitsToReturn ?? '—' }} /
              {{ item.unitsReceived ?? '—' }}
            </dd>
            <dt class="text-muted">Order sum / refunded</dt>
            <dd class="num">
              {{ formatMoney(item.saleAmount, 'USD', 2) }} /
              {{ formatMoney(item.refundedAmount, 'USD', 2) }}
            </dd>
            <dt class="text-muted">Reimbursed (cash / inventory)</dt>
            <dd class="num">
              {{ formatMoney(item.reimbursedCash, 'USD', 2) }} /
              {{ formatMoney(item.reimbursedInventory, 'USD', 2) }}
            </dd>
            <dt class="text-muted">Estimated Amazon debt</dt>
            <dd class="num font-medium">{{ formatMoney(item.estimatedAmount, 'USD', 2) }}</dd>
            <dt class="text-muted">Report status</dt>
            <dd>{{ item.reportStatus ?? '—' }}</dd>
          </dl>
          <template v-else>
            <div class="grid grid-cols-5 gap-2 text-center">
              <div
                v-for="k in ['lost', 'damaged', 'found', 'reimbursed', 'missing'] as const"
                :key="k"
                class="rounded-md bg-elevated/60 p-2"
              >
                <p class="text-[11px] capitalize text-muted">{{ k }}</p>
                <p class="font-semibold num">{{ item.units?.[k] ?? 0 }}</p>
              </div>
            </div>
            <p class="mt-2 text-sm">
              Estimated reimbursement
              <span class="font-semibold num">{{
                formatMoney(item.estimatedAmount, 'USD', 2)
              }}</span>
              <span class="text-muted"> · {{ item.reportStatus ?? '—' }}</span>
            </p>
            <ol
              v-if="item.events.length"
              class="mt-3 flex flex-col divide-y divide-default rounded-md border border-default text-xs"
            >
              <li
                v-for="e in item.events"
                :key="e.transactionId + e.date"
                class="flex items-center gap-2 px-3 py-1.5"
              >
                <span class="num w-24 text-muted">{{ formatDate(e.date) }}</span>
                <UBadge
                  size="sm"
                  variant="subtle"
                  :color="e.type ? EVENT_COLOR[e.type] : 'neutral'"
                  :label="e.type ?? '—'"
                  class="capitalize"
                />
                <span class="num">{{ e.units }} unit{{ e.units === 1 ? '' : 's' }}</span>
                <span class="ms-auto num text-dimmed">{{ e.transactionId }}</span>
              </li>
            </ol>
          </template>
          <UAlert
            v-if="!item.inLatestReport"
            class="mt-3"
            color="warning"
            variant="subtle"
            icon="i-lucide-clock-alert"
            title="No longer in the latest Sellerboard report"
            description="The claim window has likely passed or Amazon settled it. Check before filing."
          />
        </div>

        <!-- Case -->
        <form id="mb-case" class="flex flex-col gap-4" @submit.prevent="save">
          <h3 class="text-xs font-semibold uppercase text-muted">Case tracking</h3>
          <UAlert v-if="error" color="error" variant="subtle" :title="error" />
          <div class="grid gap-4 sm:grid-cols-2">
            <UFormField label="Reimbursement status" :error="fields.caseStatus">
              <USelect
                v-model="form.caseStatus"
                :items="STATUS_ITEMS"
                value-key="value"
                class="w-full"
                :disabled="!canEdit"
              />
            </UFormField>
            <UFormField label="Seller Support case ID" :error="fields.caseId">
              <UInput
                v-model="form.caseId"
                maxlength="60"
                class="w-full"
                placeholder="e.g. 21455012345"
                :disabled="!canEdit"
              />
            </UFormField>
            <UFormField label="Status (disposition)" :error="fields.disposition">
              <USelect
                v-model="form.disposition"
                :items="DISPOSITION_ITEMS"
                value-key="value"
                class="w-full"
                :disabled="!canEdit"
              />
            </UFormField>
            <UFormField
              v-if="showAmount"
              label="Amount reimbursed (USD)"
              :error="fields.reimbursedAmount"
              :description="
                claimValue !== null ? `Claimed ${formatMoney(claimValue, 'USD', 2)}` : undefined
              "
            >
              <UInputNumber
                v-model="form.reimbursedAmount"
                :min="0"
                :step="0.01"
                class="w-full"
                :disabled="!canEdit"
              />
            </UFormField>
            <UFormField
              label="Product ASIN"
              :error="fields.productAsin"
              description="Change only if the product is matched wrongly"
            >
              <UInput
                v-model="form.productAsin"
                maxlength="10"
                class="w-full num"
                :disabled="!canEdit"
              />
            </UFormField>
          </div>
          <UFormField label="Comments" :error="fields.comments">
            <UTextarea
              v-model="form.comments"
              :rows="3"
              maxlength="2000"
              class="w-full"
              :disabled="!canEdit"
              placeholder="Disposition, resubmission notes, seller-initiated refund…"
            />
          </UFormField>
          <p v-if="item.caseUpdatedAt" class="text-xs text-dimmed">
            Last updated {{ formatDate(item.caseUpdatedAt, 'MMM D, YYYY HH:mm')
            }}<template v-if="item.caseUpdatedBy"> by {{ item.caseUpdatedBy }}</template>
          </p>
        </form>

        <div class="rounded-lg border border-default p-3">
          <div class="flex items-center gap-2">
            <UIcon name="i-lucide-message-square-text" class="size-4 text-muted" />
            <p class="text-sm font-medium">Seller Support case text</p>
            <UButton
              class="ms-auto"
              size="xs"
              color="neutral"
              variant="outline"
              icon="i-lucide-copy"
              label="Copy"
              @click="copyTemplate"
            />
          </div>
          <p class="mt-1 text-xs text-muted">
            {{
              type === 'returns'
                ? 'Fulfillment by Amazon › Orders › Request Order Reimbursement'
                : 'Fulfillment by Amazon › Inventory Damaged or Lost in Warehouse'
            }}
          </p>
          <pre
            class="mt-2 max-h-40 overflow-auto whitespace-pre-wrap rounded bg-elevated/60 p-2 text-xs"
            >{{ template }}</pre>
        </div>
      </div>
    </template>
    <template #footer>
      <div class="flex w-full justify-end gap-2">
        <UButton color="neutral" variant="ghost" label="Close" @click="open = false" />
        <UButton
          v-if="canEdit"
          type="submit"
          form="mb-case"
          icon="i-lucide-check"
          label="Save case"
          :loading="saving"
        />
      </div>
    </template>
  </USlideover>
</template>
