<script setup lang="ts">
/**
 * Edit a month's targets: one input per metric and period, the monthly total (sum for additive
 * metrics, weighted ratio for ACOS / TACoS) and an optional reason stored with every change.
 * Ratios are typed as percentages and sent as fractions.
 */
import type { TargetMetricDef, TargetPlanResponse, TargetValueInput } from '~/types/api'
import { monthlyTarget } from '#shared/utils/targets'

const props = defineProps<{ data: TargetPlanResponse; month: string }>()
const emit = defineEmits<{ saved: [] }>()

const filters = useFiltersStore()
const toast = useToast()
const actions = useTargetActions()

const k = (period: number, metric: string) => `${period}|${metric}`
/** Saved values as the inputs show them (ratios in percent) */
function initial(): Record<string, string> {
  const out: Record<string, string> = {}
  for (const t of props.data.plan?.targets ?? []) {
    const def = props.data.metrics.find((m) => m.key === t.metric)
    out[k(t.period, t.metric)] = String(
      def?.kind === 'ratio' ? +(t.value * 100).toFixed(2) : t.value,
    )
  }
  return out
}

const draft = ref<Record<string, string | number>>({})
const notes = ref('')
const reason = ref('')
watch(
  () => props.data,
  () => {
    draft.value = initial()
    notes.value = props.data.plan?.notes ?? ''
    reason.value = ''
  },
  { immediate: true },
)

/** Number inputs hand back numbers once edited, strings until then: compare as text */
const text = (raw: string | number | null | undefined): string =>
  raw === undefined || raw === null ? '' : String(raw).trim()

const toValue_ = (def: TargetMetricDef, raw: string | number | undefined): number | null => {
  if (text(raw) === '') return null
  const n = Number(raw)
  if (!Number.isFinite(n)) return null
  return def.kind === 'ratio' ? n / 100 : n
}

const errors = computed(() => {
  const out: Record<string, string> = {}
  for (const def of props.data.metrics) {
    for (const p of props.data.periods) {
      const raw = draft.value[k(p.number, def.key)]
      if (text(raw) === '') continue
      const n = Number(raw)
      if (!Number.isFinite(n)) out[k(p.number, def.key)] = 'Enter a number'
      else if (def.kind === 'ratio' && (n <= 0 || n > 1000))
        out[k(p.number, def.key)] = 'Above 0% and at most 1000%'
      else if (def.kind !== 'ratio' && n < 0 && def.key !== 'netProfit')
        out[k(p.number, def.key)] = 'Cannot be negative'
    }
  }
  return out
})

const changes = computed<TargetValueInput[]>(() => {
  const before = initial()
  const out: TargetValueInput[] = []
  for (const def of props.data.metrics) {
    for (const p of props.data.periods) {
      const key = k(p.number, def.key)
      const a = toValue_(def, before[key])
      const b = toValue_(def, draft.value[key])
      if (a !== b) out.push({ period: p.number, metric: def.key, value: b })
    }
  }
  return out
})
const notesChanged = computed(() => notes.value !== (props.data.plan?.notes ?? ''))
const dirty = computed(() => changes.value.length > 0 || notesChanged.value)
const valid = computed(() => Object.keys(errors.value).length === 0)

function monthly(def: TargetMetricDef) {
  const v = monthlyTarget(def, props.data.periods, (period, metric) => {
    const d = props.data.metrics.find((m) => m.key === metric)
    return d ? toValue_(d, draft.value[k(period, metric)]) : null
  })
  return formatTargetValue(def, v, props.data.currency)
}

const saving = ref(false)
async function save() {
  if (!valid.value || !dirty.value) return
  saving.value = true
  try {
    if (props.data.plan) {
      await actions.update(props.data.plan.id, {
        targets: changes.value,
        ...(notesChanged.value ? { notes: notes.value || null } : {}),
        reason: reason.value || null,
      })
    } else {
      await actions.create({
        marketplace: filters.marketplace,
        month: props.month,
        targets: changes.value.filter((c) => c.value !== null),
        notes: notes.value || null,
        reason: reason.value || null,
      })
    }
    toast.add({
      title: 'Targets saved',
      description: `${changes.value.length} ${changes.value.length === 1 ? 'value' : 'values'} updated; the change history keeps the previous ones.`,
      icon: 'i-lucide-target',
      color: 'success',
    })
    emit('saved')
  } catch (e) {
    toast.add({ title: 'Targets not saved', description: apiError(e).message, color: 'error' })
  } finally {
    saving.value = false
  }
}

function discard() {
  draft.value = initial()
  notes.value = props.data.plan?.notes ?? ''
}

const prorate = ref(true)
const copying = ref(false)
async function copyPrevious() {
  copying.value = true
  try {
    await actions.copy({
      marketplace: filters.marketplace,
      month: props.month,
      prorate: prorate.value,
    })
    toast.add({
      title: `Copied from ${monthLabel(props.data.previousMonth.month)}`,
      icon: 'i-lucide-copy',
      color: 'success',
    })
    emit('saved')
  } catch (e) {
    toast.add({ title: 'Nothing copied', description: apiError(e).message, color: 'error' })
  } finally {
    copying.value = false
  }
}

