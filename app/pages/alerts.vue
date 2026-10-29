<script setup lang="ts">
import type { AlertItem, AlertSource, AlertUpdateRequest, Severity } from '~/types/api'

useHead({ title: 'Alerts' })

const route = useRoute()
const router = useRouter()
const toast = useToast()
const ui = useUiStore()
const filters = useFiltersStore()
const canManage = useCan('alerts.manage')
const { update, bulk } = useAlertActions()
const { data: members } = useTeamMembers()

const tab = ref<'alerts' | 'rules'>('alerts')
const TABS = [
  { value: 'alerts', label: 'Alerts', icon: 'i-lucide-bell' },
  { value: 'rules', label: 'Rules', icon: 'i-lucide-sliders-horizontal' },
]

/* Filters */
const severity = ref<Severity[]>([])
const source = ref<AlertSource[]>([])
const status = ref<string[]>(['open', 'snoozed'])
const owner = ref<string[]>([])

const SEVERITY_ITEMS = (['critical', 'high', 'medium', 'low'] as const).map((v) => ({
  value: v,
  label: v[0]!.toUpperCase() + v.slice(1),
}))
const SOURCE_ITEMS = (
  ['Inventory', 'Ads', 'Sales', 'Compliance', 'Reviews', 'ClickUp'] as const
).map((v) => ({ value: v, label: v }))
const STATUS_ITEMS = [
  { value: 'open', label: 'Open' },
  { value: 'snoozed', label: 'Snoozed' },
  { value: 'resolved', label: 'Resolved' },
]
const ownerItems = computed(() => [
  { value: 'unassigned', label: 'Unassigned' },
  ...(members.value ?? []).map((m) => ({ value: m.name, label: m.name })),
])

const { data, pending, error, refresh } = useAlerts(() => ({
  pageSize: 100,
  severity: severity.value,
  source: source.value,
  status: status.value,
  owner: owner.value,
}))

watch(
  () => data.value?.unread,
  (n) => {
    if (n !== undefined) ui.unreadAlerts = n
  },
)

// Local copy so actions show instantly
const items = ref<AlertItem[]>([])
watch(
  () => data.value?.items,
  (list) => (items.value = (list ?? []).map((a) => ({ ...a }))),
  { immediate: true },
)
const activeFilters = computed(
  () =>
    severity.value.length +
    source.value.length +
    owner.value.length +
    (status.value.join() === 'open,snoozed' ? 0 : 1),
)
function clearFilters() {
  severity.value = []
  source.value = []
  owner.value = []
  status.value = ['open', 'snoozed']
}

/* Selection + bulk actions */
const selected = ref<Set<string>>(new Set())
watch(
  items,
  () =>
    (selected.value = new Set(
      [...selected.value].filter((id) => items.value.some((a) => a.id === id)),
    )),
)
const allSelected = computed(
  () => items.value.length > 0 && selected.value.size === items.value.length,
)
function toggleAll(v: boolean | 'indeterminate') {
  selected.value = v === true ? new Set(items.value.map((a) => a.id)) : new Set()
}
function toggle(id: string, v: boolean | 'indeterminate') {
  const next = new Set(selected.value)
  if (v === true) next.add(id)
  else next.delete(id)
  selected.value = next
}

async function runBulk(patch: AlertUpdateRequest, message: string) {
  const ids = [...selected.value]
  items.value = items.value.map((a) => (ids.includes(a.id) ? { ...a, ...patch } : a))
  try {
    await bulk({ ids, ...patch })
    toast.add({
      title: message.replace('{n}', String(ids.length)),
      icon: 'i-lucide-check',
      color: 'success',
      duration: 2500,
    })
    selected.value = new Set()
    await refresh()
  } catch (e) {
    toast.add({ title: 'Bulk update failed', description: friendlyError(e), color: 'error' })
    await refresh()
  }
}
const snoozeUntil = (days: number) => dayjs().add(days, 'day').format('YYYY-MM-DD')
const bulkAssignItems = computed(() =>
  (members.value ?? []).map((m) => ({
    label: m.name,
    onSelect: () => runBulk({ owner: m.name }, `{n} alerts assigned to ${m.name}`),
  })),
)

