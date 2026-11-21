<script setup lang="ts" generic="T extends Record<string, any>">
/**
 * Data table used on every page: sorting (client or server), expandable parent/child rows,
 * column chooser, CSV export of visible columns, sticky header and sticky first column,
 * client or server pagination, and accessible clickable rows.
 *
 * Custom cells: `<template #cell-sales="{ row, value }">…</template>`
 */
import type { TableColumn } from '@nuxt/ui'
import type { ExpandedState, VisibilityState } from '@tanstack/vue-table'
import { useLocalStorage } from '@vueuse/core'
import type { Currency } from '~/types/api'
import type { DataColumn } from '~/utils/table'

const props = withDefaults(
  defineProps<{
    rows: T[] | null | undefined
    columns: DataColumn<T>[]
    /** Unique row id: a property name, or a function for composite keys */
    rowKey: (keyof T & string) | ((row: T) => string)
    childrenKey?: keyof T & string
    currency?: Currency
    loading?: boolean
    /** v-model:sort as `key:asc|desc` */
    sort?: string
    /** Sorting and paging happen on the server (emit only) */
    manual?: boolean
    /** Server mode: total row count for the pager */
    total?: number
    /** v-model:page (1-based) */
    page?: number
    pageSize?: number
    exportName?: string
    /** Remember hidden columns under this key */
    storageKey?: string
    clickable?: boolean
    toolbar?: boolean
    emptyText?: string
    caption?: string
    maxHeight?: string
  }>(),
  {
    childrenKey: undefined,
    currency: 'USD',
    loading: false,
    sort: undefined,
    manual: false,
    total: undefined,
    page: 1,
    pageSize: 25,
    exportName: 'export',
    storageKey: undefined,
    clickable: false,
    toolbar: true,
    emptyText: 'No rows for this selection.',
    caption: undefined,
    maxHeight: undefined,
  },
)

const emit = defineEmits<{
  'update:sort': [value: string]
  'update:page': [value: number]
  'row-click': [row: T]
}>()

defineSlots<
  {
    [K in `cell-${string}`]?: (props: { row: T; value: unknown; depth: number }) => unknown
  } & {
    'toolbar-left'?: () => unknown
    'toolbar-right'?: () => unknown
  }
>()

const rowId = (row: T) =>
  typeof props.rowKey === 'function' ? props.rowKey(row) : String(row[props.rowKey])

/* ───────── Sorting ───────── */

const localSort = ref(props.sort ?? '')
watch(
  () => props.sort,
  (s) => (localSort.value = s ?? ''),
)
const sortState = computed(() => parseSort(localSort.value))

function toggleSort(col: DataColumn<T>) {
  const cur = sortState.value
  const next =
    cur?.key !== col.key
      ? `${col.key}:${isNumeric(col) ? 'desc' : 'asc'}`
      : cur.dir === 'desc'
        ? `${col.key}:asc`
        : `${col.key}:desc`
  localSort.value = next
  emit('update:sort', next)
  if (props.page !== 1) emit('update:page', 1)
  localPage.value = 1
}

const isNumeric = (c: DataColumn<T>) => !['text', 'date'].includes(c.format ?? 'number')
const alignOf = (c: DataColumn<T>) => c.align ?? (isNumeric(c) ? 'right' : 'left')

/* ───────── Paging ───────── */

const localPage = ref(props.page)
watch(
  () => props.page,
  (p) => (localPage.value = p),
)
function setPage(p: number) {
  localPage.value = p
  emit('update:page', p)
}

const sortedRows = computed(() => {
  const rows = props.rows ?? []
  return props.manual ? rows : sortTree(rows, sortState.value, props.childrenKey)
})
const totalRows = computed(() =>
  props.manual ? (props.total ?? sortedRows.value.length) : sortedRows.value.length,
)
const pageRows = computed(() => {
  if (props.manual) return sortedRows.value
  const start = (localPage.value - 1) * props.pageSize
  return sortedRows.value.slice(start, start + props.pageSize)
})
const pageCount = computed(() => Math.max(1, Math.ceil(totalRows.value / props.pageSize)))
watch(pageCount, (n) => {
  if (localPage.value > n) setPage(n)
})

/* ───────── Columns, visibility, pinning ───────── */

const defaultHidden = Object.fromEntries(
  props.columns.filter((c) => c.hidden).map((c) => [c.key, false]),
)
const visibility = props.storageKey
  ? useLocalStorage<VisibilityState>(`table:${props.storageKey}:cols`, defaultHidden, {
      initOnMounted: true,
    })
  : ref<VisibilityState>(defaultHidden)

