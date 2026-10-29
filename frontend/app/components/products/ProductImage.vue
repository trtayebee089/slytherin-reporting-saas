<script setup lang="ts">
/**
 * Product image, or a category-coloured placeholder until real images come from the catalog.
 */
const props = withDefaults(
  defineProps<{
    src?: string | null
    category: string
    title: string
    size?: 'xs' | 'sm' | 'md' | 'lg' | 'fill'
  }>(),
  { src: null, size: 'md' },
)

const STYLE: Record<string, { icon: string; tint: string }> = {
  resin: { icon: 'i-lucide-droplets', tint: 'bg-sky-500/10 text-sky-600 dark:text-sky-400' },
  adhesive: {
    icon: 'i-lucide-paperclip',
    tint: 'bg-amber-500/10 text-amber-600 dark:text-amber-400',
  },
  pigment: { icon: 'i-lucide-palette', tint: 'bg-rose-500/10 text-rose-600 dark:text-rose-400' },
  mold: { icon: 'i-lucide-shapes', tint: 'bg-violet-500/10 text-violet-600 dark:text-violet-400' },
  tool: { icon: 'i-lucide-wrench', tint: 'bg-teal-500/10 text-teal-600 dark:text-teal-400' },
}
const style = computed(
  () => STYLE[props.category] ?? { icon: 'i-lucide-package', tint: 'bg-elevated text-muted' },
)

const SIZE = {
  xs: 'size-8 rounded-md',
  sm: 'size-10 rounded-md',
  md: 'size-16 rounded-lg',
  lg: 'size-28 rounded-xl',
  fill: 'w-full aspect-[16/9] rounded-lg',
}
const ICON = { xs: 'size-4', sm: 'size-5', md: 'size-7', lg: 'size-12', fill: 'size-12' }
</script>

<template>
  <img
    v-if="src"
    :src="src"
    :alt="title"
    :class="SIZE[size]"
    class="shrink-0 object-cover bg-elevated"
    loading="lazy"
  />
  <div
    v-else
    :class="[SIZE[size], style.tint]"
    class="shrink-0 grid place-items-center"
    role="img"
    :aria-label="`${title} (no image)`"
  >
    <UIcon :name="style.icon" :class="ICON[size]" />
  </div>
</template>
