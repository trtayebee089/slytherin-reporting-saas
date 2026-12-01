<script setup lang="ts">
/** The feedback column of the breakdown grid: both sides' text (clamped) and a button to open it */
import type { TargetFeedbackSlot } from '~/types/api'

defineProps<{ entry: TargetFeedbackSlot | null }>()
defineEmits<{ open: [] }>()
</script>

<template>
  <div class="flex flex-col gap-2 text-xs">
    <div v-if="entry?.team">
      <p class="font-semibold text-highlighted">BD Team</p>
      <p class="text-default whitespace-pre-line line-clamp-6">{{ entry.team.body }}</p>
    </div>
    <div v-if="entry?.client">
      <p class="font-semibold text-highlighted">Client</p>
      <p class="text-default whitespace-pre-line line-clamp-6">{{ entry.client.body }}</p>
    </div>
    <UButton
      size="xs"
      color="neutral"
      variant="outline"
      class="self-start"
      :icon="entry ? 'i-lucide-message-square-text' : 'i-lucide-message-square-plus'"
      :label="entry ? 'Open feedback' : 'Add feedback'"
      @click="$emit('open')"
    />
  </div>
</template>
