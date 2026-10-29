<script setup lang="ts">
/**
 * "Create ClickUp task" (UI only). Prefills a task from the selected items; submitting shows a
 * confirmation. TODO(backend): POST /integrations/clickup/tasks once the integration exists.
 */
const open = defineModel<boolean>('open', { default: false })

const props = defineProps<{
  title: string
  description: string
}>()

const toast = useToast()
const { data: members } = useTeamMembers()

const form = reactive({
  title: '',
  description: '',
  assignee: '',
  priority: 'normal' as 'urgent' | 'high' | 'normal' | 'low',
  due: dayjs().add(2, 'day').format('YYYY-MM-DD'),
})
const saving = ref(false)

watch(open, (o) => {
  if (o) Object.assign(form, { title: props.title, description: props.description })
})

const PRIORITIES = [
  { value: 'urgent', label: 'Urgent' },
  { value: 'high', label: 'High' },
  { value: 'normal', label: 'Normal' },
  { value: 'low', label: 'Low' },
]

async function create() {
  saving.value = true
  await new Promise((r) => setTimeout(r, 500))
  saving.value = false
  open.value = false
  toast.add({
    title: 'ClickUp task created',
    description: `“${form.title}”${form.assignee ? ` assigned to ${form.assignee}` : ''} (demo, not sent)`,
    icon: 'i-lucide-list-checks',
    color: 'success',
  })
}
</script>

<template>
  <UModal
    v-model:open="open"
    title="Create ClickUp task"
    description="Adds a task to the team’s review list."
    :ui="{ content: 'sm:max-w-lg' }"
  >
    <template #body>
      <form id="clickup-task" class="flex flex-col gap-4" @submit.prevent="create">
        <UFormField label="Title" required>
          <UInput v-model="form.title" class="w-full" />
        </UFormField>
        <UFormField label="Description">
          <UTextarea
            v-model="form.description"
            :rows="6"
            :maxrows="8"
            autoresize
            class="w-full font-mono text-xs"
          />
        </UFormField>
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <UFormField label="Assignee">
            <USelect
              v-model="form.assignee"
              :items="(members ?? []).map((m) => m.name)"
              placeholder="Unassigned"
              class="w-full"
            />
          </UFormField>
          <UFormField label="Priority">
            <USelect v-model="form.priority" :items="PRIORITIES" value-key="value" class="w-full" />
          </UFormField>
          <UFormField label="Due">
            <UInput v-model="form.due" type="date" class="w-full" />
          </UFormField>
        </div>
      </form>
    </template>
    <template #footer>
      <div class="flex w-full justify-end gap-2">
        <UButton color="neutral" variant="ghost" label="Cancel" @click="open = false" />
        <UButton
          type="submit"
          form="clickup-task"
          icon="i-lucide-list-checks"
          label="Create task"
          :loading="saving"
          :disabled="!form.title.trim()"
        />
      </div>
    </template>
  </UModal>
</template>
