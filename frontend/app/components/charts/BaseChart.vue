<script setup lang="ts">
/**
 * The single ECharts wrapper. Renders on the client only (skeleton during SSR and while the
 * echarts bundle loads), resizes with its container, and is labelled for screen readers.
 */
import type { EChartsOption } from 'echarts'

const props = withDefaults(
  defineProps<{
    option: EChartsOption
    /** CSS height, e.g. 280 or '100%' */
    height?: number | string
    /** Accessible summary of what the chart shows (read by screen readers) */
    summary: string
    loading?: boolean
  }>(),
  { height: 280, loading: false },
)

const emit = defineEmits<{ click: [params: unknown] }>()

const VChart = defineAsyncComponent(async () => {
  await import('~/utils/echarts')
  return (await import('vue-echarts')).default
})

// Register for the Export menu (PNG of charts). The rendered canvas is read directly:
// the async component wrapper does not expose vue-echarts' instance methods.
const root = useTemplateRef<HTMLElement>('root')
registerChart({
  id: useId(),
  title: () => sectionTitle(root.value, props.summary),
  toDataURL: () => root.value?.querySelector('canvas')?.toDataURL('image/png'),
})

const style = computed(() => ({
  height: typeof props.height === 'number' ? `${props.height}px` : props.height,
}))
</script>

<template>
  <div ref="root" class="relative w-full" :style="style" role="img" :aria-label="summary">
    <ClientOnly>
      <VChart
        ref="chart"
        :option="option"
        autoresize
        class="!h-full !w-full"
        @click="emit('click', $event)"
      />
      <template #fallback>
        <USkeleton class="h-full w-full rounded-md" />
      </template>
    </ClientOnly>
    <div
      v-if="loading"
      class="absolute inset-0 grid place-items-center bg-default/60 backdrop-blur-[1px] rounded-md"
    >
      <UIcon name="i-lucide-loader-circle" class="size-5 animate-spin text-muted" />
    </div>
  </div>
</template>
