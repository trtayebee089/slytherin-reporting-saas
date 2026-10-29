<script setup lang="ts">
/**
 * Review tasks mirrored from ClickUp. Drag cards between columns (native HTML5 drag and drop),
 * or use each card's menu to move it with the keyboard. Changes are saved optimistically.
 */
import type { DropdownMenuItem } from '@nuxt/ui'
import type { TaskStatus, WorkspaceTask } from '~/types/api'

const props = defineProps<{ tasks: WorkspaceTask[] }>()
const emit = defineEmits<{ changed: [] }>()

const toast = useToast()
const canEdit = useCan('reviews.edit')
const { updateTask } = useWorkspaceActions()

const COLUMNS: Array<{ id: TaskStatus; label: string; icon: string }> = [
  { id: 'todo', label: 'To do', icon: 'i-lucide-circle-dashed' },
  { id: 'in_progress', label: 'In progress', icon: 'i-lucide-loader' },
  { id: 'done', label: 'Done', icon: 'i-lucide-circle-check' },
]
const PRIORITY: Record<
  WorkspaceTask['priority'],
  { color: 'error' | 'warning' | 'neutral'; label: string } | null
> = {
  urgent: { color: 'error', label: 'Urgent' },
  high: { color: 'warning', label: 'High' },
  normal: null,
  low: null,
}

const local = ref<WorkspaceTask[]>([])
watch(
  () => props.tasks,
  (t) => (local.value = t.map((x) => ({ ...x }))),
  { immediate: true },
)

const today = dayjs().format('YYYY-MM-DD')
const byColumn = (status: TaskStatus) =>
  local.value.filter((t) => t.status === status).sort((a, b) => a.order - b.order)

/* Moving */
async function move(task: WorkspaceTask, status: TaskStatus, beforeId: string | null) {
  const column = byColumn(status).filter((t) => t.id !== task.id)
  const idx = beforeId ? column.findIndex((t) => t.id === beforeId) : column.length
  const prev = column[idx - 1]?.order
  const next = column[idx]?.order
  // Fractional order between neighbours so only the moved card changes
  const order =
    prev === undefined && next === undefined
      ? 0
      : prev === undefined
        ? next! - 1
        : next === undefined
          ? prev + 1
          : (prev + next) / 2
  if (task.status === status && task.order === order) return

  const before = { status: task.status, order: task.order }
  Object.assign(task, { status, order })
  try {
    await updateTask(task.id, { status, order })
    toast.add({
      title: `Moved to ${COLUMNS.find((c) => c.id === status)!.label}`,
      description: 'Synced to ClickUp (demo)',
      icon: 'i-lucide-list-checks',
      duration: 2000,
    })
    emit('changed')
  } catch (e) {
    Object.assign(task, before)
    toast.add({ title: 'Move failed', description: friendlyError(e), color: 'error' })
  }
}

/* Drag and drop */
const dragging = ref<string | null>(null)
const overColumn = ref<TaskStatus | null>(null)
const overCard = ref<string | null>(null)

function onDragStart(e: DragEvent, task: WorkspaceTask) {
  dragging.value = task.id
  e.dataTransfer?.setData('text/plain', task.id)
  if (e.dataTransfer) e.dataTransfer.effectAllowed = 'move'
}
function onDragEnd() {
  dragging.value = overColumn.value = overCard.value = null
}
function onDrop(status: TaskStatus) {
  const task = local.value.find((t) => t.id === dragging.value)
  const before = overCard.value
  onDragEnd()
  if (task) void move(task, status, before)
}

/* Keyboard alternative */
function menuItems(task: WorkspaceTask): DropdownMenuItem[][] {
  const col = byColumn(task.status)
  const i = col.findIndex((t) => t.id === task.id)
  return [
    COLUMNS.filter((c) => c.id !== task.status).map((c) => ({
      label: `Move to ${c.label}`,
      icon: c.icon,
      onSelect: () => move(task, c.id, null),
    })),
    [
      {
        label: 'Move up',
        icon: 'i-lucide-arrow-up',
        disabled: i <= 0,
        onSelect: () => move(task, task.status, col[i - 1]!.id),
      },
      {
        label: 'Move down',
        icon: 'i-lucide-arrow-down',
        disabled: i >= col.length - 1,
        onSelect: () => move(task, task.status, col[i + 2]?.id ?? null),
      },
    ],
    [
      {
        label: 'Open in ClickUp',
        icon: 'i-lucide-external-link',
        to: task.clickupUrl,
        target: '_blank',
      },
    ],
  ]
}

