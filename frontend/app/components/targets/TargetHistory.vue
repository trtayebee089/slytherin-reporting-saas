<script setup lang="ts">
/** A plan's change log (previous → new value, who, when, why) and its notes */
import type { TargetMetricDef, TargetPlan } from '~/types/api'

const props = defineProps<{ plan: TargetPlan; metrics: TargetMetricDef[]; canEdit: boolean }>()

const toast = useToast()
const actions = useTargetActions()
const { data, pending, error, refresh } = useTargetHistory(() => props.plan.id)
watch(
  () => props.plan.updatedAt,
  () => refresh(),
)

const defOf = (key: string | null) => props.metrics.find((m) => m.key === key)
const fmt = (key: string | null, v: number | null) => {
  const def = defOf(key)
  return def && v !== null ? formatTargetValue(def, v, props.plan.currency) : '—'
}
const ACTION_LABEL = {
  plan_created: 'Plan created',
  created: 'Target set',
  updated: 'Target changed',
  removed: 'Target removed',
  copied: 'Copied',
} as const

const body = ref('')
const period = ref<number | undefined>(undefined)
const metric = ref<TargetMetricDef['key'] | undefined>(undefined)
const saving = ref(false)
const periodItems = computed(() => [
  { label: 'Whole month', value: undefined },
  ...props.plan.periods.map((p) => ({ label: `Period ${p.number}`, value: p.number })),
])
const metricItems = computed(() => [
  { label: 'Any metric', value: undefined },
  ...props.metrics.map((m) => ({ label: m.label, value: m.key })),
])

async function addNote() {
  if (!body.value.trim()) return
  saving.value = true
  try {
    await actions.addNote(props.plan.id, {
      body: body.value.trim(),
      period: period.value ?? null,
      metric: metric.value ?? null,
    })
    body.value = ''
    await refresh()
  } catch (e) {
    toast.add({ title: 'Note not added', description: apiError(e).message, color: 'error' })
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div class="grid grid-cols-1 xl:grid-cols-5 gap-4">
    <SectionCard
      class="xl:col-span-3"
      title="Change history"
      description="Every target change with the previous value. Actual performance data is never changed."
      skeleton="list"
      :loading="pending"
      :error="error"
      :empty="!data?.changes.length"
      empty-title="No changes yet"
      empty-description="Changes appear here once targets are saved."
      @retry="refresh()"
    >
      <ol class="flex flex-col divide-y divide-default -my-2">
        <li v-for="c in data?.changes" :key="c.id" class="py-2.5 flex flex-col gap-0.5">
          <p class="text-sm text-highlighted">
            <span class="font-medium">{{ ACTION_LABEL[c.action] }}</span>
            <template v-if="c.metric">
              · {{ defOf(c.metric)?.label ?? c.metric
              }}<template v-if="c.period">, period {{ c.period }}</template>
            </template>
            <span v-if="c.action !== 'plan_created'" class="num">
              :
              <span v-if="c.oldValue !== null" class="text-muted line-through">{{
                fmt(c.metric, c.oldValue)
              }}</span>
              <template v-if="c.oldValue !== null && c.newValue !== null"> → </template>
              <span v-if="c.newValue !== null" class="font-medium">{{
                fmt(c.metric, c.newValue)
              }}</span>
            </span>
          </p>
          <p class="text-xs text-muted">
            {{ c.user }} ·
            <time v-if="c.at" :datetime="c.at" :title="formatDate(c.at, 'MMM D, YYYY h:mm A')">{{
              formatRelative(c.at)
            }}</time>
            <template v-if="c.reason"> · “{{ c.reason }}”</template>
          </p>
        </li>
      </ol>
    </SectionCard>

    <SectionCard
      class="xl:col-span-2"
      title="Notes"
      description="Context for the team: promotions, stock limits, assumptions"
      skeleton="list"
      :loading="pending"
      :error="error"
      :empty="false"
      @retry="refresh()"
    >
      <form v-if="canEdit" class="flex flex-col gap-2 mb-4" @submit.prevent="addNote">
        <UTextarea
          v-model="body"
          :rows="2"
          :maxlength="2000"
          placeholder="Add a note…"
          aria-label="Note"
          class="w-full"
        />
        <div class="flex flex-wrap gap-2">
          <USelect
            v-model="period"
            :items="periodItems"
            size="sm"
            class="w-36"
            aria-label="Note period"
          />
          <USelect
            v-model="metric"
            :items="metricItems"
            size="sm"
            class="w-40"
            aria-label="Note metric"
          />
          <UButton
            type="submit"
            size="sm"
            label="Add note"
            icon="i-lucide-message-square-plus"
            :loading="saving"
            :disabled="!body.trim()"
            class="ms-auto"
          />
        </div>
      </form>
      <p v-if="!data?.notes.length" class="text-sm text-muted">No notes yet.</p>
      <ul class="flex flex-col gap-3">
        <li v-for="n in data?.notes" :key="n.id" class="rounded-md bg-elevated/50 p-3">
          <p class="text-sm text-highlighted whitespace-pre-line">{{ n.body }}</p>
          <p class="mt-1 text-xs text-muted">
            {{ n.user }}<template v-if="n.at"> · {{ formatRelative(n.at) }}</template>
            <template v-if="n.period"> · Period {{ n.period }}</template>
            <template v-if="n.metric"> · {{ defOf(n.metric)?.label ?? n.metric }}</template>
          </p>
        </li>
      </ul>
    </SectionCard>
  </div>
</template>