/* Detail drawer (deep-linkable via ?alert=id) */
const openId = ref<string | null>(typeof route.query.alert === 'string' ? route.query.alert : null)
const openAlert = computed(() => items.value.find((a) => a.id === openId.value) ?? null)
// e.g. resolved while the list hides resolved alerts: close the drawer and clean the URL
watch(openAlert, (a) => {
  if (!a && openId.value && !pending.value) openId.value = null
})

watch(openId, (id) => {
  const { alert: _drop, ...rest } = route.query
  router.replace({ query: id ? { ...rest, alert: id } : rest })
  const a = items.value.find((x) => x.id === id)
  if (a && !a.read) void patchOne(a, { read: true }, null)
})

async function patchOne(alert: AlertItem, patch: AlertUpdateRequest, message: string | null) {
  Object.assign(alert, patch)
  try {
    await update(alert.id, patch)
    if (message)
      toast.add({ title: message, icon: 'i-lucide-check', color: 'success', duration: 2500 })
    await refresh()
  } catch (e) {
    toast.add({
      title: 'Could not update the alert',
      description: friendlyError(e),
      color: 'error',
    })
    await refresh()
  }
}

function onDrawerUpdate(patch: AlertUpdateRequest) {
  if (!openAlert.value) return
  const msg =
    patch.status === 'resolved'
      ? 'Alert resolved'
      : patch.status === 'snoozed'
        ? 'Alert snoozed'
        : patch.status === 'open'
          ? 'Alert reopened'
          : 'Owner updated'
  void patchOne(openAlert.value, patch, msg)
}

