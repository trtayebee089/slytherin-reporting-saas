<script setup lang="ts">
import type { DropdownMenuItem } from '@nuxt/ui'
import { ROLE_LABELS, type Role } from '~/config/permissions'

const { user, logout } = useAuth()
const colorMode = useColorMode()

const ROLE_COLORS: Record<Role, 'primary' | 'info' | 'success' | 'neutral'> = {
  admin: 'primary',
  team_lead: 'info',
  analyst: 'success',
  client_viewer: 'neutral',
}

const initials = computed(() =>
  (user.value?.name?.trim() || user.value?.email || '?')
    .split(/[ @]/)
    .map((w) => w[0])
    .join('')
    .slice(0, 2)
    .toUpperCase(),
)

const items = computed<DropdownMenuItem[][]>(() => {
  const groups: DropdownMenuItem[][] = [[{ type: 'label', slot: 'account' }]]

  const settings: DropdownMenuItem[] = [
    { label: 'My profile', icon: 'i-lucide-user-cog', to: '/account' },
  ]
  settings.push({
    label: 'Theme',
    icon: colorMode.value === 'dark' ? 'i-lucide-moon' : 'i-lucide-sun',
    children: (
      [
        ['light', 'Light', 'i-lucide-sun'],
        ['dark', 'Dark', 'i-lucide-moon'],
        ['system', 'System', 'i-lucide-monitor'],
      ] as const
    ).map(([value, label, icon]) => ({
      label,
      icon,
      type: 'checkbox',
      checked: colorMode.preference === value,
      onSelect: (e: Event) => {
        e.preventDefault()
        colorMode.preference = value
      },
    })),
  })
  groups.push(settings)

  groups.push([
    { label: 'Sign out', icon: 'i-lucide-log-out', color: 'error', onSelect: () => logout() },
  ])
  return groups
})
</script>

<template>
  <UDropdownMenu
    v-if="user"
    :items="items"
    :content="{ align: 'end', collisionPadding: 12 }"
    :ui="{ content: 'w-64' }"
  >
    <UButton
      color="neutral"
      variant="ghost"
      square
      class="rounded-full p-0.5"
      :aria-label="`Account menu for ${user.name}`"
    >
      <UAvatar
        :src="user.avatarUrl ?? undefined"
        :alt="user.name"
        :text="initials"
        size="sm"
        color="primary"
      />
    </UButton>

    <template #account>
      <div class="flex items-center gap-3 min-w-0 py-1">
        <UAvatar
          :src="user.avatarUrl ?? undefined"
          :alt="user.name"
          :text="initials"
          size="md"
          color="primary"
        />
        <div class="min-w-0 text-start">
          <p class="truncate text-sm font-medium text-highlighted">{{ user.name }}</p>
          <p class="truncate text-xs text-muted font-normal">{{ user.email }}</p>
          <UBadge
            :label="ROLE_LABELS[user.role]"
            :color="ROLE_COLORS[user.role]"
            variant="subtle"
            size="sm"
            class="mt-1"
          />
        </div>
      </div>
    </template>
  </UDropdownMenu>
</template>
