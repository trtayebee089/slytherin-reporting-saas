<script setup lang="ts">
/**
 * Two-step import of a Sellerboard Money Back export: check the file (dry run: rows, product
 * matching, new / updated / dropped claims), then import. Case tracking is never overwritten.
 */
import type { MoneyBackImportResult, MoneyBackType } from '~/types/api'

const props = defineProps<{ type: MoneyBackType }>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ imported: [result: MoneyBackImportResult] }>()

const actions = useMoneyBackActions()
const toast = useToast()

const file = ref<File | null>(null)
const check = ref<MoneyBackImportResult | null>(null)
const busy = ref(false)
const error = ref('')
const inputKey = ref(0)

const label = computed(() => (props.type === 'returns' ? 'Returns' : 'Lost & Damaged'))
const sellerboardName = computed(() =>
  props.type === 'returns' ? 'Money Back › Returns' : 'Money Back › Lost & Damaged',
)

watch(open, (v) => {
  if (v) reset()
})

function reset() {
  file.value = null
  check.value = null
  error.value = ''
  inputKey.value++
}

async function onFile(e: Event) {
  const f = (e.target as HTMLInputElement).files?.[0] ?? null
  file.value = f
  check.value = null
  error.value = ''
  if (f) await run(true)
}

async function run(dryRun: boolean) {
  if (!file.value || busy.value) return
  busy.value = true
  error.value = ''
  try {
    const res = await actions.importReport(props.type, file.value, dryRun)
    if (dryRun) {
      check.value = res
    } else {
      toast.add({
        title: `${label.value} report imported`,
        description: `${plural(res.new, 'new claim')}, ${plural(res.updated, 'claim')} refreshed${res.dropped ? `, ${res.dropped} no longer in the report` : ''}.`,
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

const matchedTotal = computed(() =>
  check.value ? check.value.matched.asin + check.value.matched.sku + check.value.matched.title : 0,
)
</script>

<template>
  <UModal
    v-model:open="open"
    :title="`Import ${label} report`"
    :description="`Sellerboard › ${sellerboardName} › Download (Excel or CSV)`"
    :ui="{ content: 'sm:max-w-2xl' }"
  >
    <template #body>
      <div class="flex flex-col gap-4">
        <UFormField
          label="Sellerboard export"
          description="Upload the file exactly as downloaded. Re-importing is safe: report figures refresh, your case status, case IDs, amounts and comments are kept."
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
          <UAlert
            v-if="check.sameFileAsImport"
            color="neutral"
            variant="subtle"
            icon="i-lucide-copy"
            :title="`This exact file was already imported (import #${check.sameFileAsImport}). Importing again changes nothing.`"
          />
          <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div class="rounded-lg border border-default p-3">
              <p class="text-xs text-muted">Claims in file</p>
              <p class="text-lg font-semibold num">{{ formatNumber(check.items) }}</p>
              <p class="text-xs text-dimmed num">{{ plural(check.rows, 'row') }}</p>
            </div>
            <div class="rounded-lg border border-default p-3">
              <p class="text-xs text-muted">Report estimate</p>
              <p class="text-lg font-semibold num">
                {{ formatMoney(check.reportTotal, 'USD', 2) }}
              </p>
            </div>
            <div class="rounded-lg border border-default p-3">
              <p class="text-xs text-muted">New / refreshed</p>
              <p class="text-lg font-semibold num">{{ check.new }} / {{ check.updated }}</p>
              <p v-if="check.dropped" class="text-xs text-warning num">
                {{ check.dropped }} dropped from report
              </p>
            </div>
            <div class="rounded-lg border border-default p-3">
              <p class="text-xs text-muted">Matched to catalog</p>
              <p
                class="text-lg font-semibold num"
                :class="check.unmatchedRows ? 'text-warning' : 'text-success'"
              >
                {{ formatPercent(check.items ? matchedTotal / check.items : 0, 0) }}
              </p>
              <p class="text-xs text-dimmed num">
                {{ check.matched.asin }} by ASIN<template v-if="check.matched.sku">
                  · {{ check.matched.sku }} SKU</template
                ><template v-if="check.matched.title"> · {{ check.matched.title }} title</template>
              </p>
            </div>
          </div>

          <div
            v-if="check.unmatched.length"
            class="rounded-lg border border-warning/40 bg-warning/5 p-3"
          >
            <p class="text-sm font-medium text-highlighted">
              {{ plural(check.unmatchedRows, 'row') }} could not be matched to a catalog product
            </p>
            <p class="mt-0.5 text-xs text-muted">
              They are still imported with the ASIN from the file and can be mapped by hand later.
              Nothing is attached to a product by guesswork.
            </p>
            <ul class="mt-2 flex max-h-40 flex-col gap-1.5 overflow-y-auto text-xs">
              <li v-for="u in check.unmatched" :key="(u.asin ?? '') + u.name" class="flex gap-2">
                <span class="num shrink-0 text-muted">{{ u.asin ?? '—' }}</span>
                <span class="min-w-0 flex-1 truncate">{{ u.name }}</span>
                <span class="shrink-0 text-dimmed"
                  >{{ u.reason }} · {{ plural(u.rows, 'row') }}</span
                >
              </li>
            </ul>
          </div>
        </template>
      </div>
    </template>
    <template #footer>
      <div class="flex w-full justify-end gap-2">
        <UButton color="neutral" variant="ghost" label="Cancel" @click="open = false" />
        <UButton
          icon="i-lucide-upload"
          :label="check ? `Import ${plural(check.items, 'claim')}` : 'Import'"
          :loading="busy && !!check"
          :disabled="!check"
          @click="run(false)"
        />
      </div>
    </template>
  </UModal>
</template>
