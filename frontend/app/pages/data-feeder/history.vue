<script setup lang="ts">
import type { ImportBatchSummary, ImportType } from '~/types/api'

useHead({ title: 'Import History · Data Feeder' })

const toast = useToast()
const ui = useUiStore()
const canImport = useCan('feeder.import')
const actions = useDataFeederActions()
const { data: meta } = useDataFeederMeta()

/** 'all' = no filter (select options cannot be empty) */
const importType = ref<ImportType | 'all'>('all')
const status = ref<string>('all')
const page = ref(1)
watch([importType, status], () => (page.value = 1))
const { data, pending, error, refresh } = useImportHistory(() => ({
  page: page.value,
  importType: importType.value === 'all' ? undefined : importType.value,
  status: status.value === 'all' ? undefined : status.value,
}))

const typeItems = computed(() => [
  { value: 'all', label: 'All data types' },
  ...(meta.value?.types ?? []).map((t) => ({ value: t.key, label: t.label })),
])
const statusItems = [
  { value: 'all', label: 'Any status' },
  ...Object.entries(IMPORT_STATUS_LABELS).map(([value, s]) => ({ value, label: s.label })),
]
const typeLabel = (k: string) => meta.value?.types.find((t) => t.key === k)?.label ?? k
const sourceLabel = (k: string) => meta.value?.sources.find((s) => s.key === k)?.label ?? k

