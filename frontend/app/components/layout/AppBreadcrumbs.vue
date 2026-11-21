<script setup lang="ts">
import type { BreadcrumbItem } from '@nuxt/ui'
import { NAVIGATION } from '~/config/navigation'

const route = useRoute()
const ui = useUiStore()
const filters = useFiltersStore()
const { data: options } = useProductOptions()

/** Page crumbs: client › section › page (› detail) */
const pageCrumbs = computed<BreadcrumbItem[]>(() => {
  const crumbs: BreadcrumbItem[] = [{ label: ui.activeClient.name, icon: 'i-lucide-building-2' }]
  for (const group of NAVIGATION) {
    const item = group.items.find((i) => route.path === i.to || route.path.startsWith(`${i.to}/`))
    if (!item) continue
    crumbs.push({ label: group.label })
    // Collapsible parent (Money Back): Money › Money Back › Returns
    const child = item.children?.find(
      (c) => route.path === c.to || route.path.startsWith(`${c.to}/`),
    )
    if (child) {
      crumbs.push({ label: item.label })
      crumbs.push({ label: child.label, to: { path: child.to, query: filters.urlQuery } })
      break
    }
    crumbs.push({ label: item.label, to: { path: item.to, query: filters.urlQuery } })
    if (route.path !== item.to) {
      crumbs.push({ label: decodeURIComponent(route.path.split('/').pop() ?? '').toUpperCase() })
    }
    break
  }
  return crumbs
})

/** Drill-down crumbs: All › US › Parent ASIN › Child ASIN. Clicking one zooms back out. */
const drillCrumbs = computed<BreadcrumbItem[]>(() => {
  const crumbs: BreadcrumbItem[] = [
    {
      label: 'All marketplaces',
      icon: 'i-lucide-globe',
      onClick: () => filters.setMarketplace('ALL'),
    },
  ]
  if (filters.marketplace !== 'ALL') {
    crumbs.push({ label: filters.marketplace, onClick: () => filters.setAsins([]) })
  }
  if (filters.asins.length === 1) {
    const sel = options.value?.find((o) => o.asin === filters.asins[0])
    const parent = sel?.parentAsin ? options.value?.find((o) => o.asin === sel.parentAsin) : null
    if (parent) {
      crumbs.push({ label: parent.asin, onClick: () => filters.setAsins([parent.asin]) })
    }
    crumbs.push({ label: sel?.asin ?? filters.asins[0]! })
  } else if (filters.asins.length > 1) {
    crumbs.push({ label: `${filters.asins.length} products` })
  }
  return crumbs
})
</script>

<template>
  <div
    class="flex items-center gap-4 h-10 px-4 sm:px-6 border-b border-default bg-default/60 overflow-x-auto"
  >
    <UBreadcrumb
      :items="pageCrumbs"
      :ui="{ link: 'text-xs', separatorIcon: 'size-3.5' }"
      class="shrink-0"
    />
    <USeparator orientation="vertical" class="h-4 hidden sm:block" />
    <UBreadcrumb
      :items="drillCrumbs"
      aria-label="Drill-down"
      :ui="{ link: 'text-xs cursor-pointer', separatorIcon: 'size-3.5' }"
      class="shrink-0 hidden sm:flex"
    />
  </div>
</template>
