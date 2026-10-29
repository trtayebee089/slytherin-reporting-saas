<script setup lang="ts">
useHead({ title: 'Team Workspace' })

const auth = useAuthStore()
const { data, pending, error, refresh } = useWorkspace()

const assignee = ref<string>('all')
const overdueOnly = ref(false)
const today = dayjs().format('YYYY-MM-DD')

const assignees = computed(() => [
  { value: 'all', label: 'Everyone' },
  ...(auth.user ? [{ value: auth.user.name, label: 'My tasks' }] : []),
  ...[...new Set((data.value?.tasks ?? []).map((t) => t.assignee))]
    .filter((n) => n !== auth.user?.name)
    .map((n) => ({ value: n, label: n })),
])

const tasks = computed(() =>
  (data.value?.tasks ?? []).filter(
    (t) =>
      (assignee.value === 'all' || t.assignee === assignee.value) &&
      (!overdueOnly.value || (t.status !== 'done' && t.dueDate < today)),
  ),
)
const overdueCount = computed(
  () => (data.value?.tasks ?? []).filter((t) => t.status !== 'done' && t.dueDate < today).length,
)
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader
      title="Team Workspace"
      subtitle="Review tasks mirrored from ClickUp, team activity and marketplace notes"
    >
      <template #actions>
        <UButton
          to="https://app.clickup.com"
          target="_blank"
          rel="noopener"
          color="neutral"
          variant="outline"
          size="sm"
          icon="i-lucide-external-link"
          label="Open ClickUp"
        />
      </template>
    </PageHeader>

    <div v-if="error && !data" class="card">
      <ErrorState :message="friendlyError(error)" :retrying="pending" @retry="refresh()" />
    </div>

    <template v-else>
      <div class="flex flex-wrap items-center gap-2">
        <USelect
          v-model="assignee"
          :items="assignees"
          value-key="value"
          size="sm"
          class="w-48"
          aria-label="Assignee"
        />
        <USwitch v-model="overdueOnly" :label="`Overdue only (${overdueCount})`" size="sm" />
      </div>

      <section aria-label="Task board" data-present-section>
        <KanbanBoard v-if="data" :tasks="tasks" @changed="refresh()" />
        <div v-else class="grid grid-cols-1 md:grid-cols-3 gap-4">
          <SkeletonCard v-for="i in 3" :key="i" variant="list" :rows="4" />
        </div>
      </section>

      <div class="grid grid-cols-1 xl:grid-cols-2 gap-6">
        <SectionCard
          title="Activity"
          description="Latest changes across reviews, alerts and tasks"
          :loading="pending"
          :error="error"
          :empty="!data?.activity.length"
          skeleton="list"
          @retry="refresh()"
        >
          <ol class="flex flex-col">
            <li
              v-for="a in data?.activity ?? []"
              :key="a.id"
              class="flex gap-3 py-2.5 border-b border-default last:border-0"
            >
              <div
                class="grid size-8 shrink-0 place-items-center rounded-full bg-elevated text-muted"
              >
                <UIcon :name="a.icon" class="size-4" />
              </div>
              <div class="min-w-0 text-sm">
                <p class="text-default">
                  <span class="font-medium text-highlighted">{{ a.actor }}</span> {{ a.action }}
                  {{ a.target }}
                </p>
                <time :datetime="a.createdAt" class="text-xs text-muted">{{
                  formatRelative(a.createdAt)
                }}</time>
              </div>
            </li>
          </ol>
        </SectionCard>

        <SectionCard
          title="Marketplace notes"
          description="Context to carry into each Thursday review"
          :loading="pending"
          :error="error"
          :empty="!data?.notes.length"
          skeleton="text"
          @retry="refresh()"
        >
          <MarketplaceNotes v-if="data" :notes="data.notes" />
        </SectionCard>
      </div>
    </template>
  </div>
</template>
