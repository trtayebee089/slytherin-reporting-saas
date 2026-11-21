<script setup lang="ts">
import type { DataConnection } from '~/types/api'

const props = defineProps<{ connections: DataConnection[] }>()
const emit = defineEmits<{ changed: [] }>()

const toast = useToast()
const canManage = useCan('settings.connections')
const { reconnect } = useSettingsActions()

const local = ref<DataConnection[]>([])
watch(
  () => props.connections,
  (c) => (local.value = c.map((x) => ({ ...x }))),
  { immediate: true },
)
const busy = ref<string | null>(null)

const ICON: Record<DataConnection['id'], string> = {
  amazon_sp_api: 'i-lucide-shopping-cart',
  amazon_ads: 'i-lucide-megaphone',
  clickup: 'i-lucide-list-checks',
  google_sheets: 'i-lucide-sheet',
  meta_ads: 'i-lucide-chart-no-axes-combined',
}

async function connect(c: DataConnection) {
  // TODO(backend): real OAuth redirect; the mock just flips the status
  busy.value = c.id
  try {
    const updated = await reconnect(c.id)
    local.value = local.value.map((x) => (x.id === updated.id ? updated : x))
    toast.add({
      title: `${c.name} connected`,
      description: 'Next sync starts within 15 minutes.',
      icon: 'i-lucide-plug-zap',
      color: 'success',
    })
    emit('changed')
  } catch (e) {
    toast.add({
      title: `Could not connect ${c.name}`,
      description: friendlyError(e),
      color: 'error',
    })
  } finally {
    busy.value = null
  }
}
</script>

<template>
  <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
    <article v-for="c in local" :key="c.id" class="card p-5 flex flex-col gap-3">
      <div class="flex items-start justify-between gap-3">
        <div class="flex items-center gap-3">
          <div class="grid size-10 place-items-center rounded-lg bg-elevated text-highlighted">
            <UIcon :name="ICON[c.id]" class="size-5" />
          </div>
          <div>
            <h2 class="text-sm font-semibold text-highlighted">{{ c.name }}</h2>
            <p class="text-xs text-muted">{{ c.description }}</p>
          </div>
        </div>
        <StatusChip :status="c.status" size="sm" />
      </div>

      <UAlert
        v-if="c.detail"
        :color="c.status === 'error' ? 'error' : 'neutral'"
        variant="subtle"
        icon="i-lucide-circle-alert"
        :description="c.detail"
      />

      <dl class="grid grid-cols-2 gap-2 text-xs">
        <div>
          <dt class="text-muted">Last sync</dt>
          <dd class="text-default">{{ c.lastSyncAt ? formatRelative(c.lastSyncAt) : 'Never' }}</dd>
        </div>
        <div>
          <dt class="text-muted">Accounts</dt>
          <dd class="text-default">{{ c.accounts.length ? c.accounts.join(', ') : '—' }}</dd>
        </div>
      </dl>

      <!-- Meta is linked by the server admin (one agency System User token, per-client ad accounts) -->
      <p v-if="canManage && c.id === 'meta_ads'" class="mt-auto text-xs text-muted">
        Synced automatically every 3 hours. Ad accounts are linked on the server with
        <code>php artisan meta:connect</code>.
      </p>
      <div v-else-if="canManage" class="mt-auto flex gap-2">
        <UButton
          size="sm"
          :color="c.status === 'connected' ? 'neutral' : 'primary'"
          :variant="c.status === 'connected' ? 'outline' : 'solid'"
          :icon="c.status === 'not_connected' ? 'i-lucide-plug' : 'i-lucide-refresh-cw'"
          :label="c.status === 'not_connected' ? 'Connect' : 'Reconnect'"
          :loading="busy === c.id"
          @click="connect(c)"
        />
      </div>
    </article>
  </div>
</template>
