<script setup lang="ts">
/**
 * The Target Planner's active parent list: only these parent ASINs (and their child products)
 * are shown in the parent breakdown. Pasted as one parent per line, ASIN first, an optional name after it.
 * An empty list means every product counts.
 */
import type { ReportParent } from '~/types/api'

const open = defineModel<boolean>('open', { default: false })
const props = defineProps<{ parents: ReportParent[]; canEdit: boolean }>()
const emit = defineEmits<{ saved: [items: ReportParent[]] }>()

const actions = useParentReportActions()
const toast = useToast()
const text = ref('')
const busy = ref(false)
const error = ref('')

watch(open, (v) => {
  if (!v) return
  error.value = ''
  text.value = props.parents.map((p) => (p.title ? `${p.asin}\t${p.title}` : p.asin)).join('\n')
})

const parsed = computed(() => parseParentList(text.value))

async function save() {
  if (parsed.value.invalid.length) {
    error.value = `${plural(parsed.value.invalid.length, 'line')} without a valid ASIN. Fix or remove them first.`
    return
  }
  busy.value = true
  error.value = ''
  try {
    const res = await actions.saveParents(parsed.value.items)
    toast.add({
      title: res.items.length
        ? `${plural(res.items.length, 'active parent')} saved`
        : 'Active parent list cleared',
      description: res.items.length
        ? 'The parent breakdown and forecasts now show only these parents.'
        : 'Every parent is shown again.',
      color: 'success',
      icon: 'i-lucide-check',
    })
    emit('saved', res.items)
    open.value = false
  } catch (e) {
    error.value = apiError(e).message
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <UModal
    v-model:open="open"
    title="Active parent list"
    description="Only these parents are shown in the parent breakdown and forecasts; the account block is their total."
    :ui="{ content: 'sm:max-w-2xl' }"
  >
    <template #body>
      <div class="flex flex-col gap-4">
        <UFormField
          v-if="canEdit"
          label="Parent ASINs"
          description="One parent per line: the parent ASIN, optionally followed by a tab, comma or dash and a name. Products without variations: use their own ASIN. Leave empty to count every product."
        >
          <UTextarea
            v-model="text"
            :rows="12"
            autoresize
            :maxrows="20"
            class="w-full font-mono text-xs"
            placeholder="B0HKMGHCTW	TriAnchor&#10;B0HCVMZT6W	Tie Down Straps"
          />
        </UFormField>
        <p v-if="canEdit" class="text-xs text-muted num">
          {{ plural(parsed.items.length, 'parent') }}
          <span v-if="parsed.invalid.length" class="text-error">
            · {{ plural(parsed.invalid.length, 'invalid line') }}:
            {{ parsed.invalid.slice(0, 3).join(' · ') }}
          </span>
        </p>

        <div v-if="!canEdit">
          <p v-if="!parents.length" class="text-sm text-muted">
            No active parent list: every product counts.
          </p>
          <ul v-else class="flex max-h-80 flex-col gap-1.5 overflow-y-auto text-sm">
            <li v-for="p in parents" :key="p.asin" class="flex gap-3">
              <span class="num shrink-0 text-muted">{{ p.asin }}</span>
              <span class="min-w-0 flex-1 truncate">{{ p.title ?? '—' }}</span>
            </li>
          </ul>
        </div>

        <UAlert
          v-if="error"
          color="error"
          variant="subtle"
          icon="i-lucide-triangle-alert"
          :title="error"
        />
      </div>
    </template>
    <template #footer>
      <div class="flex w-full justify-end gap-2">
        <UButton
          color="neutral"
          variant="ghost"
          :label="canEdit ? 'Cancel' : 'Close'"
          @click="open = false"
        />
        <UButton
          v-if="canEdit"
          icon="i-lucide-save"
          label="Save list"
          :loading="busy"
          @click="save"
        />
      </div>
    </template>
  </UModal>
</template>
