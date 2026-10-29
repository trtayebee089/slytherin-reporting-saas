<script setup lang="ts">
/** One answer: text, an optional chart or table, the query used, and follow-up suggestions. */
import type { AskResponse } from '~/types/api'
import type { ChartSeries } from '~/utils/chart'

const props = defineProps<{ response: AskResponse }>()
const emit = defineEmits<{ ask: [question: string] }>()

const toast = useToast()
const v = computed(() => props.response.visualization)

const chart = computed(() => {
  const viz = v.value
  if (!viz || viz.type === 'table') return null
  const series: ChartSeries[] = viz.series.map((s, i) => ({
    name: s.name,
    data: s.data,
    kind: viz.type === 'bar' ? 'bar' : i === 0 ? 'area' : 'line',
    role: i === 0 ? 'current' : undefined,
  }))
  return { categories: viz.categories, series, format: viz.yFormat as ValueFormat }
})

function cell(value: string | number, format: string) {
  if (format === 'text' || typeof value === 'string') return String(value)
  return formatValue(value, format as ValueFormat, { currency: props.response.currency })
}

async function copyQuery() {
  await navigator.clipboard?.writeText(props.response.query).catch(() => {})
  toast.add({ title: 'Query copied', icon: 'i-lucide-clipboard-check', duration: 1500 })
}
</script>

<template>
  <div class="flex flex-col gap-3">
    <p class="text-sm text-default leading-relaxed">{{ response.answer }}</p>

    <div v-if="chart" class="rounded-lg ring ring-default bg-default p-3">
      <TrendChart
        :categories="chart.categories"
        :series="chart.series"
        :format="chart.format"
        :currency="response.currency"
        :legend="chart.series.length > 1"
        :height="240"
        :summary="response.answer"
      />
    </div>

    <div v-else-if="v && v.type === 'table'" class="overflow-x-auto rounded-lg ring ring-default">
      <table class="w-full text-sm">
        <thead class="bg-elevated/50">
          <tr>
            <th
              v-for="c in v.columns"
              :key="c.key"
              scope="col"
              class="px-3 py-2 text-xs font-medium text-muted whitespace-nowrap"
              :class="c.format === 'text' ? 'text-left' : 'text-right'"
            >
              {{ c.label }}
            </th>
          </tr>
        </thead>
        <tbody class="divide-y divide-default">
          <tr v-for="(row, i) in v.rows" :key="i">
            <td
              v-for="c in v.columns"
              :key="c.key"
              class="px-3 py-2 whitespace-nowrap num"
              :class="c.format === 'text' ? 'text-left text-default' : 'text-right'"
            >
              {{ cell(row[c.key] ?? '', c.format) }}
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <details class="group rounded-lg ring ring-default">
      <summary
        class="flex cursor-pointer list-none items-center gap-2 px-3 py-2 text-xs font-medium text-muted hover:text-highlighted"
      >
        <UIcon
          name="i-lucide-chevron-right"
          class="size-3.5 transition-transform group-open:rotate-90"
        />
        <UIcon name="i-lucide-database" class="size-3.5" />
        Query used
      </summary>
      <div class="relative border-t border-default">
        <pre
          class="overflow-x-auto px-3 py-2.5 text-xs leading-relaxed text-default"
        ><code>{{ response.query }}</code></pre>
        <UButton
          size="xs"
          color="neutral"
          variant="ghost"
          icon="i-lucide-copy"
          aria-label="Copy query"
          class="absolute right-2 top-2"
          @click="copyQuery"
        />
      </div>
    </details>

    <div v-if="response.suggestions.length" class="flex flex-wrap gap-1.5">
      <UButton
        v-for="s in response.suggestions"
        :key="s"
        size="xs"
        color="neutral"
        variant="outline"
        icon="i-lucide-corner-down-right"
        :label="s"
        @click="emit('ask', s)"
      />
    </div>
  </div>
</template>
