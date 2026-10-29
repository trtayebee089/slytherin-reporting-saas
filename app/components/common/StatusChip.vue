<script setup lang="ts">
/**
 * One chip for every status in the app. Always icon + text (never color alone).
 * Unknown statuses fall back to a neutral chip with the raw label.
 */
type Color = 'success' | 'error' | 'warning' | 'info' | 'neutral' | 'primary'

interface ChipStyle {
  label: string
  color: Color
  icon: string
}

const STYLES: Record<string, ChipStyle> = {
  // Stock health
  healthy: { label: 'Healthy', color: 'success', icon: 'i-lucide-circle-check' },
  low: { label: 'Low', color: 'warning', icon: 'i-lucide-triangle-alert' },
  critical: { label: 'Critical', color: 'error', icon: 'i-lucide-octagon-alert' },
  overstock: { label: 'Overstock', color: 'info', icon: 'i-lucide-package-plus' },
  out_of_stock: { label: 'Out of stock', color: 'error', icon: 'i-lucide-package-x' },
  // Checklist
  missing: { label: 'Missing', color: 'error', icon: 'i-lucide-circle-dashed' },
  draft: { label: 'Draft', color: 'warning', icon: 'i-lucide-pencil-line' },
  ready: { label: 'Ready', color: 'success', icon: 'i-lucide-circle-check' },
  // Review workflow
  in_review: { label: 'In review', color: 'info', icon: 'i-lucide-eye' },
  approved: { label: 'Approved', color: 'success', icon: 'i-lucide-lock' },
  // Alerts
  open: { label: 'Open', color: 'warning', icon: 'i-lucide-circle-dot' },
  snoozed: { label: 'Snoozed', color: 'neutral', icon: 'i-lucide-alarm-clock' },
  resolved: { label: 'Resolved', color: 'success', icon: 'i-lucide-check' },
  // Connections
  connected: { label: 'Connected', color: 'success', icon: 'i-lucide-plug-zap' },
  error: { label: 'Error', color: 'error', icon: 'i-lucide-plug' },
  not_connected: { label: 'Not connected', color: 'neutral', icon: 'i-lucide-unplug' },
  // Goals & pacing
  on_track: { label: 'On track', color: 'success', icon: 'i-lucide-trending-up' },
  at_risk: { label: 'At risk', color: 'warning', icon: 'i-lucide-triangle-alert' },
  behind: { label: 'Behind', color: 'error', icon: 'i-lucide-trending-down' },
  on_pace: { label: 'On pace', color: 'success', icon: 'i-lucide-gauge' },
  under: { label: 'Under-spending', color: 'info', icon: 'i-lucide-arrow-down' },
  over: { label: 'Over-spending', color: 'error', icon: 'i-lucide-arrow-up' },
  // Campaigns & users
  enabled: { label: 'Enabled', color: 'success', icon: 'i-lucide-play' },
  paused: { label: 'Paused', color: 'neutral', icon: 'i-lucide-pause' },
  archived: { label: 'Archived', color: 'neutral', icon: 'i-lucide-archive' },
  active: { label: 'Active', color: 'success', icon: 'i-lucide-user-check' },
  invited: { label: 'Invited', color: 'info', icon: 'i-lucide-mail' },
  disabled: { label: 'Disabled', color: 'neutral', icon: 'i-lucide-user-x' },
  // Inbound shipments
  working: { label: 'Working', color: 'neutral', icon: 'i-lucide-clipboard-list' },
  shipped: { label: 'Shipped', color: 'info', icon: 'i-lucide-package-check' },
  in_transit: { label: 'In transit', color: 'info', icon: 'i-lucide-truck' },
  receiving: { label: 'Receiving', color: 'primary', icon: 'i-lucide-warehouse' },
  closed: { label: 'Closed', color: 'success', icon: 'i-lucide-check-check' },
  // Account health / launches
  good: { label: 'Good', color: 'success', icon: 'i-lucide-shield-check' },
  launch: { label: 'Launch', color: 'primary', icon: 'i-lucide-rocket' },
  ramp: { label: 'Ramp', color: 'info', icon: 'i-lucide-trending-up' },
  established: { label: 'Established', color: 'success', icon: 'i-lucide-badge-check' },
}

const props = withDefaults(
  defineProps<{
    status: string
    /** Override the default label */
    label?: string
    size?: 'xs' | 'sm' | 'md'
  }>(),
  { label: undefined, size: 'sm' },
)

const style = computed<ChipStyle>(
  () =>
    STYLES[props.status] ?? {
      label: props.status.replace(/_/g, ' ').replace(/^\w/, (c) => c.toUpperCase()),
      color: 'neutral',
      icon: 'i-lucide-circle',
    },
)
</script>

<template>
  <UBadge
    :color="style.color"
    variant="subtle"
    :size="size"
    :icon="style.icon"
    :label="label ?? style.label"
    class="whitespace-nowrap"
  />
</template>
