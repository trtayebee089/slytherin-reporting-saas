<script setup lang="ts">
import type { Client, MarketplaceCode } from '~/types/api'
import { MARKETPLACES } from '~/config/app'

const props = defineProps<{ clients: Client[] }>()
const emit = defineEmits<{ changed: [] }>()

const toast = useToast()
const filters = useFiltersStore()
const { createClient, updateClient, deleteClient } = useSettingsActions()

const form = reactive({
  name: '',
  marketplaces: ['US'] as MarketplaceCode[],
  timezone: 'America/New_York',
  sellerIds: {} as Partial<Record<MarketplaceCode, string>>,
})
const saving = ref(false)
const formErrors = ref<Record<string, string>>({})

// Seller IDs only for the ticked marketplaces; blank means "not entered yet"
function sellerIdsFor(mps: MarketplaceCode[], ids: Partial<Record<MarketplaceCode, string>>) {
  return Object.fromEntries(mps.map((m) => [m, ids[m]?.trim() || null]))
}

// Inline editing on a client card: add marketplaces and set seller IDs. Marketplaces already on
// the client cannot be removed here (their imported data would be orphaned).
const editing = ref<string | null>(null)
const draft = ref<Partial<Record<MarketplaceCode, string>>>({})
const adding = ref<MarketplaceCode[]>([])
const editErrors = ref<Record<string, string>>({})
const savingIds = ref(false)

function startEdit(c: Client) {
  editing.value = c.id
  editErrors.value = {}
  adding.value = []
  draft.value = Object.fromEntries(c.marketplaces.map((m) => [m, c.sellerIds?.[m] ?? '']))
}

const editMarketplaces = (c: Client) => [...c.marketplaces, ...adding.value]

function toggleAdd(code: MarketplaceCode, on: boolean | 'indeterminate') {
  adding.value =
    on === true ? [...new Set([...adding.value, code])] : adding.value.filter((m) => m !== code)
}

async function saveIds(c: Client) {
  savingIds.value = true
  editErrors.value = {}
  const added = [...adding.value]
  try {
    await updateClient(c.id, {
      ...(added.length ? { addMarketplaces: added } : {}),
      sellerIds: sellerIdsFor(editMarketplaces(c), draft.value),
    })
    await refreshNuxtData('app-meta')
    toast.add({
      title: added.length
        ? `${added.join(', ')} added to ${c.name}`
        : `Seller IDs saved for ${c.name}`,
      color: 'success',
      icon: 'i-lucide-check',
    })
    editing.value = null
    emit('changed')
  } catch (e) {
    const { message, fields } = apiError(e)
    editErrors.value = fields
    if (!Object.keys(fields).length)
      toast.add({ title: 'Client not saved', description: message, color: 'error' })
  } finally {
    savingIds.value = false
  }
}

// Delete: the client's name must be typed back. Removes every import and report for the client.
const deletingId = ref<string | null>(null)
const deleteConfirm = ref('')
const deleteError = ref('')
const deleteBusy = ref(false)

function startDelete(c: Client) {
  editing.value = null
  deletingId.value = c.id
  deleteConfirm.value = ''
  deleteError.value = ''
}

async function confirmDelete(c: Client) {
  deleteBusy.value = true
  deleteError.value = ''
  try {
    await deleteClient(c.id, deleteConfirm.value.trim())
    // The deleted client may be the active one: move to another before the meta refresh
    if (filters.client === c.id) {
      const next = props.clients.find((x) => x.id !== c.id)
      if (next) filters.setClient(next.id)
    }
    await refreshNuxtData('app-meta')
    toast.add({ title: `${c.name} deleted`, color: 'success', icon: 'i-lucide-trash-2' })
    deletingId.value = null
    emit('changed')
  } catch (e) {
    const { message, fields } = apiError(e)
    deleteError.value = fields.confirm ?? message
  } finally {
    deleteBusy.value = false
  }
}
const TIMEZONES = [
  'America/New_York',
  'America/Los_Angeles',
  'America/Toronto',
  'Europe/London',
  'Australia/Sydney',
  'Asia/Dhaka',
  'UTC',
]

function toggleMp(code: MarketplaceCode, on: boolean | 'indeterminate') {
  form.marketplaces =
    on === true
      ? [...new Set([...form.marketplaces, code])]
      : form.marketplaces.filter((m) => m !== code)
}

