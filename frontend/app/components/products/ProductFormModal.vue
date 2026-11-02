<script setup lang="ts">
import type { CatalogProduct, MarketplaceCode, SaveProductRequest } from '~/types/api'
import { MARKETPLACES } from '~/config/app'

/** Add a product (no `asin` prop) or edit one (`asin` given) in the manual catalog */
const props = defineProps<{ asin?: string | null }>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ saved: [product: CatalogProduct] }>()

const toast = useToast()
const ui = useUiStore()
const { getProduct, addProduct, updateProduct } = useCatalogActions()

const editing = computed(() => !!props.asin)
const clientMarkets = computed(() =>
  MARKETPLACES.filter((m) => ui.activeClient.marketplaces.includes(m.code)),
)

const blank = () => ({
  asin: '',
  title: '',
  sku: '',
  parentAsin: '',
  parentTitle: '',
  brand: '',
  category: '',
  imageUrl: '',
  launchDate: '',
  listed: {} as Partial<Record<MarketplaceCode, boolean>>,
  prices: {} as Partial<Record<MarketplaceCode, string>>,
})
const form = reactive(blank())
const loading = ref(false)
const saving = ref(false)
const errors = ref<Record<string, string>>({})
const loadError = ref('')
/** Listings already stored: they can be re-priced but not removed */
const existing = ref<MarketplaceCode[]>([])

watch(open, async (o) => {
  if (!o) return
  Object.assign(form, blank())
  errors.value = {}
  loadError.value = ''
  existing.value = []
  if (!props.asin) {
    // New products are listed in every marketplace of the client by default
    for (const m of clientMarkets.value) form.listed[m.code] = true
    return
  }
  loading.value = true
  try {
    const p = await getProduct(props.asin)
    Object.assign(form, {
      asin: p.asin,
      title: p.title,
      sku: p.sku ?? '',
      parentAsin: p.parentAsin ?? '',
      brand: p.brand ?? '',
      category: p.category === 'other' ? '' : p.category,
      imageUrl: p.imageUrl ?? '',
      launchDate: p.launchDate ?? '',
    })
    for (const [mp, price] of Object.entries(p.listings) as [MarketplaceCode, number | null][]) {
      form.listed[mp] = true
      form.prices[mp] = price === null ? '' : String(price)
      existing.value.push(mp)
    }
  } catch (e) {
    loadError.value = apiError(e).message
  } finally {
    loading.value = false
  }
})

const listedCodes = computed(() => clientMarkets.value.filter((m) => form.listed[m.code]))
const canSave = computed(
  () =>
    form.title.trim().length >= 2 &&
    listedCodes.value.length > 0 &&
    (editing.value || /^[A-Za-z0-9]{10}$/.test(form.asin.trim())),
)

