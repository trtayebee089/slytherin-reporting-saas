<script setup lang="ts">
import type { Client, MarketplaceCode } from '~/types/api'
import { MARKETPLACES } from '~/config/app'

defineProps<{ clients: Client[] }>()
const emit = defineEmits<{ changed: [] }>()

const toast = useToast()
const filters = useFiltersStore()
const { createClient } = useSettingsActions()

const form = reactive({
  name: '',
  marketplaces: ['US'] as MarketplaceCode[],
  timezone: 'America/New_York',
})
const saving = ref(false)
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
  try {
    const client = await createClient({
      name: form.name.trim(),
      marketplaces: form.marketplaces,
      timezone: form.timezone,
    })
    // Refresh the client switcher
    await refreshNuxtData('app-meta')
    toast.add({
      title: `${client.name} added`,
      description: 'Connect their Amazon accounts in Data connections.',
      icon: 'i-lucide-building-2',
      color: 'success',
      actions: [{ label: 'Switch to it', onClick: () => filters.setClient(client.id) }],
    })
    Object.assign(form, { name: '', marketplaces: ['US'] })
    emit('changed')
  } catch (e) {
    toast.add({ title: 'Client not added', description: friendlyError(e), color: 'error' })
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
          <UButton
            v-if="c.id !== filters.client"
            size="xs"
            color="neutral"
            variant="outline"
            label="Switch to client"
            class="self-start"
            @click="filters.setClient(c.id)"
          />
        </li>
      </ul>
    </SectionCard>

    <SectionCard
      title="Add client"
      description="Creates the workspace; data starts flowing once accounts are connected"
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