const firstKey = computed(() => props.columns[0]?.key ?? '')
const pinning = computed(() => ({ left: [firstKey.value], right: [] }))

const tableColumns = computed<TableColumn<T>[]>(() =>
  props.columns.map((c) => {
    const align = alignOf(c)
    const cls = [
      align === 'right' ? 'text-right' : align === 'center' ? 'text-center' : '',
      c.width ?? '',
    ].join(' ')
    return {
      id: c.key,
      accessorKey: c.key,
      header: c.label,
      enableHiding: c.hideable !== false && c.key !== firstKey.value,
      meta: { class: { th: cls, td: cls } },
    } as TableColumn<T>
  }),
)

const visibleColumns = computed(() =>
  props.columns.filter((c) => visibility.value[c.key] !== false),
)

const chooserItems = computed(() =>
  props.columns
    .filter((c) => c.hideable !== false && c.key !== firstKey.value)
    .map((c) => ({
      label: c.label,
      type: 'checkbox' as const,
      checked: visibility.value[c.key] !== false,
      onUpdateChecked: (checked: boolean) => {
        visibility.value = { ...visibility.value, [c.key]: checked }
      },
      onSelect: (e: Event) => e.preventDefault(),
    })),
)

/* ───────── Expansion ───────── */

const expanded = ref<ExpandedState>({})
const getSubRows = computed(() =>
  props.childrenKey
    ? (row: T) => (row[props.childrenKey!] as T[] | undefined) ?? undefined
    : undefined,
)
function expandAll(open: boolean) {
  expanded.value = open ? true : {}
}

// UTable adds an empty "expanded content" row under every expanded row; hide it,
// since expansion here reveals child rows instead
const trClass = computed(() =>
  [
    '[&:has(>td[colspan]:empty)]:hidden',
    props.clickable ? 'cursor-pointer hover:[&>td]:bg-elevated/60' : 'hover:[&>td]:bg-elevated/40',
  ].join(' '),
)

/* ───────── Export ───────── */

function exportCsv() {
  downloadCsv(
    `${props.exportName}-${new Date().toISOString().slice(0, 10)}`,
    visibleColumns.value.filter((c) => c.exportable !== false),
    sortedRows.value,
    props.childrenKey,
  )
}

defineExpose({ exportCsv, expandAll })

// Register for the Export menu (CSV of visible tables)
const tableRoot = useTemplateRef<HTMLElement>('tableRoot')
registerTable({
  id: useId(),
  title: () => sectionTitle(tableRoot.value, props.exportName),
  exportCsv,
})

// aria-sort is only valid on the header cell itself, so the state goes in the button's label
const sortLabel = (col: DataColumn<T>) =>
  sortState.value?.key === col.key
    ? `${col.label}, sorted ${sortState.value.dir === 'asc' ? 'ascending' : 'descending'}. Change sort`
    : `Sort by ${col.label}`
</script>

