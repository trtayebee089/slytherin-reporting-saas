<script setup lang="ts">
/** Alert rules: what triggers an alert, how bad it is, and where it is sent. */
import type { AlertRule } from '~/types/api'
import type { DataColumn } from '~/utils/table'

const toast = useToast()
const canManage = useCan('alerts.manage')
const { data, pending, error, refresh } = useAlertRules()
const { saveRule } = useAlertActions()

const METRICS: Array<{ value: AlertRule['metric']; label: string; format: ValueFormat }> = [
  { value: 'tacos', label: 'TACoS', format: 'percent' },
  { value: 'acos', label: 'ACoS', format: 'percent' },
  { value: 'sales_change', label: 'Sales change (week over week)', format: 'percent' },
  { value: 'days_of_cover', label: 'Days of stock cover', format: 'number' },
  { value: 'buy_box_pct', label: 'Buy Box %', format: 'percent' },
  { value: 'rating', label: 'Average rating', format: 'decimal' },
  { value: 'spend_no_sales', label: 'Spend with no sales (14 days)', format: 'money' },
]
const CONDITIONS = [
  { value: 'above', label: 'is above' },
  { value: 'below', label: 'is below' },
  { value: 'drops_by', label: 'drops by' },
  { value: 'rises_by', label: 'rises by' },
]
const CHANNELS = [
  { value: 'slack', label: 'Slack', icon: 'i-lucide-hash' },
  { value: 'clickup', label: 'ClickUp', icon: 'i-lucide-list-checks' },
  { value: 'email', label: 'Email', icon: 'i-lucide-mail' },
]
const SEVERITIES = ['critical', 'high', 'medium', 'low'].map((v) => ({
  value: v,
  label: v[0]!.toUpperCase() + v.slice(1),
}))
const MARKETPLACE_OPTIONS = ['ALL', 'US', 'UK', 'CA', 'AU'].map((v) => ({
  value: v,
  label: v === 'ALL' ? 'All marketplaces' : v,
}))

const metricDef = (m: AlertRule['metric']) => METRICS.find((x) => x.value === m)!
const ruleText = (r: AlertRule) =>
  `${metricDef(r.metric).label} ${CONDITIONS.find((c) => c.value === r.condition)?.label} ${formatValue(r.threshold, metricDef(r.metric).format, { decimals: metricDef(r.metric).format === 'percent' ? 1 : undefined })}`

const columns: DataColumn<AlertRule>[] = [
  { key: 'name', label: 'Rule', format: 'text', width: 'min-w-64' },
  { key: 'marketplace', label: 'Scope', format: 'text' },
  { key: 'channel', label: 'Send to', format: 'text' },
  { key: 'severity', label: 'Severity', format: 'text' },
  { key: 'lastTriggeredAt', label: 'Last triggered', format: 'text' },
  { key: 'enabled', label: 'On', format: 'text', sortable: false },
]

/* Edit form */
const editing = ref<AlertRule | null>(null)
const formOpen = computed({ get: () => !!editing.value, set: (v) => !v && (editing.value = null) })
const saving = ref(false)

function edit(rule: AlertRule) {
  editing.value = { ...rule }
}
function create() {
  editing.value = {
    id: `rule_${Date.now().toString(36)}`,
    name: '',
    metric: 'tacos',
    condition: 'above',
    threshold: 0.165,
    marketplace: 'ALL',
    channel: 'slack',
    severity: 'medium',
    enabled: true,
    lastTriggeredAt: null,
  }
}

// Percent thresholds are edited as whole numbers (16.5) and stored as ratios (0.165)
const isPercent = computed(
  () => editing.value && metricDef(editing.value.metric).format === 'percent',
)
const thresholdInput = computed({
  get: () =>
    editing.value
      ? isPercent.value
        ? +(editing.value.threshold * 100).toFixed(2)
        : editing.value.threshold
      : 0,
  set: (v: number) => {
    if (editing.value) editing.value.threshold = isPercent.value ? v / 100 : v
  },
})

async function persist(rule: AlertRule, message: string) {
  saving.value = true
  try {
    await saveRule(rule)
    await refresh()
    toast.add({ title: message, icon: 'i-lucide-check', color: 'success', duration: 2500 })
    return true
  } catch (e) {
    toast.add({ title: 'Could not save the rule', description: friendlyError(e), color: 'error' })
    return false
  } finally {
    saving.value = false
  }
}

async function submit() {
  if (!editing.value || !editing.value.name.trim()) return
  if (await persist(editing.value, 'Rule saved')) editing.value = null
}

