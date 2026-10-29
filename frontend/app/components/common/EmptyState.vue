<script setup lang="ts">
withDefaults(
  defineProps<{
    title: string
    description?: string
    icon?: string
  }>(),
  { icon: 'i-lucide-inbox', description: undefined },
)
</script>

<template>
  <div class="flex flex-col items-center justify-center text-center gap-2 py-12 px-6">
    <div class="flex items-center justify-center size-10 rounded-full bg-elevated text-muted">
      <UIcon :name="icon" class="size-5" />
    </div>
    <p class="text-sm font-medium text-highlighted">{{ title }}</p>
    <p v-if="description" class="text-sm text-muted max-w-sm">{{ description }}</p>
    <div v-if="$slots.default" class="mt-2">
      <slot />
    </div>
  </div>
</template>
