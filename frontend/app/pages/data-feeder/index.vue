<script setup lang="ts">
useHead({ title: 'Data Feeder' })

const ui = useUiStore()
const { data: history } = useImportHistory({ page: 1 })
const { data: unconfigured } = useCogs({ status: 'unconfigured' })
const { data: fees } = useFees()
const { data: shopify } = useShopifyFinancials()

const sections = computed(() => [
  {
    to: '/data-feeder/import',
    icon: 'i-lucide-file-up',
    title: 'Import Data',
    description:
      'Upload Scale Insights, Sellerboard, Shopify, Meta Ads or other CSV/XLSX exports, map columns, review and confirm.',
    stat: history.value ? `${plural(history.value.total, 'import')} so far` : null,
  },
  {
    to: '/data-feeder/cogs',
    icon: 'i-lucide-coins',
    title: 'Product COGS',
    description:
      'Effective-dated unit costs per product and marketplace. Earlier periods keep earlier costs.',
    stat: unconfigured.value
      ? `${plural(unconfigured.value.total, 'product')} without a cost`
      : null,
  },
  {
    to: '/data-feeder/fees',
    icon: 'i-lucide-receipt',
    title: 'Amazon Fees',
    description:
      'Record fees an export does not include (storage, AWD, inbound placement…). Every change is versioned.',
    stat: fees.value ? `${plural(fees.value.total, 'entry', 'entries')} in this period` : null,
  },
  {
    to: '/data-feeder/shopify',
    icon: 'i-lucide-shopping-bag',
    title: 'Shopify Financials',
    description:
      'Shopify Sales and store costs per period (Sellerboard, Meta and Google Ads). Feeds Contribution Profit on the Overview.',
    stat: shopify.value?.items[0]
      ? `Latest: ${formatPeriod(shopify.value.items[0].periodStart, shopify.value.items[0].periodEnd)}`
      : null,
  },
  {
    to: '/data-feeder/history',
    icon: 'i-lucide-list-checks',
    title: 'Import History',
    description: 'Every upload with its status, row outcomes, error report and original file.',
    stat: history.value?.items[0]
      ? `Last: ${history.value.items[0].filename} · ${IMPORT_STATUS_LABELS[history.value.items[0].status]?.label}`
      : null,
  },
])
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader
      title="Data Feeder"
      :subtitle="`Exported files, product costs and manual Amazon fees for ${ui.activeClient.name}`"
    />

    <UAlert
      color="neutral"
      variant="subtle"
      icon="i-lucide-info"
      title="Manual data only"
      description="Sellerboard and Scale Insights are supported through their exported files; there is no live connection to either service. Imported marketplace totals are stored with their source and are not mixed into the dashboard's per-ASIN figures."
    />

    <div class="grid gap-4 sm:grid-cols-2">
      <NuxtLink
        v-for="s in sections"
        :key="s.to"
        :to="s.to"
        class="group rounded-lg border border-default bg-default p-5 transition-colors hover:border-primary/50 hover:bg-elevated/40 focus-visible:outline-2 focus-visible:outline-primary"
      >
        <div class="flex items-start gap-4">
          <span
            class="grid size-10 shrink-0 place-items-center rounded-md bg-primary/10 text-primary"
          >
            <UIcon :name="s.icon" class="size-5" />
          </span>
          <div class="min-w-0">
            <p class="flex items-center gap-1 font-semibold text-highlighted">
              {{ s.title }}
              <UIcon
                name="i-lucide-arrow-right"
                class="size-4 opacity-0 transition-opacity group-hover:opacity-100"
              />
            </p>
            <p class="mt-1 text-sm text-muted">{{ s.description }}</p>
            <p v-if="s.stat" class="mt-2 text-xs text-dimmed num">{{ s.stat }}</p>
          </div>
        </div>
      </NuxtLink>
    </div>
  </div>
</template>