async function add() {
  if (!form.name.trim() || !form.marketplaces.length) return
  saving.value = true
  formErrors.value = {}
  try {
    const client = await createClient({
      name: form.name.trim(),
      marketplaces: form.marketplaces,
      timezone: form.timezone,
      sellerIds: sellerIdsFor(form.marketplaces, form.sellerIds),
    })
    // Refresh the client switcher
    await refreshNuxtData('app-meta')
    toast.add({
      title: `${client.name} added`,
      description: 'Import their Scale Insights or Sellerboard exports in Data Feeder.',
      icon: 'i-lucide-building-2',
      color: 'success',
      actions: [{ label: 'Switch to it', onClick: () => filters.setClient(client.id) }],
    })
    Object.assign(form, { name: '', marketplaces: ['US'], sellerIds: {} })
    emit('changed')
  } catch (e) {
    const { message, fields } = apiError(e)
    formErrors.value = fields
    toast.add({ title: 'Client not added', description: message, color: 'error' })
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div class="grid grid-cols-1 xl:grid-cols-3 gap-6">
    <SectionCard
      title="Clients"
      :description="`${clients.length} brands managed`"
      class="xl:col-span-2"
    >
      <ul class="grid grid-cols-1 sm:grid-cols-2 gap-3">
        <li
          v-for="c in clients"
          :key="c.id"
          class="rounded-lg ring ring-default p-4 flex flex-col gap-2"
        >
          <div class="flex items-center justify-between gap-2">
            <p class="font-medium text-highlighted">{{ c.name }}</p>
            <UBadge
              v-if="c.id === filters.client"
              label="Active"
              color="primary"
              variant="subtle"
              size="sm"
            />
          </div>
          <p class="flex flex-wrap items-center gap-2 text-xs text-muted">
            <span v-for="m in c.marketplaces" :key="m" class="inline-flex items-center gap-1"
              ><MarketplaceFlag :code="m" />{{ m }}</span
            >
          </p>
          <p class="text-xs text-dimmed">
            {{ c.timezone }} · <span class="font-mono">{{ c.id }}</span>
          </p>
          <dl v-if="editing !== c.id" class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-xs">
            <template v-for="m in c.marketplaces" :key="m">
              <dt class="text-muted">Seller ID {{ m }}</dt>
              <dd
                :class="c.sellerIds?.[m] ? 'font-mono text-default' : 'text-dimmed italic'"
                class="truncate"
              >
                {{ c.sellerIds?.[m] || 'not set' }}
              </dd>
            </template>
          </dl>
          <form v-else class="flex flex-col gap-2" @submit.prevent="saveIds(c)">
            <UFormField
              label="Marketplaces"
              help="Tick a marketplace to add it. Existing ones can't be removed."
              :error="editErrors.addMarketplaces"
              size="sm"
            >
              <div class="grid grid-cols-2 gap-1.5">
                <UCheckbox
                  v-for="m in MARKETPLACES"
                  :key="m.code"
                  size="sm"
                  :model-value="editMarketplaces(c).includes(m.code)"
                  :disabled="c.marketplaces.includes(m.code)"
                  :label="`${m.code} · ${m.name}`"
                  @update:model-value="(v) => toggleAdd(m.code, v)"
                />
              </div>
            </UFormField>
            <UFormField
              v-for="m in editMarketplaces(c)"
              :key="m"
              :label="`Seller ID · ${m}`"
              :error="editErrors[`sellerIds.${m}`]"
              size="sm"
            >
              <UInput
                v-model="draft[m]"
                placeholder="e.g. A1B2C3D4E5F6G7"
                class="w-full font-mono"
                size="sm"
              />
            </UFormField>
            <div class="flex gap-2">
              <UButton type="submit" size="xs" label="Save" :loading="savingIds" />
              <UButton
                size="xs"
                color="neutral"
                variant="ghost"
                label="Cancel"
                @click="editing = null"
              />
            </div>
          </form>
          <div class="flex flex-wrap gap-2">
            <UButton
              v-if="editing !== c.id"
              size="xs"
              color="neutral"
              variant="outline"
              icon="i-lucide-pencil"
              label="Edit client"
              @click="startEdit(c)"
            />
            <UButton
              v-if="c.id !== filters.client"
              size="xs"
              color="neutral"
              variant="outline"
              label="Switch to client"
              @click="filters.setClient(c.id)"
            />
            <UButton
              v-if="editing !== c.id && deletingId !== c.id"
              size="xs"
              color="error"
              variant="ghost"
              icon="i-lucide-trash-2"
              label="Delete"
              @click="startDelete(c)"
            />
          </div>
          <form
            v-if="deletingId === c.id"
            class="flex flex-col gap-2 rounded-md bg-error/5 p-3 ring ring-error/30"
            @submit.prevent="confirmDelete(c)"
          >
            <p class="text-xs text-default">
              This permanently deletes <strong>{{ c.name }}</strong> with all its imports, reports,
              reviews, goals and notes. It can't be undone.
            </p>
            <UFormField :label="`Type ${c.name} to confirm`" :error="deleteError" size="sm">
              <UInput v-model="deleteConfirm" :placeholder="c.name" class="w-full" size="sm" />
            </UFormField>
            <div class="flex gap-2">
              <UButton
                type="submit"
                size="xs"
                color="error"
                label="Delete permanently"
                :loading="deleteBusy"
                :disabled="deleteConfirm.trim() !== c.name"
              />
              <UButton
                size="xs"
                color="neutral"
                variant="ghost"
                label="Cancel"
                @click="deletingId = null"
              />
            </div>
          </form>
        </li>
      </ul>
    </SectionCard>

    <SectionCard
      title="Add client"
      description="Creates the workspace; data appears once its exports are imported"
    >
      <form class="flex flex-col gap-4" @submit.prevent="add">
        <UFormField label="Brand name" required>
          <UInput v-model="form.name" placeholder="e.g. Northwind Home" class="w-full" />
        </UFormField>
        <UFormField label="Marketplaces" required>
          <div class="grid grid-cols-2 gap-2">
            <UCheckbox
              v-for="m in MARKETPLACES"
              :key="m.code"
              :model-value="form.marketplaces.includes(m.code)"
              :label="`${m.code} · ${m.name}`"
              @update:model-value="(v) => toggleMp(m.code, v)"
            />
          </div>
        </UFormField>
        <UFormField
          v-for="m in form.marketplaces"
          :key="m"
          :label="`Amazon seller ID · ${m}`"
          hint="Optional"
          :error="formErrors[`sellerIds.${m}`]"
        >
          <UInput
            v-model="form.sellerIds[m]"
            placeholder="e.g. A1B2C3D4E5F6G7"
            class="w-full font-mono"
          />
        </UFormField>
        <UFormField label="Reporting timezone">
          <USelect v-model="form.timezone" :items="TIMEZONES" class="w-full" />
        </UFormField>
        <UButton
          type="submit"
          icon="i-lucide-plus"
          label="Add client"
          :loading="saving"
          :disabled="!form.name.trim() || !form.marketplaces.length"
          class="self-start"
        />
      </form>
    </SectionCard>
  </div>
</template>
