<script setup lang="ts">
import type { DropdownMenuItem } from '@nuxt/ui'

defineProps<{ collapsed?: boolean }>()

const ui = useUiStore()
const filters = useFiltersStore()

function initials(name: string) {
  return name
    .split(' ')
    .map((w) => w[0])
    .join('')
    .slice(0, 2)
    .toUpperCase()
}

const items = computed<DropdownMenuItem[][]>(() => [
  [{ label: 'Clients', type: 'label' }],
  ui.clients.map((c) => ({
    label: c.name,
    avatar: { text: initials(c.name), size: 'xs' },
    description: c.marketplaces.join(' · '),
    type: 'checkbox',
    checked: c.id === filters.client,
    onSelect: () => filters.setClient(c.id),
  })),
  [{ label: 'Manage clients', icon: 'i-lucide-settings-2', to: '/settings?tab=clients' }],
])
</script>

<template>
  <UDropdownMenu
    :items="items"
    :content="{ align: 'start', collisionPadding: 12 }"
    :ui="{ content: collapsed ? 'w-60' : 'w-(--reka-dropdown-menu-trigger-width) min-w-56' }"
  >
    <UButton
      color="neutral"
      variant="outline"
      block
      :square="collapsed"
      :aria-label="`Active client: ${ui.activeClient.name}. Switch client`"
      class="data-[state=open]:bg-elevated"
      :class="collapsed ? 'justify-center' : 'justify-start'"
      :trailing-icon="collapsed ? undefined : 'i-lucide-chevrons-up-down'"
      :ui="{ trailingIcon: 'text-dimmed ms-auto' }"
    >
      <UAvatar
        :text="initials(ui.activeClient.name)"
        size="2xs"
        class="bg-primary/10 text-primary"
      />
      <span v-if="!collapsed" class="truncate text-sm font-medium">{{ ui.activeClient.name }}</span>
    </UButton>
  </UDropdownMenu>
</template>