const busy = ref<string | null>(null)
async function retry(b: ImportBatchSummary) {
  busy.value = b.id
  try {
    await actions.retry(b.id)
    toast.add({
      title: `Import #${b.id} is ready to validate again`,
      color: 'neutral',
      icon: 'i-lucide-rotate-ccw',
    })
    await navigateTo({ path: '/data-feeder/import', query: { id: b.id } })
  } catch (e) {
    toast.add({ title: apiError(e).message, color: 'error', icon: 'i-lucide-circle-alert' })
  } finally {
    busy.value = null
  }
}
async function download(kind: 'file' | 'errors', b: ImportBatchSummary) {
  try {
    if (kind === 'file') await actions.downloadFile(b.id, b.filename)
    else await actions.downloadErrors(b.id)
  } catch (e) {
    toast.add({ title: apiError(e).message, color: 'error', icon: 'i-lucide-circle-alert' })
  }
}
const size = (bytes: number) =>
  bytes > 1048576
    ? `${(bytes / 1048576).toFixed(1)} MB`
    : `${Math.max(1, Math.round(bytes / 1024))} KB`
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Import History" :subtitle="`Every upload for ${ui.activeClient.name}`">
      <template #actions>
        <UButton
          v-if="canImport"
          to="/data-feeder/import"
          icon="i-lucide-file-up"
          label="New import"
        />
      </template>
    </PageHeader>

    <div class="flex flex-wrap items-center gap-2">
      <USelect
        v-model="importType"
        :items="typeItems"
        value-key="value"
        size="sm"
        class="w-60"
        aria-label="Data type"
      />
      <USelect
        v-model="status"
        :items="statusItems"
        value-key="value"
        size="sm"
        class="w-48"
        aria-label="Status"
      />
      <span class="ms-auto text-sm text-muted num">{{ plural(data?.total ?? 0, 'import') }}</span>
    </div>

    <SectionCard
      flush
      skeleton="table"
      :loading="pending && !data"
      :error="error"
      :empty="!data?.items.length"
      empty-icon="i-lucide-list-checks"
      empty-title="No imports yet"
      empty-description="Uploaded files appear here with their status and row outcomes."
      @retry="refresh()"
    >
      <div class="overflow-x-auto">
        <table class="w-full text-sm">
          <thead class="bg-elevated/50 text-left text-xs uppercase text-muted">
            <tr>
              <th class="px-4 py-2 font-medium">Import</th>
              <th class="px-4 py-2 font-medium">Data</th>
              <th class="px-4 py-2 font-medium">Scope</th>
              <th class="px-4 py-2 font-medium">Status</th>
              <th class="px-4 py-2 font-medium text-right">Rows (ok / rejected / skipped)</th>
              <th class="px-4 py-2 font-medium">Uploaded</th>
              <th class="px-4 py-2"><span class="sr-only">Actions</span></th>
            </tr>
          </thead>
          <tbody class="divide-y divide-default">
            <tr v-for="b in data?.items ?? []" :key="b.id" class="align-top">
              <td class="px-4 py-3 min-w-56">
                <p class="text-highlighted break-all">{{ b.filename }}</p>
                <p class="text-xs text-muted">
                  #{{ b.id }} · {{ b.fileFormat.toUpperCase() }} · {{ size(b.fileSize) }}
                </p>
              </td>
              <td class="px-4 py-3">
                {{ typeLabel(b.importType) }}
                <p class="text-xs text-muted">{{ sourceLabel(b.source) }}</p>
              </td>
              <td class="px-4 py-3 text-xs whitespace-nowrap">
                <template v-if="b.market"
                  >{{ b.market }}<template v-if="b.currency"> · {{ b.currency }}</template
                  ><br
                /></template>
                <template v-if="b.periodStart">{{
                  formatPeriod(b.periodStart, b.periodEnd ?? b.periodStart)
                }}</template>
                <template v-if="!b.market && !b.periodStart">—</template>
              </td>
              <td class="px-4 py-3">
                <UBadge
                  size="sm"
                  variant="subtle"
                  :color="IMPORT_STATUS_LABELS[b.status]?.color"
                  :label="IMPORT_STATUS_LABELS[b.status]?.label"
                />
                <p
                  v-if="b.errorSummary"
                  class="mt-1 max-w-72 text-xs text-muted line-clamp-2"
                  :title="b.errorSummary"
                >
                  {{ b.errorSummary }}
                </p>
              </td>
              <td class="px-4 py-3 text-right num whitespace-nowrap">
                <span class="text-success">{{
                  b.status === 'committed' ? b.counts.imported : b.counts.valid
                }}</span>
                /
                <span :class="b.counts.rejected ? 'text-error' : ''">{{ b.counts.rejected }}</span>
                /
                <span class="text-muted">{{ b.counts.identical + b.counts.conflict }}</span>
                <p class="text-xs text-dimmed">of {{ b.counts.total }}</p>
              </td>
              <td class="px-4 py-3 text-xs text-muted whitespace-nowrap">
                {{ b.uploadedBy }}<br />{{ formatDate(b.uploadedAt, 'MMM D, YYYY HH:mm') }}
                <template v-if="b.committedAt"><br />Confirmed by {{ b.committedBy }}</template>
              </td>
              <td class="px-4 py-3 text-right whitespace-nowrap">
                <UButton
                  size="xs"
                  color="neutral"
                  variant="outline"
                  icon="i-lucide-scan-search"
                  label="Inspect"
                  :to="{ path: '/data-feeder/import', query: { id: b.id } }"
                />
                <UButton
                  v-if="canImport && b.status === 'failed'"
                  size="xs"
                  color="neutral"
                  variant="ghost"
                  icon="i-lucide-rotate-ccw"
                  label="Retry"
                  :loading="busy === b.id"
                  @click="retry(b)"
                />
                <UButton
                  v-if="b.counts.rejected || b.counts.conflict"
                  size="xs"
                  color="neutral"
                  variant="ghost"
                  icon="i-lucide-file-warning"
                  :aria-label="`Error report for import ${b.id}`"
                  @click="download('errors', b)"
                />
                <UButton
                  v-if="b.fileAvailable"
                  size="xs"
                  color="neutral"
                  variant="ghost"
                  icon="i-lucide-download"
                  :aria-label="`Download the original file of import ${b.id}`"
                  @click="download('file', b)"
                />
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <template v-if="(data?.total ?? 0) > 25" #footer>
        <UPagination v-model:page="page" :total="data!.total" :items-per-page="25" />
      </template>
    </SectionCard>
  </div>
</template>
