<script setup lang="ts">
import type { NavigationMenuItem } from '@nuxt/ui'
import { NAVIGATION } from '~/config/navigation'

const props = defineProps<{ collapsed?: boolean }>()

const ui = useUiStore()
const filters = useFiltersStore()
const route = useRoute()
const { can } = usePermissions()

// Items the current role cannot see are dropped; empty groups disappear with them
const items = computed<NavigationMenuItem[][]>(() =>
  NAVIGATION.map((group) => ({ ...group, items: group.items.filter((i) => can(i.permission)) }))
    .filter((group) => group.items.length > 0)
    .map((group) => [
      { label: group.label, type: 'label' },
      ...group.items.map<NavigationMenuItem>((item) => {
        const count = item.badge === 'alerts' ? ui.unreadAlerts : 0
        const children = item.children?.filter((c) => can(c.permission))
        if (children?.length) {
          // Collapsible parent: opens by itself when one of its pages is showing
          const inside = route.path === item.to || route.path.startsWith(`${item.to}/`)
          return {
            label: item.label,
            icon: item.icon,
            value: item.to,
            defaultOpen: inside,
            active: inside,
            children: children.map((c) => ({
              label: c.label,
              icon: c.icon,
              to: { path: c.to, query: filters.urlQuery },
            })),
          }
        }
        return {
          label: item.label,
          icon: item.icon,
          // Carry the active filters so switching pages keeps the same view
          to: { path: item.to, query: filters.urlQuery },
          badge: count
            ? { label: String(count), color: 'error', variant: 'subtle', size: 'sm' }
            : undefined,
          // Badges are hidden when collapsed, so show a dot on the icon instead
          chip: count && props.collapsed ? { color: 'error', inset: true } : undefined,
        }
      }),
    ]),
)
</script>

<template>
  <UNavigationMenu
    :items="items"
    :collapsed="collapsed"
    orientation="vertical"
    tooltip
    aria-label="Main navigation"
    :ui="{
      label: 'text-[11px] uppercase tracking-wider text-dimmed font-semibold pt-3 pb-1',
      link: 'py-1',
      // Group labels do the separating when expanded; collapsed mode keeps a thin rule
      separator: collapsed ? 'my-1.5' : 'hidden',
    }"
  />
</template>
