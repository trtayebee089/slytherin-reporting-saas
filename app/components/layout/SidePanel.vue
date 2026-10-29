<script setup lang="ts">
/**
 * Right-hand drawer for details (product drawer, alert detail, comments, version history).
 * Full width on phones, fixed width from `sm` up.
 */
const open = defineModel<boolean>('open', { default: false })

withDefaults(
  defineProps<{
    title: string
    description?: string
    size?: 'sm' | 'md' | 'lg' | 'xl'
  }>(),
  { description: undefined, size: 'md' },
)

const WIDTH = { sm: 'sm:max-w-sm', md: 'sm:max-w-lg', lg: 'sm:max-w-2xl', xl: 'sm:max-w-4xl' }
</script>

<template>
  <USlideover
    v-model:open="open"
    side="right"
    :title="title"
    :description="description"
    :ui="{ content: `w-full ${WIDTH[size]}`, body: 'flex flex-col gap-5' }"
  >
    <template v-if="$slots.actions" #actions>
      <slot name="actions" />
    </template>
    <template #body>
      <slot />
    </template>
    <template v-if="$slots.footer" #footer>
      <div class="flex w-full items-center justify-end gap-2">
        <slot name="footer" />
      </div>
    </template>
  </USlideover>
</template>