const SOURCE_ICON: Record<AlertSource, string> = {
  Inventory: 'i-lucide-warehouse',
  Ads: 'i-lucide-megaphone',
  Sales: 'i-lucide-trending-up',
  Compliance: 'i-lucide-shield-alert',
  Reviews: 'i-lucide-star',
  ClickUp: 'i-lucide-list-checks',
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader
      title="Alerts"
      :subtitle="`Live alerts for ${filters.marketplace === 'ALL' ? 'all marketplaces' : filters.marketplace}; the period filter does not apply`"
    />

    <UTabs v-model="tab" :items="TABS" :content="false" variant="link" class="-mt-2" />

    <AlertRules v-if="tab === 'rules'" />

    <template v-else>
      <div class="flex flex-wrap items-center gap-2" role="group" aria-label="Alert filters">
        <USelectMenu
          v-model="severity"
          :items="SEVERITY_ITEMS"
          value-key="value"
          multiple
          placeholder="Severity"
          size="sm"
          class="w-36"
          aria-label="Severity"
        />
        <USelectMenu
          v-model="source"
          :items="SOURCE_ITEMS"
          value-key="value"
          multiple
          placeholder="Source"
          size="sm"
          class="w-36"
          aria-label="Source"
        />
        <USelectMenu
          v-model="status"
          :items="STATUS_ITEMS"
          value-key="value"
          multiple
          placeholder="Status"
          size="sm"
          class="w-44"
          aria-label="Status"
        />
        <USelectMenu
          v-model="owner"
          :items="ownerItems"
          value-key="value"
          multiple
          placeholder="Owner"
          size="sm"
          class="w-44"
          aria-label="Owner"
        />
        <UButton
          v-if="activeFilters"
          size="sm"
          color="neutral"
          variant="ghost"
          icon="i-lucide-x"
          label="Reset"
          @click="clearFilters"
        />
        <span class="ms-auto text-sm text-muted num" aria-live="polite">
          {{ items.length }} alerts · {{ data?.unread ?? 0 }} unread
        </span>
      </div>

      <SectionCard
        flush
        skeleton="list"
        :loading="pending"
        :error="error"
        :empty="!items.length"
        empty-icon="i-lucide-bell-off"
        empty-title="No alerts match"
        empty-description="Nothing for these filters. Try including resolved alerts."
        @retry="refresh()"
      >
        <template #header>
          <div class="flex flex-wrap items-center gap-3 w-full min-h-8">
            <UCheckbox
              v-if="canManage"
              :model-value="allSelected ? true : selected.size ? 'indeterminate' : false"
              aria-label="Select all alerts"
              @update:model-value="toggleAll"
            />
            <template v-if="selected.size">
              <span class="text-sm font-medium text-highlighted">{{ selected.size }} selected</span>
              <UDropdownMenu :items="bulkAssignItems">
                <UButton
                  size="xs"
                  color="neutral"
                  variant="outline"
                  icon="i-lucide-user-plus"
                  label="Assign"
                />
              </UDropdownMenu>
              <UButton
                size="xs"
                color="neutral"
                variant="outline"
                icon="i-lucide-alarm-clock"
                label="Snooze 3d"
                @click="
                  runBulk({ status: 'snoozed', snoozedUntil: snoozeUntil(3) }, '{n} alerts snoozed')
                "
              />
              <UButton
                size="xs"
                color="neutral"
                variant="outline"
                icon="i-lucide-mail-open"
                label="Mark read"
                @click="runBulk({ read: true }, '{n} alerts marked read')"
              />
              <UButton
                size="xs"
                color="success"
                variant="soft"
                icon="i-lucide-check"
                label="Resolve"
                @click="runBulk({ status: 'resolved' }, '{n} alerts resolved')"
              />
            </template>
            <span v-else class="text-sm font-semibold text-highlighted"
              >Alerts, most severe first</span
            >
          </div>
        </template>

        <ul class="divide-y divide-default" aria-label="Alerts">
          <li
            v-for="a in items"
            :key="a.id"
            class="group flex items-start gap-3 px-4 py-3 hover:bg-elevated/40"
            :class="selected.has(a.id) ? 'bg-primary/5' : ''"
          >
            <UCheckbox
              v-if="canManage"
              :model-value="selected.has(a.id)"
              :aria-label="`Select ${a.title}`"
              class="mt-0.5"
              @update:model-value="(v) => toggle(a.id, v)"
            />
            <SeverityDot :severity="a.severity" class="mt-1.5" />
            <button type="button" class="flex-1 min-w-0 text-left" @click="openId = a.id">
              <p
                class="flex items-center gap-2 text-sm"
                :class="a.read ? 'text-default' : 'font-semibold text-highlighted'"
              >
                <span
                  v-if="!a.read"
                  class="size-1.5 shrink-0 rounded-full bg-primary"
                  aria-label="Unread"
                />
                <span class="truncate group-hover:text-primary">{{ a.title }}</span>
              </p>
              <p class="mt-0.5 text-xs text-muted line-clamp-1">{{ a.description }}</p>
              <p class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted">
                <span class="inline-flex items-center gap-1"
                  ><UIcon :name="SOURCE_ICON[a.source]" class="size-3.5" />{{ a.source }}</span
                >
                <span class="inline-flex items-center gap-1"
                  ><MarketplaceFlag :code="a.marketplace" />{{ a.marketplace }}</span
                >
                <span class="inline-flex items-center gap-1"
                  ><UIcon name="i-lucide-user" class="size-3.5" />{{
                    a.owner ?? 'Unassigned'
                  }}</span
                >
                <time :datetime="a.createdAt">{{ formatRelative(a.createdAt) }}</time>
              </p>
            </button>
            <StatusChip :status="a.status" size="xs" class="shrink-0" />
          </li>
        </ul>
      </SectionCard>
    </template>

    <AlertDetailDrawer :alert="openAlert" @close="openId = null" @update="onDrawerUpdate" />
  </div>
</template>