const toggle = (rule: AlertRule, enabled: boolean) =>
  persist({ ...rule, enabled }, enabled ? `“${rule.name}” turned on` : `“${rule.name}” turned off`)
</script>

<template>
  <SectionCard
    title="Alert rules"
    description="Conditions checked after every data sync"
    flush
    skeleton="table"
    :loading="pending"
    :error="error"
    :empty="!data?.length"
    @retry="refresh()"
  >
    <template v-if="canManage" #actions>
      <UButton size="sm" icon="i-lucide-plus" label="New rule" @click="create" />
    </template>
    <DataTable
      :rows="data"
      :columns="columns"
      row-key="id"
      :toolbar="false"
      :clickable="canManage"
      export-name="alert-rules"
      @row-click="edit"
    >
      <template #cell-name="{ row }">
        <span class="flex flex-col">
          <span class="font-medium text-highlighted">{{ row.name }}</span>
          <span class="text-xs text-muted">{{ ruleText(row) }}</span>
        </span>
      </template>
      <template #cell-marketplace="{ row }">
        {{ row.marketplace === 'ALL' ? 'All' : row.marketplace }}
      </template>
      <template #cell-channel="{ row }">
        <span class="inline-flex items-center gap-1.5">
          <UIcon
            :name="CHANNELS.find((c) => c.value === row.channel)!.icon"
            class="size-4 text-muted"
          />
          {{ CHANNELS.find((c) => c.value === row.channel)!.label }}
        </span>
      </template>
      <template #cell-severity="{ row }">
        <SeverityDot :severity="row.severity" show-label />
      </template>
      <template #cell-lastTriggeredAt="{ row }">
        <span class="text-muted">{{
          row.lastTriggeredAt ? formatRelative(row.lastTriggeredAt) : 'Never'
        }}</span>
      </template>
      <template #cell-enabled="{ row }">
        <USwitch
          :model-value="row.enabled"
          :disabled="!canManage"
          :aria-label="`${row.name} enabled`"
          @click.stop
          @update:model-value="(v: boolean) => toggle(row, v)"
        />
      </template>
    </DataTable>

    <UModal
      v-model:open="formOpen"
      :title="editing?.name ? `Edit “${editing.name}”` : 'New alert rule'"
    >
      <template #body>
        <form v-if="editing" id="rule-form" class="flex flex-col gap-4" @submit.prevent="submit">
          <UFormField label="Name" required>
            <UInput
              v-model="editing.name"
              placeholder="e.g. TACoS above ceiling"
              class="w-full"
              autofocus
            />
          </UFormField>
          <div class="grid grid-cols-1 sm:grid-cols-[1fr_auto_8rem] gap-3 items-end">
            <UFormField label="When">
              <USelect v-model="editing.metric" :items="METRICS" value-key="value" class="w-full" />
            </UFormField>
            <UFormField label="Condition">
              <USelect
                v-model="editing.condition"
                :items="CONDITIONS"
                value-key="value"
                class="w-32"
              />
            </UFormField>
            <UFormField :label="isPercent ? 'Threshold (%)' : 'Threshold'">
              <UInput v-model.number="thresholdInput" type="number" step="0.1" class="w-full" />
            </UFormField>
          </div>
          <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
            <UFormField label="Marketplace">
              <USelect
                v-model="editing.marketplace"
                :items="MARKETPLACE_OPTIONS"
                value-key="value"
                class="w-full"
              />
            </UFormField>
            <UFormField label="Severity">
              <USelect
                v-model="editing.severity"
                :items="SEVERITIES"
                value-key="value"
                class="w-full"
              />
            </UFormField>
            <UFormField label="Send to">
              <USelect
                v-model="editing.channel"
                :items="CHANNELS"
                value-key="value"
                class="w-full"
              />
            </UFormField>
          </div>
          <USwitch v-model="editing.enabled" label="Rule is active" />
          <p class="rounded-md bg-elevated px-3 py-2 text-xs text-muted">
            Preview: <span class="text-default">{{ ruleText(editing) }}</span> in
            {{ editing.marketplace === 'ALL' ? 'any marketplace' : editing.marketplace }} →
            {{ editing.severity }} alert to
            {{ CHANNELS.find((c) => c.value === editing!.channel)?.label }}
          </p>
        </form>
      </template>
      <template #footer>
        <div class="flex w-full justify-end gap-2">
          <UButton color="neutral" variant="ghost" label="Cancel" @click="editing = null" />
          <UButton
            type="submit"
            form="rule-form"
            label="Save rule"
            :loading="saving"
            :disabled="!editing?.name.trim()"
          />
        </div>
      </template>
    </UModal>
  </SectionCard>
</template>
