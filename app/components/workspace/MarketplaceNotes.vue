<script setup lang="ts">
/** Running notes per marketplace (context the team needs every Thursday). */
import type { MarketplaceCode, MarketplaceNote } from '~/types/api'

const props = defineProps<{ notes: MarketplaceNote[] }>()

const toast = useToast()
const canEdit = useCan('reviews.edit')
const { saveNote } = useWorkspaceActions()

const local = ref<MarketplaceNote[]>([])
watch(
  () => props.notes,
  (n) => (local.value = n.map((x) => ({ ...x }))),
  { immediate: true },
)

const active = ref<MarketplaceCode | undefined>(undefined)
watch(
  local,
  (n) => {
    if (!n.some((x) => x.marketplace === active.value)) active.value = n[0]?.marketplace
  },
  { immediate: true },
)

const tabs = computed(() =>
  local.value.map((n) => ({ label: n.marketplace, value: n.marketplace })),
)
const note = computed(() => local.value.find((n) => n.marketplace === active.value))
const draft = ref('')
watch(note, (n) => (draft.value = n?.body ?? ''), { immediate: true })
const dirty = computed(() => !!note.value && draft.value !== note.value.body)
const saving = ref(false)

async function save() {
  if (!note.value) return
  saving.value = true
  try {
    const saved = await saveNote(note.value.marketplace, draft.value)
    local.value = local.value.map((n) => (n.marketplace === saved.marketplace ? saved : n))
    toast.add({
      title: `${saved.marketplace} note saved`,
      icon: 'i-lucide-check',
      color: 'success',
      duration: 2000,
    })
  } catch (e) {
    toast.add({ title: 'Note not saved', description: friendlyError(e), color: 'error' })
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-3">
    <UTabs v-model="active" :items="tabs" :content="false" size="xs" variant="pill" />
    <template v-if="note">
      <UTextarea
        v-model="draft"
        :rows="5"
        autoresize
        :maxrows="10"
        :disabled="!canEdit"
        :aria-label="`${note.marketplace} notes`"
        class="w-full"
      />
      <div class="flex items-center justify-between gap-2">
        <span class="text-xs text-muted">
          {{ note.updatedBy }} · {{ formatRelative(note.updatedAt) }}
          <span v-if="dirty" class="text-(--metric-warning)"> · unsaved</span>
        </span>
        <UButton
          v-if="canEdit"
          size="xs"
          label="Save note"
          :disabled="!dirty"
          :loading="saving"
          @click="save"
        />
      </div>
    </template>
  </div>
</template>
