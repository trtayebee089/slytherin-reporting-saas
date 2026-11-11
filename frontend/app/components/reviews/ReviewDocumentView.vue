<script setup lang="ts">
/**
 * Weekly / monthly review document: one section per marketplace, with version history,
 * comment threads and "Send to client". Used by both review pages.
 */
import type { Comment, MarketplaceCode, ReviewSection } from '~/types/api'

const props = defineProps<{ type: 'weekly' | 'monthly' }>()

const toast = useToast()
const auth = useAuthStore()
const { data, pending, error, refresh } = useReviews(() => props.type)

/*
 * Sections come from the fetched document, with local overrides so saves and comments show
 * instantly. Derived (not copied in a watcher) so server and browser render the same list:
 * watchers do not re-run during SSR once the data arrives, which caused a hydration mismatch.
 */
const overrides = ref<Partial<Record<MarketplaceCode, ReviewSection>>>({})
watch(data, () => (overrides.value = {}))
const sections = computed<ReviewSection[]>(() =>
  (data.value?.sections ?? []).map((s) => overrides.value[s.marketplace] ?? s),
)
const setSection = (s: ReviewSection) =>
  (overrides.value = { ...overrides.value, [s.marketplace]: s })

const subtitle = computed(() => {
  const p = data.value?.period
  if (!p) return ''
  const cur = formatPeriod(p.current.from, p.current.to)
  return p.comparison ? `${cur} vs ${formatPeriod(p.comparison.from, p.comparison.to)}` : cur
})

const approved = computed(() => sections.value.filter((s) => s.status === 'approved').length)

function onUpdated(updated: ReviewSection) {
  const current = sections.value.find((s) => s.marketplace === updated.marketplace)
  setSection({ ...updated, comments: current?.comments ?? updated.comments })
}

/* Comments side panel: saved through the API, the panel shows the thread the server returns */
const reviewActions = useReviewActions(() => props.type)
const commentsFor = ref<MarketplaceCode | null>(null)
const commentsOpen = computed({
  get: () => !!commentsFor.value,
  set: (v) => {
    if (!v) commentsFor.value = null
  },
})
const activeSection = computed(() =>
  sections.value.find((s) => s.marketplace === commentsFor.value),
)
const me = computed(() => auth.user?.name ?? 'You')

/** Put the server's copy of a thread into the open section (new thread or updated one) */
function applyThread(mp: MarketplaceCode, thread: Comment) {
  const s = sections.value.find((x) => x.marketplace === mp)
  if (!s) return
  const exists = s.comments.some((c) => c.id === thread.id)
  setSection({
    ...s,
    comments: exists
      ? s.comments.map((c) => (c.id === thread.id ? thread : c))
      : [...s.comments, thread],
  })
}
async function commentAction(run: (mp: MarketplaceCode) => Promise<Comment>) {
  const mp = commentsFor.value
  if (!mp) return
  try {
    applyThread(mp, await run(mp))
  } catch (e) {
    toast.add({ title: apiError(e).message, color: 'error', icon: 'i-lucide-circle-alert' })
  }
}
const addComment = (body: string) => commentAction((mp) => reviewActions.addComment(mp, body))
const reply = (id: string, body: string) =>
  commentAction((mp) => reviewActions.addComment(mp, body, id))
const resolve = (id: string, resolved: boolean) =>
  commentAction((mp) => reviewActions.resolveComment(mp, id, resolved))

/* Version history: restoring copies that version's narrative back as a new version */
const canEdit = useCan('reviews.edit')
const canSend = useCan('reviews.approve')
const historyOpen = ref(false)
const restoring = ref<string | null>(null)
async function restore(id: string, label: string) {
  restoring.value = id
  try {
    onUpdated(await reviewActions.restoreVersion(id))
    historyOpen.value = false
    toast.add({ title: `Restored ${label}`, icon: 'i-lucide-history', color: 'success' })
    await refresh()
  } catch (e) {
    toast.add({ title: apiError(e).message, color: 'error', icon: 'i-lucide-circle-alert' })
  } finally {
    restoring.value = null
  }
}