async function save() {
  if (!canSave.value) return
  saving.value = true
  errors.value = {}
  const listings = Object.fromEntries(
    listedCodes.value.map((m) => {
      const raw = form.prices[m.code]?.trim()
      return [m.code, raw ? Number(raw) : null]
    }),
  )
  const body: SaveProductRequest = {
    title: form.title,
    sku: form.sku || null,
    parentAsin: form.parentAsin || null,
    brand: form.brand || null,
    category: form.category || null,
    imageUrl: form.imageUrl || null,
    launchDate: form.launchDate || null,
    listings,
  }
  try {
    const saved = editing.value
      ? await updateProduct(props.asin!, body)
      : await addProduct({ ...body, asin: form.asin, parentTitle: form.parentTitle || null })
    toast.add({
      title: editing.value ? `${saved.asin} updated` : `${saved.asin} added`,
      description: saved.title,
      color: 'success',
      icon: 'i-lucide-package-check',
    })
    open.value = false
    emit('saved', saved)
  } catch (e) {
    const { message, fields } = apiError(e)
    errors.value = fields
    if (!Object.keys(fields).length)
      toast.add({ title: 'Product not saved', description: message, color: 'error' })
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <UModal
    v-model:open="open"
    :title="editing ? `Edit ${asin}` : 'Add product'"
    :description="
      editing
        ? 'Changes apply to this client only. Listings can be added or re-priced, not removed.'
        : 'Adds the product to this client\'s catalog. To add many at once, import a catalog file.'
    "
    :ui="{ content: 'sm:max-w-2xl' }"
  >
    <template #body>
      <UAlert
        v-if="loadError"
        color="error"
        variant="subtle"
        icon="i-lucide-circle-alert"
        :title="loadError"
      />
      <div v-else-if="loading" class="flex flex-col gap-3">
        <USkeleton v-for="i in 5" :key="i" class="h-9 w-full" />
      </div>
      <form
        v-else
        id="product-form"
        class="grid grid-cols-1 sm:grid-cols-2 gap-4"
        @submit.prevent="save"
      >
        <UFormField v-if="!editing" label="ASIN" required :error="errors.asin">
          <UInput
            v-model="form.asin"
            placeholder="B0XXXXXXXX"
            maxlength="10"
            class="w-full font-mono"
          />
        </UFormField>
        <UFormField label="SKU" :error="errors.sku">
          <UInput v-model="form.sku" class="w-full" />
        </UFormField>
        <UFormField label="Title" required :error="errors.title" class="sm:col-span-2">
          <UInput v-model="form.title" class="w-full" />
        </UFormField>
        <UFormField label="Parent ASIN" hint="Optional" :error="errors.parentAsin">
          <UInput
            v-model="form.parentAsin"
            placeholder="B0XXXXXXXX"
            maxlength="10"
            class="w-full font-mono"
          />
        </UFormField>
        <UFormField
          v-if="!editing && form.parentAsin"
          label="Parent title"
          hint="If the parent is new"
          :error="errors.parentTitle"
        >
          <UInput v-model="form.parentTitle" class="w-full" />
        </UFormField>
        <UFormField label="Brand" :error="errors.brand">
          <UInput v-model="form.brand" class="w-full" />
        </UFormField>
        <UFormField label="Category" :error="errors.category">
          <UInput v-model="form.category" placeholder="e.g. resin" class="w-full" />
        </UFormField>
        <UFormField label="Launch date" :error="errors.launchDate">
          <UInput v-model="form.launchDate" type="date" class="w-full" />
        </UFormField>
        <UFormField label="Image URL" :error="errors.imageUrl" class="sm:col-span-2">
          <UInput v-model="form.imageUrl" placeholder="https://…" class="w-full" />
        </UFormField>

        <fieldset class="sm:col-span-2 flex flex-col gap-2">
          <legend class="text-sm font-medium text-default mb-1">
            Listed in <span class="text-error">*</span>
            <span class="ms-1 text-xs font-normal text-muted"
              >price in local currency, optional</span
            >
          </legend>
          <div
            v-for="m in clientMarkets"
            :key="m.code"
            class="grid grid-cols-[8rem_1fr] items-center gap-3"
          >
            <UCheckbox
              v-model="form.listed[m.code]"
              :label="`${m.code} · ${m.currency}`"
              :disabled="existing.includes(m.code)"
            />
            <UFormField :error="errors[`listings.${m.code}`]">
              <UInput
                v-model="form.prices[m.code]"
                type="number"
                min="0"
                step="0.01"
                :placeholder="form.listed[m.code] ? 'Price (unknown)' : 'Not listed'"
                :disabled="!form.listed[m.code]"
                class="w-full num"
              />
            </UFormField>
          </div>
          <p v-if="errors.listings" class="text-sm text-error">{{ errors.listings }}</p>
        </fieldset>
      </form>
    </template>
    <template #footer>
      <div class="flex w-full justify-end gap-2">
        <UButton color="neutral" variant="ghost" label="Cancel" @click="open = false" />
        <UButton
          type="submit"
          form="product-form"
          :icon="editing ? 'i-lucide-save' : 'i-lucide-plus'"
          :label="editing ? 'Save changes' : 'Add product'"
          :loading="saving"
          :disabled="!canSave || loading || !!loadError"
        />
      </div>
    </template>
  </UModal>
</template>
