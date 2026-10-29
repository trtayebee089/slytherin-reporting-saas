<script setup lang="ts">
/**
 * Export the current view: PDF (browser print with a print stylesheet), one PNG with every
 * chart on the page, or CSV of any table on the page.
 */
import type { DropdownMenuItem } from '@nuxt/ui'

const route = useRoute()
const toast = useToast()
const ui = useUiStore()
const periodLabel = usePeriodLabel()
const palette = useChartTheme()
const { charts, tables } = useExportRegistry()

const pageName = computed(() => route.path.replace(/^\//, '').replace(/\//g, '-') || 'overview')
const fileBase = computed(
  () => `${ui.activeClient.id}-${pageName.value}-${dayjs().format('YYYY-MM-DD')}`,
)

async function png() {
  const heading = `${ui.activeClient.name} · ${document.title.split(' · ')[0]} · ${periodLabel.value}`
  const ok = await downloadChartsPng(
    fileBase.value,
    heading,
    palette.value.surface,
    palette.value.text,
  ).catch(() => false)
  toast.add(
    ok
      ? {
          title: 'PNG downloaded',
          description: `${charts.size} chart${charts.size === 1 ? '' : 's'} in one image`,
          icon: 'i-lucide-image-down',
          duration: 2500,
        }
      : {
          title: 'Nothing to export',
          description: 'This page has no charts yet.',
          color: 'warning',
        },
  )
}

function pdf() {
  // Print dialog → "Save as PDF". The print stylesheet hides navigation and controls.
  setTimeout(() => window.print(), 50)
}

const items = computed<DropdownMenuItem[][]>(() => {
  const tableList = [...tables.values()]
  return [
    [
      { label: 'PDF (print)', icon: 'i-lucide-file-text', kbds: ['ctrl', 'p'], onSelect: pdf },
      {
        label: `PNG of charts (${charts.size})`,
        icon: 'i-lucide-image',
        disabled: !charts.size,
        onSelect: png,
      },
    ],
    tableList.length
      ? [
          { label: 'CSV', type: 'label' as const },
          ...tableList.map((t) => ({
            label: t.title(),
            icon: 'i-lucide-sheet',
            onSelect: () => t.exportCsv(),
          })),
        ]
      : [{ label: 'No tables on this page', icon: 'i-lucide-sheet', disabled: true }],
  ]
})
</script>

<template>
  <UDropdownMenu :items="items" :content="{ align: 'end' }" :ui="{ content: 'w-64' }">
    <UButton
      color="neutral"
      variant="ghost"
      icon="i-lucide-download"
      aria-label="Export this view"
    />
  </UDropdownMenu>
</template>