const sendOpen = ref(false)
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader
      :title="type === 'weekly' ? 'Weekly Review' : 'Monthly Review'"
      :subtitle="subtitle || 'Loading…'"
    >
      <template #actions>
        <UButton
          color="neutral"
          variant="outline"
          size="sm"
          icon="i-lucide-history"
          label="Version history"
          :disabled="!data"
          @click="historyOpen = true"
        />
        <UButton
          v-if="canSend"
          size="sm"
          icon="i-lucide-send"
          label="Send to client"
          :disabled="!data"
          @click="sendOpen = true"
        />
      </template>
    </PageHeader>

    <div v-if="error && !data" class="card">
      <ErrorState :message="friendlyError(error)" :retrying="pending" @retry="refresh()" />
    </div>

    <template v-else-if="!data">
      <SkeletonCard v-for="i in 2" :key="i" variant="text" :rows="8" />
    </template>

    <template v-else>
      <nav
        class="card flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3 text-sm"
        aria-label="Sections"
      >
        <span class="text-muted">
          <span class="font-semibold text-highlighted num">{{ approved }}</span> of
          {{ sections.length }} approved
        </span>
        <span class="h-4 w-px bg-(--ui-border)" aria-hidden="true" />
        <a
          v-for="s in sections"
          :key="s.marketplace"
          :href="`#section-${s.marketplace}`"
          class="inline-flex items-center gap-1.5 rounded-md px-1.5 py-0.5 hover:bg-elevated"
        >
          <MarketplaceFlag :code="s.marketplace" />
          {{ s.marketplace }}
          <StatusChip :status="s.status" size="xs" />
        </a>
      </nav>

      <ReviewSectionCard
        v-for="s in sections"
        :key="s.marketplace"
        :section="s"
        :type="type"
        @updated="onUpdated"
        @comments="commentsFor = s.marketplace"
      />
    </template>

    <SidePanel
      v-model:open="commentsOpen"
      :title="`Comments · ${commentsFor ?? ''}`"
      :description="data?.title"
    >
      <CommentThread
        v-if="activeSection"
        :comments="activeSection.comments"
        :current-user="me"
        @add="addComment"
        @reply="reply"
        @resolve="resolve"
      />
    </SidePanel>

    <SidePanel
      v-model:open="historyOpen"
      title="Version history"
      :description="data?.title"
      size="sm"
    >
      <ol class="relative flex flex-col gap-5 border-l border-default pl-5">
        <li v-for="(v, i) in data?.versions ?? []" :key="v.id" class="relative">
          <span
            class="absolute -left-[25px] top-1 size-2.5 rounded-full ring-4 ring-(--ui-bg)"
            :class="i === 0 ? 'bg-primary' : 'bg-(--ui-border-accented)'"
            aria-hidden="true"
          />
          <p class="text-sm font-medium text-highlighted">
            {{ v.label }} · {{ v.summary }}
            <UBadge v-if="i === 0" label="Current" size="sm" variant="subtle" class="ms-1" />
          </p>
          <p class="text-xs text-muted">
            {{ v.author }} · {{ formatDate(v.createdAt, 'MMM D, h:mm A') }} ·
            <MarketplaceFlag :code="v.marketplace" class="inline-block align-[-1px]" />
            {{ v.marketplace }}
          </p>
          <UButton
            v-if="i > 0 && canEdit"
            size="xs"
            color="neutral"
            variant="link"
            class="px-0"
            icon="i-lucide-rotate-ccw"
            :label="`Restore ${v.label}`"
            :loading="restoring === v.id"
            @click="restore(v.id, v.label)"
          />
        </li>
      </ol>
    </SidePanel>

    <SendToClientModal v-if="data" v-model:open="sendOpen" :doc="{ ...data, sections }" />
  </div>
</template>