const canCopy = computed(
  () =>
    props.data.canEdit && props.data.previousMonth.hasTargets && !props.data.plan?.targets.length,
)
const unit = (def: TargetMetricDef) =>
  def.kind === 'ratio' ? '%' : def.kind === 'money' ? props.data.currency : ''
</script>

<template>
  <SectionCard
    :title="`Targets for ${monthLabel(month)}`"
    :description="`${scopeLabel(filters.marketplace)} · ${data.currency} · ACOS and TACoS are ceilings (lower is better); monthly ratios are weighted, not summed`"
    flush
  >
    <template v-if="canCopy" #actions>
      <UCheckbox v-model="prorate" label="Prorate by period length" />
      <UButton
        icon="i-lucide-copy"
        color="neutral"
        variant="outline"
        size="sm"
        :loading="copying"
        :label="`Copy from ${monthLabel(data.previousMonth.month)}`"
        @click="copyPrevious"
      />
    </template>

    <UAlert
      v-if="!data.canEdit"
      class="m-4"
      color="neutral"
      variant="subtle"
      icon="i-lucide-eye"
      title="View only"
      description="Your role can see targets but not change them."
    />

    <div class="overflow-x-auto">
      <table class="w-full text-sm">
        <caption class="sr-only">
          Targets by metric and period
        </caption>
        <thead>
          <tr class="text-xs text-muted border-b border-default">
            <th scope="col" class="text-left font-medium py-2 px-4">Metric</th>
            <th
              v-for="p in data.periods"
              :key="p.number"
              scope="col"
              class="text-left font-medium py-2 px-3"
            >
              Period {{ p.number }}
              <span class="block font-normal text-dimmed num"
                >{{ formatPeriod(p.start, p.end) }} · {{ p.days }}d</span
              >
            </th>
            <th scope="col" class="text-right font-medium py-2 px-4">Monthly</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-default">
          <tr v-for="def in data.metrics" :key="def.key">
            <th
              scope="row"
              class="text-left font-medium text-highlighted py-2.5 px-4 whitespace-nowrap"
            >
              {{ def.label }}
              <span class="block text-xs font-normal text-muted">
                {{
                  def.direction === 'lower'
                    ? 'Ceiling, %'
                    : def.direction === 'budget'
                      ? 'Budget'
                      : def.kind === 'money'
                        ? 'Amount'
                        : 'Count'
                }}
              </span>
            </th>
            <td v-for="p in data.periods" :key="p.number" class="py-2 px-3 align-top">
              <UInput
                v-model="draft[k(p.number, def.key)]"
                type="number"
                inputmode="decimal"
                :step="def.kind === 'ratio' ? 0.5 : def.kind === 'count' ? 10 : 100"
                :disabled="!data.canEdit"
                :color="errors[k(p.number, def.key)] ? 'error' : undefined"
                :highlight="!!errors[k(p.number, def.key)]"
                placeholder="—"
                class="w-36"
                :aria-label="`${def.label}, period ${p.number}`"
                :aria-invalid="!!errors[k(p.number, def.key)]"
              >
                <template v-if="unit(def)" #trailing>
                  <span class="text-xs text-dimmed">{{ unit(def) }}</span>
                </template>
              </UInput>
              <p v-if="errors[k(p.number, def.key)]" class="mt-1 text-xs text-error">
                {{ errors[k(p.number, def.key)] }}
              </p>
            </td>
            <td class="py-2.5 px-4 text-right num font-medium text-highlighted whitespace-nowrap">
              {{ monthly(def) }}
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <div v-if="data.canEdit" class="grid gap-4 md:grid-cols-2 p-4 border-t border-default">
      <UFormField label="Plan notes" hint="Optional">
        <UTextarea
          v-model="notes"
          :rows="2"
          :maxlength="5000"
          class="w-full"
          placeholder="Assumptions, promotions, stock limits…"
        />
      </UFormField>
      <UFormField label="Reason for this change" hint="Stored in the history">
        <UInput
          v-model="reason"
          :maxlength="500"
          class="w-full"
          placeholder="e.g. Black Friday promo added"
        />
      </UFormField>
    </div>

    <template v-if="data.canEdit" #footer>
      <div class="flex flex-wrap items-center justify-end gap-2">
        <span v-if="dirty" class="me-auto text-xs text-(--metric-warning)">
          {{ changes.length }} unsaved {{ changes.length === 1 ? 'change' : 'changes'
          }}{{ notesChanged ? ' and notes' : '' }}
        </span>
        <span
          v-if="data.plan?.updatedAt"
          class="me-auto text-xs text-muted"
          :class="dirty ? 'hidden' : ''"
        >
          Last changed by {{ data.plan.updatedBy ?? 'someone' }}
          {{ formatRelative(data.plan.updatedAt) }}
        </span>
        <UButton
          color="neutral"
          variant="ghost"
          label="Discard"
          :disabled="!dirty || saving"
          @click="discard"
        />
        <UButton
          icon="i-lucide-save"
          :label="data.plan ? 'Save targets' : 'Create plan'"
          :loading="saving"
          :disabled="!dirty || !valid"
          @click="save"
        />
      </div>
    </template>
  </SectionCard>
</template>
