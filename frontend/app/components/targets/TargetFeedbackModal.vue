<script setup lang="ts">
/**
 * Feedback for one slot of the breakdown (the account or a parent, a period or the month):
 * "BD Team Feedback on Advertising Performance" written by agency staff, and "Client Feedback"
 * written by the client. Everyone sees both; each user edits only their own side.
 */
import type { TargetFeedbackSide, TargetFeedbackSlot } from '~/types/api'

const props = defineProps<{
  /** e.g. "Account · 1st 10 Days (Nov 1 – Nov 10)" */
  title: string
  parent: string | null
  period: number | null
  entry: TargetFeedbackSlot | null
  side: TargetFeedbackSide
  marketplace: string
  month: string
}>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ saved: [] }>()

const actions = useTargetActions()
const toast = useToast()

const SIDES: { key: TargetFeedbackSide; label: string; hint: string; icon: string }[] = [
  {
    key: 'team',
    label: 'BD Team Feedback on Advertising Performance',
    hint: 'Written by the agency team',
    icon: 'i-lucide-megaphone',
  },
  {
    key: 'client',
    label: 'Client Feedback',
    hint: 'Written by the client',
    icon: 'i-lucide-message-circle',
  },
]

const text = ref('')
watch(open, (v) => {
  if (v) text.value = props.entry?.[props.side]?.body ?? ''
})
const original = computed(() => props.entry?.[props.side]?.body ?? '')
const busy = ref(false)

async function save() {
  busy.value = true
  try {
    await actions.saveFeedback({
      marketplace: props.marketplace as never,
      month: props.month,
      parent: props.parent,
      period: props.period,
      body: text.value,
    })
    toast.add({
      title: text.value.trim() ? 'Feedback saved' : 'Feedback removed',
      color: 'success',
      icon: 'i-lucide-check',
    })
    emit('saved')
    open.value = false
  } catch (e) {
    toast.add({ title: apiError(e).message, color: 'error', icon: 'i-lucide-circle-alert' })
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <UModal
    v-model:open="open"
    title="Feedback"
    :description="title"
    :ui="{ content: 'sm:max-w-2xl' }"
  >
    <template #body>
      <div class="flex flex-col gap-5">
        <section v-for="s in SIDES" :key="s.key" class="flex flex-col gap-2">
          <div class="flex items-center gap-2">
            <UIcon :name="s.icon" class="size-4 text-muted" />
            <h3 class="text-sm font-semibold text-highlighted">{{ s.label }}</h3>
            <UBadge
              v-if="s.key === side"
              size="sm"
              color="primary"
              variant="subtle"
              label="Your side"
            />
          </div>
          <UTextarea
            v-if="s.key === side"
            v-model="text"
            :rows="7"
            autoresize
            :maxlength="5000"
            class="w-full"
            :placeholder="
              s.key === 'team'
                ? 'What happened with advertising, why, and what you are doing next…'
                : 'Your comments on this period…'
            "
            :aria-label="s.label"
          />
          <div
            v-else
            class="rounded-md border border-default bg-elevated/40 p-3 text-sm whitespace-pre-line min-h-12"
            :class="entry?.[s.key] ? 'text-default' : 'text-dimmed italic'"
          >
            {{ entry?.[s.key]?.body ?? 'No feedback yet.' }}
          </div>
          <p class="text-xs text-muted">
            <template v-if="entry?.[s.key]"
              >{{ entry[s.key]!.by }} ·
              {{ entry[s.key]!.at ? formatRelative(entry[s.key]!.at!) : '' }}</template
            >
            <template v-else>{{ s.hint }}</template>
          </p>
        </section>
      </div>
    </template>
    <template #footer>
      <div class="flex w-full justify-end gap-2">
        <UButton color="neutral" variant="ghost" label="Close" @click="open = false" />
        <UButton
          icon="i-lucide-save"
          label="Save my feedback"
          :loading="busy"
          :disabled="text.trim() === original.trim()"
          @click="save"
        />
      </div>
    </template>
  </UModal>
</template>