const initials = (n: string) =>
  n
    .split(' ')
    .map((w) => w[0])
    .join('')
    .slice(0, 2)
</script>

<template>
  <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
    <section
      v-for="col in COLUMNS"
      :key="col.id"
      class="flex flex-col gap-2 rounded-lg bg-elevated/50 p-2 ring ring-default transition-colors"
      :class="overColumn === col.id ? 'ring-2 ring-primary bg-primary/5' : ''"
      :aria-label="`${col.label} column`"
      @dragover.prevent="overColumn = col.id"
      @dragleave.self="overColumn = null"
      @drop.prevent="onDrop(col.id)"
    >
      <header class="flex items-center justify-between px-1.5 py-1">
        <h3 class="flex items-center gap-1.5 text-sm font-semibold text-highlighted">
          <UIcon :name="col.icon" class="size-4 text-muted" />{{ col.label }}
        </h3>
        <UBadge
          :label="String(byColumn(col.id).length)"
          size="sm"
          variant="subtle"
          color="neutral"
        />
      </header>

      <ul class="flex flex-col gap-2 min-h-24">
        <li
          v-for="t in byColumn(col.id)"
          :key="t.id"
          :draggable="canEdit"
          class="card p-3 flex flex-col gap-2 transition-all"
          :class="[
            canEdit ? 'cursor-grab active:cursor-grabbing' : '',
            dragging === t.id ? 'opacity-40' : '',
            overCard === t.id && dragging !== t.id ? 'shadow-[0_-2px_0_0_var(--ui-primary)]' : '',
          ]"
          @dragstart="onDragStart($event, t)"
          @dragend="onDragEnd"
          @dragover.prevent="overCard = t.id"
        >
          <div class="flex items-start justify-between gap-2">
            <p
              class="text-sm font-medium text-highlighted"
              :class="t.status === 'done' ? 'line-through decoration-(--ui-text-dimmed)' : ''"
            >
              {{ t.title }}
            </p>
            <UDropdownMenu v-if="canEdit" :items="menuItems(t)" :content="{ align: 'end' }">
              <UButton
                size="xs"
                color="neutral"
                variant="ghost"
                icon="i-lucide-ellipsis"
                :aria-label="`Actions for ${t.title}`"
                class="-mr-1 -mt-1"
              />
            </UDropdownMenu>
          </div>
          <div class="flex flex-wrap items-center gap-1.5">
            <UBadge
              v-if="PRIORITY[t.priority]"
              :label="PRIORITY[t.priority]!.label"
              :color="PRIORITY[t.priority]!.color"
              variant="subtle"
              size="sm"
            />
            <UBadge
              v-for="tag in t.tags"
              :key="tag"
              :label="tag"
              variant="outline"
              color="neutral"
              size="sm"
            />
          </div>
          <div class="flex items-center justify-between gap-2 text-xs text-muted">
            <span class="flex items-center gap-2">
              <MarketplaceFlag v-if="t.marketplace" :code="t.marketplace" />
              <span
                class="inline-flex items-center gap-1 num"
                :class="
                  t.status !== 'done' && t.dueDate < today
                    ? 'text-(--metric-negative) font-medium'
                    : ''
                "
              >
                <UIcon
                  :name="
                    t.status !== 'done' && t.dueDate < today
                      ? 'i-lucide-calendar-x'
                      : 'i-lucide-calendar'
                  "
                  class="size-3.5"
                />
                {{ formatDate(t.dueDate, 'MMM D') }}
                <span v-if="t.status !== 'done' && t.dueDate < today" class="sr-only"
                  >(overdue)</span
                >
              </span>
            </span>
            <UTooltip :text="t.assignee">
              <UAvatar :text="initials(t.assignee)" size="2xs" :alt="t.assignee" />
            </UTooltip>
          </div>
        </li>
        <li
          v-if="!byColumn(col.id).length"
          class="grid place-items-center rounded-md border border-dashed border-default py-6 text-xs text-dimmed"
        >
          Drop tasks here
        </li>
      </ul>
    </section>
  </div>
</template>
