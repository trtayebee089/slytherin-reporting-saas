<script setup lang="ts">
/**
 * Import the Sellerboard Dashboard export "Products, group by parent" for one marketplace and
 * period: check the file (parents, sales, active-list matches), then import. The period comes
 * from the Sellerboard file name (…_DD_MM_YYYY-DD_MM_YYYY_…) unless entered here. A newer file of
 * the same marketplace and period replaces the older one.
 */
import type { MarketplaceCode } from '~/config/app'
import type { SellerboardParentImportResult } from '~/types/api'

const open = defineModel<boolean>('open', { default: false })
const props = defineProps<{
  marketplaces: MarketplaceCode[]
  defaultMarketplace: MarketplaceCode
}>()
const emit = defineEmits<{ imported: [result: SellerboardParentImportResult] }>()

const actions = useParentReportActions()
const toast = useToast()

const file = ref<File | null>(null)
const marketplace = ref<MarketplaceCode>(props.defaultMarketplace)
const periodStart = ref('')
const periodEnd = ref('')
const check = ref<SellerboardParentImportResult | null>(null)
const busy = ref(false)
const error = ref('')
const inputKey = ref(0)

watch(open, (v) => {
  if (!v) return
  file.value = null
  check.value = null
  error.value = ''
  periodStart.value = ''
  periodEnd.value = ''
  marketplace.value = props.defaultMarketplace
  inputKey.value++
})

async function onFile(e: Event) {
  file.value = (e.target as HTMLInputElement).files?.[0] ?? null
  check.value = null
  error.value = ''
  if (file.value) await run(true)
}

async function run(dryRun: boolean) {
  if (!file.value || busy.value) return
  busy.value = true
  error.value = ''
  try {
    const res = await actions.importSellerboard(file.value, {
      marketplace: marketplace.value,
      periodStart: periodStart.value || null,
      periodEnd: periodEnd.value || null,
      dryRun,
    })
    if (dryRun) {
      check.value = res
    } else {
      toast.add({
        title: 'Sellerboard parent report imported',
        description: `${plural(res.parents, 'parent')} for ${res.marketplace}, ${formatPeriod(res.periodStart, res.periodEnd)}.`,
        color: 'success',
        icon: 'i-lucide-check',
      })
      open.value = false
      emit('imported', res)
    }
  } catch (e) {
    error.value = apiError(e).message
    check.value = null
  } finally {
    busy.value = false
  }
}

const withSales = computed(() => check.value?.items.filter((i) => i.sales || i.units) ?? [])
</script>

<template>
  <UModal
    v-model:open="open"
    title="Import Sellerboard parent report"
    description="Sellerboard › Dashboard › Products, group by parent › Export (Excel)"
    :ui="{ content: 'sm:max-w-3xl' }"
  >
    <template #body>
      <div class="flex flex-col gap-4">
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
          <UFormField label="Marketplace">
            <USelect
              v-model="marketplace"
              :items="marketplaces"
              class="w-full"
              @update:model-value="file && run(true)"
            />
          </UFormField>
          <UFormField label="Period start" hint="Optional">
            <UInput v-model="periodStart" type="date" class="w-full" @change="file && run(true)" />
          </UFormField>
          <UFormField label="Period end" hint="Optional">
            <UInput v-model="periodEnd" type="date" class="w-full" @change="file && run(true)" />
          </UFormField>
        </div>
        <UFormField
          label="Sellerboard export"
          description="Upload the file exactly as downloaded; its name carries the period. Re-importing the same marketplace and period replaces it."
        >
          <input
            :key="inputKey"
            type="file"
            accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
            class="block w-full text-sm file:me-3 file:rounded-md file:border-0 file:bg-elevated file:px-3 file:py-1.5 file:text-sm file:font-medium"
            aria-label="Report file"
            @change="onFile"
          />
        </UFormField>

        <div v-if="busy && !check" class="flex items-center gap-2 text-sm text-muted">
          <UIcon name="i-lucide-loader-circle" class="size-4 animate-spin" /> Checking the file…
        </div>
        <UAlert
          v-if="error"
          color="error"
          variant="subtle"
          icon="i-lucide-triangle-alert"
          :title="error"
        />

        <template v-if="check">
          <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div class="rounded-lg border border-default p-3">
              <p class="text-xs text-muted">Period</p>
              <p class="text-sm font-semibold num">
                {{ formatPeriod(check.periodStart, check.periodEnd) }}
              </p>
              <p class="text-xs text-dimmed">{{ check.marketplace }}</p>
            </div>
            <div class="rounded-lg border border-default p-3">
              <p class="text-xs text-muted">Parents</p>
              <p class="text-lg font-semibold num">{{ formatNumber(check.parents) }}</p>
              <p class="text-xs text-dimmed num">{{ plural(check.rows, 'row') }}</p>
            </div>
            <div class="rounded-lg border border-default p-3">
              <p class="text-xs text-muted">Sales in file</p>
              <p class="text-lg font-semibold num">{{ formatMoney(check.salesTotal, 'USD', 2) }}</p>
            </div>
            <div class="rounded-lg border border-default p-3">
              <p class="text-xs text-muted">Active parents found</p>
              <p class="text-lg font-semibold num">
                {{ check.activeMatched === null ? 'No list' : check.activeMatched }}
              </p>
              <p v-if="check.activeMissing.length" class="text-xs text-warning num">
                {{ check.activeMissing.length }} not in file
              </p>
            </div>
          </div>
          <UAlert
            v-if="check.replaces"
            color="warning"
            variant="subtle"
            icon="i-lucide-replace"
            :title="`Replaces the ${plural(check.replaces, 'parent')} already imported for ${check.marketplace}, ${formatPeriod(check.periodStart, check.periodEnd)}.`"
          />
          <ul class="flex max-h-56 flex-col gap-1 overflow-y-auto text-xs">
            <li v-for="i in withSales" :key="i.asin" class="flex gap-3">
              <span class="num shrink-0 text-muted">{{ i.asin }}</span>
              <span
                class="min-w-0 flex-1 truncate"
                :class="i.active === false ? 'text-dimmed line-through' : ''"
              >
                {{ i.title }}<span v-if="i.standalone" class="text-dimmed"> (no variations)</span>
              </span>
              <span class="shrink-0 num"
                >{{ formatNumber(i.units) }} u · {{ formatMoney(i.sales, 'USD', 2) }}</span
              >
            </li>
          </ul>
        </template>
      </div>
    </template>
    <template #footer>
      <div class="flex w-full justify-end gap-2">
        <UButton color="neutral" variant="ghost" label="Cancel" @click="open = false" />
        <UButton
          icon="i-lucide-upload"
          :label="check ? `Import ${plural(check.parents, 'parent')}` : 'Import'"
          :loading="busy && !!check"
          :disabled="!check"
          @click="run(false)"
        />
      </div>
    </template>
  </UModal>
</template>
