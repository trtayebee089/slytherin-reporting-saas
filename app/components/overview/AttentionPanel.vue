<script setup lang="ts">
/**
 * Open alerts that need an owner or a decision. Assign and Snooze update optimistically
 * (PATCH /alerts/:id) and roll back with a toast if the request fails.
 */
import type { DropdownMenuItem } from '@nuxt/ui'
import type { AlertItem, AlertSource } from '~/types/api'

const props = defineProps<{ alerts: AlertItem[] }>()
const emit = defineEmits<{ changed: [] }>()

const toast = useToast()
const filters = useFiltersStore()
const canManage = useCan('alerts.manage')
const { update } = useAlertActions()
const { data: members } = useTeamMembers()

// Local copy so actions show instantly; resynced whenever the server list changes
const items = ref<AlertItem[]>([])
watch(
  () => props.alerts,
  (a) => (items.value = a.map((x) => ({ ...x }))),
  { immediate: true },
)

const SOURCE_ICON: Record<AlertSource, string> = {
  Inventory: 'i-lucide-warehouse',
  Ads: 'i-lucide-megaphone',
  Sales: 'i-lucide-trending-up',
  Compliance: 'i-lucide-shield-alert',
  Reviews: 'i-lucide-star',
  ClickUp: 'i-lucide-list-checks',
}

function initials(name: string) {
  return name
    .split(' ')
    .map((w) => w[0])
    .join('')
    .slice(0, 2)
    .toUpperCase()
}

async function patch(
  alert: AlertItem,
  change: Partial<AlertItem>,
  message: string,
  undo?: Partial<AlertItem>,
) {
  const before = { ...alert }
  Object.assign(alert, change)
  try {
    await update(alert.id, change)
    toast.add({
      title: message,
      icon: 'i-lucide-check',
      color: 'success',
      duration: 4000,
      actions: undo
        ? [
            {
              label: 'Undo',
              color: 'neutral',
              variant: 'outline',
              onClick: () => void restore(before, undo),
            },
          ]
        : undefined,
    })
    emit('changed')
  } catch {
    Object.assign(alert, before)
    items.value = items.value.map((x) => (x.id === before.id ? before : x))
    toast.add({
      title: 'Could not update the alert',
      description: 'Please try again.',
      color: 'error',
      icon: 'i-lucide-circle-x',
    })
  }
}

async function restore(before: AlertItem, undo: Partial<AlertItem>) {
  if (!items.value.some((x) => x.id === before.id)) items.value = [...items.value, before]
  await update(before.id, undo).catch(() => {})
  emit('changed')
}

function assignItems(alert: AlertItem): DropdownMenuItem[][] {
  return [
    (members.value ?? []).map((m) => ({
      label: m.name,
      avatar: { text: initials(m.name), size: '2xs' as const },
      type: 'checkbox' as const,
      checked: alert.owner === m.name,
      onSelect: () => patch(alert, { owner: m.name }, `Assigned to ${m.name}`),
    })),
    [
      {
        label: 'Unassign',
        icon: 'i-lucide-user-x',
        disabled: !alert.owner,
        onSelect: () => patch(alert, { owner: null }, 'Alert unassigned'),
      },
    ],
  ]
}

function snoozeItems(alert: AlertItem): DropdownMenuItem[] {
  return [
    { days: 1, label: 'Until tomorrow' },
    { days: 3, label: 'For 3 days' },
    { days: 7, label: 'For a week' },
  ].map(({ days, label }) => ({
    label,
    icon: 'i-lucide-alarm-clock',
    onSelect: () => {
      const until = dayjs().add(days, 'day').format('YYYY-MM-DD')
      items.value = items.value.filter((x) => x.id !== alert.id)
      void patch(
        alert,
        { status: 'snoozed', snoozedUntil: until },
        `Snoozed until ${formatDate(until, 'MMM D')}`,
        {
          status: 'open',
          snoozedUntil: null,
        },
      )
    },
  }))
}
</script>

<template>
  <div class="flex flex-col">
    <EmptyState
      v-if="!items.length"
      icon="i-lucide-party-popper"
      title="Nothing needs attention"
      description="No open alerts for this marketplace and product selection."
    />
    <ul v-else class="divide-y divide-default -my-2" aria-label="Alerts needing attention">
      <li v-for="a in items" :key="a.id" class="flex items-start gap-3 py-3">
        <SeverityDot :severity="a.severity" class="mt-1.5" />
        <div class="flex-1 min-w-0">
          <NuxtLink
            :to="{ path: '/alerts', query: { ...filters.urlQuery, alert: a.id } }"
            class="text-sm font-medium text-highlighted hover:text-primary line-clamp-2"
          >
            {{ a.title }}
          </NuxtLink>
          <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted">
            <span class="inline-flex items-center gap-1">
              <UIcon :name="SOURCE_ICON[a.source]" class="size-3.5" />{{ a.source }}
            </span>
            <span class="inline-flex items-center gap-1">
              <MarketplaceFlag :code="a.marketplace" />{{ a.marketplace }}
            </span>
            <span class="inline-flex items-center gap-1">
              <UIcon name="i-lucide-user" class="size-3.5" />
              <span :class="a.owner ? '' : 'italic'">{{ a.owner ?? 'Unassigned' }}</span>
            </span>
            <time :datetime="a.createdAt">{{ formatRelative(a.createdAt) }}</time>
          </div>
        </div>
        <div v-if="canManage" class="flex shrink-0 items-center gap-1">
          <UDropdownMenu :items="assignItems(a)" :content="{ align: 'end' }">
            <UButton
              size="xs"
              color="neutral"
              variant="outline"
              icon="i-lucide-user-plus"
              label="Assign"
              :aria-label="`Assign: ${a.title}`"
            />
          </UDropdownMenu>
          <UDropdownMenu :items="snoozeItems(a)" :content="{ align: 'end' }">
            <UButton
              size="xs"
              color="neutral"
              variant="ghost"
              icon="i-lucide-alarm-clock"
              :aria-label="`Snooze: ${a.title}`"
            />
          </UDropdownMenu>
        </div>
      </li>
    </ul>
  </div>
</template>