<template>
  <div ref="tableRoot" class="flex flex-col min-w-0">
    <div
      v-if="toolbar"
      class="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5 border-b border-default"
    >
      <div class="flex flex-wrap items-center gap-2 min-w-0">
        <slot name="toolbar-left" />
        <template v-if="childrenKey">
          <UButton
            size="xs"
            color="neutral"
            variant="ghost"
            icon="i-lucide-chevrons-up-down"
            label="Expand all"
            @click="expandAll(true)"
          />
          <UButton
            size="xs"
            color="neutral"
            variant="ghost"
            icon="i-lucide-chevrons-down-up"
            label="Collapse"
            @click="expandAll(false)"
          />
        </template>
      </div>
      <div class="flex items-center gap-2">
        <slot name="toolbar-right" />
        <UDropdownMenu
          :items="chooserItems"
          :content="{ align: 'end' }"
          :ui="{ content: 'max-h-80' }"
        >
          <UButton
            size="xs"
            color="neutral"
            variant="outline"
            icon="i-lucide-columns-3"
            label="Columns"
          />
        </UDropdownMenu>
        <UButton
          size="xs"
          color="neutral"
          variant="outline"
          icon="i-lucide-download"
          label="CSV"
          :disabled="!sortedRows.length"
          aria-label="Export visible columns as CSV"
          @click="exportCsv"
        />
      </div>
    </div>

    <UTable
      v-model:column-visibility="visibility"
      v-model:expanded="expanded"
      :column-pinning="pinning"
      :data="pageRows"
      :columns="tableColumns"
      :get-sub-rows="getSubRows"
      :get-row-id="rowId"
      :sorting-options="{ manualSorting: true }"
      :loading="loading"
      loading-animation="carousel"
      :empty="emptyText"
      :caption="caption"
      sticky="header"
      class="my-0"
      :class="maxHeight ? 'overflow-auto' : ''"
      :style="maxHeight ? { maxHeight } : undefined"
      :ui="{
        root: 'my-0',
        thead: '[&>tr]:after:bg-(--ui-border)',
        th: 'px-3 py-2 text-xs font-medium text-muted whitespace-nowrap bg-default data-[pinned=left]:bg-default data-[pinned=left]:shadow-[inset_-1px_0_0_var(--ui-border)]',
        td: 'px-3 py-2 text-sm whitespace-nowrap num data-[pinned=left]:bg-default data-[pinned=left]:shadow-[inset_-1px_0_0_var(--ui-border)]',
        tr: trClass,
      }"
      @select="(_e: Event, row: { original: T }) => clickable && emit('row-click', row.original)"
    >
      <template v-for="col in columns" :key="`h-${col.key}`" #[`${col.key}-header`]>
        <div :class="alignOf(col) === 'right' ? 'flex justify-end' : 'flex'">
          <button
            v-if="col.sortable !== false"
            type="button"
            class="inline-flex items-center gap-1 rounded-sm hover:text-highlighted"
            :class="sortState?.key === col.key ? 'text-highlighted' : ''"
            :aria-label="sortLabel(col)"
            @click.stop="toggleSort(col)"
          >
            {{ col.label }}
            <UIcon
              :name="
                sortState?.key !== col.key
                  ? 'i-lucide-chevrons-up-down'
                  : sortState.dir === 'asc'
                    ? 'i-lucide-arrow-up'
                    : 'i-lucide-arrow-down'
              "
              class="size-3.5"
              :class="sortState?.key === col.key ? '' : 'opacity-40'"
            />
          </button>
          <span v-else>{{ col.label }}</span>
          <UTooltip v-if="col.help" :text="col.help">
            <UIcon name="i-lucide-info" class="ms-1 size-3.5 text-dimmed" />
          </UTooltip>
        </div>
      </template>

      <template v-for="(col, ci) in columns" :key="`c-${col.key}`" #[`${col.key}-cell`]="{ row }">
        <div
          v-if="ci === 0"
          class="flex items-center gap-1.5 min-w-0"
          :style="{ paddingLeft: `${row.depth * 20}px` }"
        >
          <UButton
            v-if="row.getCanExpand()"
            size="xs"
            color="neutral"
            variant="ghost"
            :icon="row.getIsExpanded() ? 'i-lucide-chevron-down' : 'i-lucide-chevron-right'"
            :aria-label="row.getIsExpanded() ? 'Collapse row' : 'Expand row'"
            :aria-expanded="row.getIsExpanded()"
            class="-ms-1"
            @click.stop="row.toggleExpanded()"
          />
          <span v-else-if="childrenKey" class="w-5 shrink-0" />
          <component
            :is="clickable ? 'button' : 'div'"
            :type="clickable ? 'button' : undefined"
            class="min-w-0 text-left rounded-sm"
            :class="clickable ? 'hover:text-primary focus-visible:text-primary' : ''"
            @click.stop="clickable && emit('row-click', row.original)"
          >
            <slot
              :name="`cell-${col.key}`"
              :row="row.original"
              :value="row.original[col.key]"
              :depth="row.depth"
            >
              <span
                class="truncate block"
                :class="row.depth === 0 && childrenKey ? 'font-medium text-highlighted' : ''"
              >
                {{
                  formatCell(row.original[col.key], col.format ?? 'text', currency, col.decimals)
                }}
              </span>
            </slot>
          </component>
        </div>
        <slot
          v-else
          :name="`cell-${col.key}`"
          :row="row.original"
          :value="row.original[col.key]"
          :depth="row.depth"
        >
          <DeltaBadge
            v-if="col.format === 'delta'"
            :change="row.original[col.key]"
            :invert="col.invert"
            variant="text"
            size="sm"
          />
          <span v-else>{{
            formatCell(row.original[col.key], col.format ?? 'number', currency, col.decimals)
          }}</span>
        </slot>
      </template>
    </UTable>

    <div
      v-if="pageCount > 1"
      class="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5 border-t border-default text-xs text-muted"
    >
      <span class="num">
        {{ formatNumber((localPage - 1) * pageSize + 1) }}–{{
          formatNumber(Math.min(localPage * pageSize, totalRows))
        }}
        of {{ formatNumber(totalRows) }}
      </span>
      <UPagination
        :page="localPage"
        :items-per-page="pageSize"
        :total="totalRows"
        size="xs"
        :sibling-count="1"
        @update:page="setPage"
      />
    </div>
  </div>
</template>
