<script setup lang="ts">
/** Seller account health for one marketplace, each metric against Amazon's target. */
import type { AccountHealth } from '~/types/api'

const props = defineProps<{ health: AccountHealth }>()

const metrics = computed(() => {
  const h = props.health
  return [
    {
      label: 'On-time delivery',
      value: h.onTimeDeliveryRate,
      target: h.onTimeDeliveryTarget,
      ok: h.onTimeDeliveryRate >= h.onTimeDeliveryTarget,
      rule: `Target ≥ ${formatPercent(h.onTimeDeliveryTarget, 0)}`,
      // Bar scale 80–100 % so the gap to target is visible
      fill: Math.max(0, (h.onTimeDeliveryRate - 0.8) / 0.2),
      marker: (h.onTimeDeliveryTarget - 0.8) / 0.2,
    },
    {
      label: 'Late shipment rate',
      value: h.lateShipmentRate,
      target: h.lateShipmentTarget,
      ok: h.lateShipmentRate <= h.lateShipmentTarget,
      rule: `Target < ${formatPercent(h.lateShipmentTarget, 0)}`,
      fill: Math.min(1, h.lateShipmentRate / (h.lateShipmentTarget * 2)),
      marker: 0.5,
    },
  ]
})
</script>

<template>
  <div class="card p-4 flex flex-col gap-3">
    <div class="flex items-center justify-between">
      <p class="flex items-center gap-1.5 text-sm font-semibold text-highlighted">
        <MarketplaceFlag :code="health.marketplace" size="md" />{{ health.marketplace }}
      </p>
      <StatusChip :status="health.status" size="xs" />
    </div>
    <div v-for="m in metrics" :key="m.label" class="flex flex-col gap-1">
      <div class="flex items-baseline justify-between text-xs">
        <span class="text-muted">{{ m.label }}</span>
        <span
          class="font-semibold num"
          :class="m.ok ? 'text-highlighted' : 'text-(--metric-negative)'"
        >
          <UIcon v-if="!m.ok" name="i-lucide-circle-alert" class="size-3.5 align-[-2px]" />
          {{ formatPercent(m.value) }}
        </span>
      </div>
      <div class="relative h-1.5 rounded-full bg-elevated" aria-hidden="true">
        <div
          class="absolute inset-y-0 left-0 rounded-full"
          :class="m.ok ? 'bg-(--metric-positive)' : 'bg-(--metric-negative)'"
          :style="{ width: `${m.fill * 100}%` }"
        />
        <div
          class="absolute -inset-y-1 w-0.5 rounded bg-highlighted"
          :style="{ left: `${m.marker * 100}%` }"
        />
      </div>
      <span class="text-[11px] text-dimmed">{{ m.rule }}{{ m.ok ? '' : ' · below target' }}</span>
    </div>
    <dl class="grid grid-cols-2 gap-2 border-t border-default pt-2 text-xs">
      <div>
        <dt class="text-muted">Order defect rate</dt>
        <dd class="font-medium num">{{ formatPercent(health.orderDefectRate) }}</dd>
      </div>
      <div>
        <dt class="text-muted">Compliance issues</dt>
        <dd
          class="font-medium num"
          :class="health.complianceIssues ? 'text-(--metric-warning)' : ''"
        >
          {{ health.complianceIssues }}
        </dd>
      </div>
    </dl>
  </div>
</template>
