<script setup lang="ts">
withDefaults(
  defineProps<{
    title?: string
    message?: string | null
    retrying?: boolean
    compact?: boolean
  }>(),
  {
    title: 'Couldn’t load this data',
    message: 'The request failed. Check your connection and try again.',
    retrying: false,
    compact: false,
  },
)

const emit = defineEmits<{ retry: [] }>()
</script>

<template>
  <div
    role="alert"
    class="flex flex-col items-center justify-center text-center gap-2"
    :class="compact ? 'py-6 px-4' : 'py-12 px-6'"
  >
    <div class="flex items-center justify-center size-10 rounded-full bg-error/10 text-error">
      <UIcon name="i-lucide-cloud-alert" class="size-5" />
    </div>
    <p class="text-sm font-medium text-highlighted">{{ title }}</p>
    <p v-if="message" class="text-sm text-muted max-w-sm">{{ message }}</p>
    <UButton
      class="mt-2"
      color="neutral"
      variant="outline"
      size="sm"
      icon="i-lucide-rotate-cw"
      label="Try again"
      :loading="retrying"
      @click="emit('retry')"
    />
  </div>
</template>
