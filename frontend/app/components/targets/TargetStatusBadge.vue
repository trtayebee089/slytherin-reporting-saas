<script setup lang="ts">
/** Target status chip: always icon + text, never color alone */
import type { TargetStatus } from '~/types/api'

const props = withDefaults(defineProps<{ status: TargetStatus; size?: 'xs' | 'sm' | 'md' }>(), {
  size: 'sm',
})
const style = computed(() => TARGET_STATUS[props.status])
</script>

<template>
  <UBadge
    :color="style.color"
    variant="subtle"
    :size="size"
    :icon="style.icon"
    :label="style.label"
    class="whitespace-nowrap"
  />
</template>
