<script setup lang="ts">
import type { NotificationPrefs } from '~/types/api'

const props = defineProps<{ prefs: NotificationPrefs }>()

const toast = useToast()
const { saveNotifications } = useSettingsActions()

const clone = (p: NotificationPrefs): NotificationPrefs => JSON.parse(JSON.stringify(p))
const form = ref<NotificationPrefs>(clone(props.prefs))
watch(
  () => props.prefs,
  (p) => (form.value = clone(p)),
)
const dirty = computed(() => JSON.stringify(form.value) !== JSON.stringify(props.prefs))
const saving = ref(false)

const CHANNELS: Array<{ key: keyof NotificationPrefs['channels']; label: string; icon: string }> = [
  { key: 'email', label: 'Email', icon: 'i-lucide-mail' },
  { key: 'slack', label: 'Slack', icon: 'i-lucide-hash' },
  { key: 'clickup', label: 'ClickUp', icon: 'i-lucide-list-checks' },
]
const EVENTS: Array<{ key: keyof NotificationPrefs['events']; label: string; help: string }> = [
  {
    key: 'critical_alerts',
    label: 'Critical alerts',
    help: 'Stockouts, suppressions, account health',
  },
  { key: 'review_ready', label: 'Review ready for approval', help: 'A section moves to In review' },
  { key: 'review_approved', label: 'Review approved', help: 'A section is approved and locked' },
  { key: 'sync_errors', label: 'Data sync errors', help: 'A connection fails or data is late' },
  { key: 'mentions', label: 'Mentions', help: 'Someone @mentions you in a comment' },
]
const DIGESTS = [
  { value: 'none', label: 'No digest' },
  { value: 'daily', label: 'Daily at 9:00' },
  { value: 'weekly', label: 'Weekly on Thursday' },
]

async function save() {
  saving.value = true
  try {
    await saveNotifications(form.value)
    toast.add({
      title: 'Notification settings saved',
      icon: 'i-lucide-bell-ring',
      color: 'success',
      duration: 2000,
    })
  } catch (e) {
    toast.add({ title: 'Not saved', description: friendlyError(e), color: 'error' })
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <SectionCard title="Notifications" description="Where and when you hear about things">
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-8">
      <fieldset class="flex flex-col gap-3">
        <legend class="text-sm font-semibold text-highlighted mb-2">Channels</legend>
        <USwitch
          v-for="c in CHANNELS"
          :key="c.key"
          v-model="form.channels[c.key]"
          :label="c.label"
        />
        <UFormField label="Digest" class="mt-2">
          <USelect v-model="form.digest" :items="DIGESTS" value-key="value" class="w-56" />
        </UFormField>
      </fieldset>
      <fieldset class="flex flex-col gap-3">
        <legend class="text-sm font-semibold text-highlighted mb-2">Notify me about</legend>
        <USwitch
          v-for="e in EVENTS"
          :key="e.key"
          v-model="form.events[e.key]"
          :label="e.label"
          :description="e.help"
        />
      </fieldset>
    </div>
    <template #footer>
      <div class="flex justify-end">
        <UButton
          size="sm"
          label="Save notifications"
          :loading="saving"
          :disabled="!dirty"
          @click="save"
        />
      </div>
    </template>
  </SectionCard>
</template>
