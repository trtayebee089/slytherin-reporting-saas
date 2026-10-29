<script setup lang="ts">
import type { Currency, ProductCard } from '~/types/api'

const props = defineProps<{ product: ProductCard; currency: Currency; to: string | object }>()

const marginTone = computed(() =>
  props.product.marginPct < 0.1
    ? 'text-(--metric-negative)'
    : props.product.marginPct < 0.18
      ? 'text-(--metric-warning)'
      : 'text-(--metric-positive)',
)
</script>

<template>
  <NuxtLink
    :to="to"
    class="card group flex flex-col overflow-hidden transition-shadow hover:shadow-md hover:ring-1 hover:ring-primary/30 focus-visible:ring-2 focus-visible:ring-primary"
  >
    <div class="relative p-3 pb-0">
      <ProductImage
        :src="product.imageUrl"
        :category="product.category"
        :title="product.title"
        size="fill"
      />
      <StatusChip :status="product.stockHealth" size="xs" class="absolute top-5 left-5 shadow-xs" />
    </div>
    <div class="flex flex-1 flex-col gap-2 p-3">
      <p
        class="text-sm font-medium text-highlighted line-clamp-2 group-hover:text-primary min-h-10"
      >
        {{ product.title }}
      </p>
      <div class="flex items-center justify-between gap-2">
        <span class="font-mono text-xs text-muted">{{ product.asin }}</span>
        <span class="text-sm font-semibold text-highlighted num">{{
          formatMoney(product.price, currency, 2)
        }}</span>
      </div>
      <RatingStars :rating="product.rating" :count="product.reviewCount" size="xs" />
      <p class="text-xs text-muted truncate num">
        <template v-if="product.bsr"
          >BSR #{{ formatNumber(product.bsr) }} · {{ product.bsrCategory }}</template
        >
        <template v-else>No BSR this period</template>
      </p>
      <dl class="mt-auto grid grid-cols-2 gap-2 border-t border-default pt-2">
        <div>
          <dt class="text-[11px] text-muted">Sales</dt>
          <dd class="flex items-center gap-1.5">
            <span class="text-sm font-semibold text-highlighted num">{{
              formatCompact(product.sales, currency)
            }}</span>
            <DeltaBadge :change="product.salesChange" size="xs" variant="text" />
          </dd>
        </div>
        <div>
          <dt class="text-[11px] text-muted">Margin</dt>
          <dd class="text-sm font-semibold num" :class="marginTone">
            {{ formatPercent(product.marginPct) }}
          </dd>
        </div>
      </dl>
    </div>
  </NuxtLink>
</template>
