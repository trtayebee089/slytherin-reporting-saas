<script setup lang="ts">
/** Monthly targets per marketplace: sales (local currency), margin %, TACoS ceiling %. */
import type { MonthlyGoal } from '~/types/api'

const props = defineProps<{ goals: MonthlyGoal[] }>()
const emit = defineEmits<{ saved: [] }>()

const toast = useToast()
const canEdit = useCan('settings.goals')
const { saveGoals } = useSettingsActions()

const draft = ref<MonthlyGoal[]>([])
watch(
  () => props.goals,
  (g) => (draft.value = g.map((x) => ({ ...x }))),
  { immediate: true },
)

const months = computed(() => [...new Set(draft.value.map((g) => g.month))].sort())
const month = ref<string>('')
watch(
  months,
  (m) => {
    if (!m.includes(month.value)) month.value = m[0] ?? ''
  },
  { immediate: true },
)

const rows = computed(() => draft.value.filter((g) => g.month === month.value))
const dirty = computed(() => JSON.stringify(draft.value) !== JSON.stringify(props.goals))
const saving = ref(false)

// Percent fields are edited as whole numbers
const pct = (g: MonthlyGoal, key: 'marginTarget' | 'tacosCeiling') => ({
  get: () => +(g[key] * 100).toFixed(1),
  set: (v: number) => (g[key] = (Number(v) || 0) / 100),
})

async function save() {
  saving.value = true
  try {
    await saveGoals(draft.value)
    toast.add({
      title: 'Goals saved',
      description: 'Goal pacing on the Overview uses these targets.',
      icon: 'i-lucide-target',
      color: 'success',
    })
    emit('saved')
  } catch (e) {
    toast.add({ title: 'Goals not saved', description: friendlyError(e), color: 'error' })
  } finally {
    saving.value = false
  }
}

function reset() {
  draft.value = props.goals.map((x) => ({ ...x }))
}
</script>

<template>
  <SectionCard title="Monthly goals" description="Targets per marketplace in local currency">
    <template #actions>
      <UFieldGroup size="sm" role="radiogroup" aria-label="Month">
        <UButton
          v-for="m in months"
          :key="m"
          :label="formatDate(`${m}-01`, 'MMM YYYY')"
          color="neutral"
          :variant="month === m ? 'solid' : 'outline'"
          role="radio"
          :aria-checked="month === m"
          @click="month = m"
        />
      </UFieldGroup>
    </template>

    <div class="overflow-x-auto">
      <table class="w-full text-sm">
        <thead>
          <tr class="text-xs text-muted">
            <th scope="col" class="text-left font-medium py-2 pr-4">Marketplace</th>
            <th scope="col" class="text-left font-medium py-2 pr-4">Sales target</th>
            <th scope="col" class="text-left font-medium py-2 pr-4">Margin target</th>
            <th scope="col" class="text-left font-medium py-2">TACoS ceiling</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-default">
          <tr v-for="g in rows" :key="g.marketplace">
            <th
              scope="row"
              class="py-2.5 pr-4 text-left font-medium text-highlighted whitespace-nowrap"
            >
              <span class="inline-flex items-center gap-2"
                ><MarketplaceFlag :code="g.marketplace" />{{ g.marketplace }}</span
              >
            </th>
            <td class="py-2.5 pr-4">
              <UInput
                v-model.number="g.salesTarget"
                type="number"
                min="0"
                step="1000"
                :disabled="!canEdit"
                class="w-44"
                :aria-label="`${g.marketplace} sales target`"
              >
                <template #trailing
                  ><span class="text-xs text-dimmed">{{ g.currency }}</span></template
                >
              </UInput>
            </td>
            <td class="py-2.5 pr-4">
              <UInput
                :model-value="pct(g, 'marginTarget').get()"
                type="number"
                step="0.5"
                :disabled="!canEdit"
                class="w-28"
                :aria-label="`${g.marketplace} margin target percent`"
                @update:model-value="(v) => pct(g, 'marginTarget').set(Number(v))"
              >
                <template #trailing><span class="text-xs text-dimmed">%</span></template>
              </UInput>
            </td>
            <td class="py-2.5">
              <UInput
                :model-value="pct(g, 'tacosCeiling').get()"
                type="number"
                step="0.5"
                :disabled="!canEdit"
                class="w-28"
                :aria-label="`${g.marketplace} TACoS ceiling percent`"
                @update:model-value="(v) => pct(g, 'tacosCeiling').set(Number(v))"
              >
                <template #trailing><span class="text-xs text-dimmed">%</span></template>
              </UInput>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <template v-if="canEdit" #footer>
      <div class="flex items-center justify-end gap-2">
        <span v-if="dirty" class="me-auto text-xs text-(--metric-warning)">Unsaved changes</span>
        <UButton
          color="neutral"
          variant="ghost"
          size="sm"
          label="Discard"
          :disabled="!dirty"
          @click="reset"
        />
        <UButton size="sm" label="Save goals" :loading="saving" :disabled="!dirty" @click="save" />
      </div>
    </template>
  </SectionCard>
</template>
