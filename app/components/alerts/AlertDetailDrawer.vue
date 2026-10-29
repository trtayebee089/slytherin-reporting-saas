<script setup lang="ts">
/** Alert detail: what happened, the evidence chart, and the actions to take. */
import type { AlertItem, AlertUpdateRequest } from '~/types/api'
import type { ChartSeries } from '~/utils/chart'
import { currencyFor } from '~/config/app'

const props = defineProps<{ alert: AlertItem | null }>()
const emit = defineEmits<{ close: []; update: [patch: AlertUpdateRequest] }>()

const filters = useFiltersStore()
const canManage = useCan('alerts.manage')
const { data: members } = useTeamMembers()

const open = computed({
  get: () => !!props.alert,
  set: (v) => {
    if (!v) emit('close')
  },
})

const metric = computed(() => props.alert?.metric ?? null)
const series = computed<ChartSeries[]>(() =>
  metric.value
    ? [
        {
          name: metric.value.name,
          role: 'current',
          kind: 'area',
          data: metric.value.series.map((p) => p.value),
        },
      ]
    : [],
)
const format = computed<ValueFormat>(() =>
  metric.value?.format === 'money'
    ? 'money'
    : metric.value?.format === 'percent'
      ? 'percent'
      : 'number',
)

const assignee = computed({
  get: () => props.alert?.owner ?? undefined,
  set: (v: string | undefined) => emit('update', { owner: v ?? null }),
})
</script>

<template>
  <SidePanel
    v-model:open="open"
    :title="alert?.title ?? ''"
    :description="alert ? `${alert.source} · ${alert.marketplace}` : ''"
    size="lg"
  >
    <template v-if="alert">
      <div class="flex flex-wrap items-center gap-2">
        <SeverityDot :severity="alert.severity" show-label />
        <StatusChip :status="alert.status" size="sm" />
        <span class="text-xs text-muted">Raised {{ formatRelative(alert.createdAt) }}</span>
        <span v-if="alert.snoozedUntil" class="text-xs text-muted"
          >· snoozed until {{ formatDate(alert.snoozedUntil, 'MMM D') }}</span
        >
      </div>

      <p class="text-sm text-default leading-relaxed">{{ alert.description }}</p>

      <div v-if="metric" class="card p-4">
        <p class="text-sm font-semibold text-highlighted">{{ metric.name }} · last 28 days</p>
        <TrendChart
          :categories="metric.series.map((p) => p.date)"
          :series="series"
          :format="format"
          :currency="currencyFor(alert.marketplace)"
          :mark-lines="
            metric.threshold !== null
              ? [
                  {
                    value: metric.threshold,
                    label: `Threshold ${formatValue(metric.threshold, format)}`,
                  },
                ]
              : []
          "
          :legend="false"
          :height="200"
          :summary="`${metric.name} over the last 28 days for this alert`"
        />
      </div>

      <dl class="grid grid-cols-2 gap-3 text-sm">
        <div>
          <dt class="text-xs text-muted">Marketplace</dt>
          <dd class="flex items-center gap-1.5">
            <MarketplaceFlag :code="alert.marketplace" />{{ alert.marketplace }}
          </dd>
        </div>
        <div>
          <dt class="text-xs text-muted">Source</dt>
          <dd>{{ alert.source }}</dd>
        </div>
        <div v-if="alert.asin" class="col-span-2">
          <dt class="text-xs text-muted">Product</dt>
          <dd>
            <NuxtLink
              :to="{ path: `/products/${alert.asin}`, query: filters.urlQuery }"
              class="font-mono text-primary hover:underline"
            >
              {{ alert.asin }}
            </NuxtLink>
          </dd>
        </div>
      </dl>

      <UFormField v-if="canManage" label="Owner">
        <USelect
          v-model="assignee"
          :items="(members ?? []).map((m) => m.name)"
          placeholder="Unassigned"
          class="w-full"
        />
      </UFormField>
      <p v-else class="text-sm">
        <span class="text-muted">Owner:</span> {{ alert.owner ?? 'Unassigned' }}
      </p>
    </template>

    <template v-if="alert && canManage" #footer>
      <UButton
        v-if="alert.status !== 'snoozed'"
        color="neutral"
        variant="outline"
        icon="i-lucide-alarm-clock"
        label="Snooze 3 days"
        @click="
          emit('update', {
            status: 'snoozed',
            snoozedUntil: dayjs().add(3, 'day').format('YYYY-MM-DD'),
          })
        "
      />
      <UButton
        v-if="alert.status !== 'open'"
        color="neutral"
        variant="outline"
        icon="i-lucide-rotate-ccw"
        label="Reopen"
        @click="emit('update', { status: 'open', snoozedUntil: null })"
      />
      <UButton
        v-if="alert.status !== 'resolved'"
        color="success"
        icon="i-lucide-check"
        label="Resolve"
        @click="emit('update', { status: 'resolved' })"
      />
    </template>
  </SidePanel>
</template>
