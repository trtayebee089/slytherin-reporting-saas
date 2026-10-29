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

// Local copy so saves and comments update instantly
const sections = ref<ReviewSection[]>([])
watch(
  () => data.value?.sections,
  (s) =>
    (sections.value = s
      ? s.map((x) => ({
          ...x,
          comments: x.comments.map((c) => ({ ...c, replies: [...c.replies] })),
        }))
      : []),
  { immediate: true },
)

const subtitle = computed(() => {
  const p = data.value?.period
  if (!p) return ''
  const cur = formatPeriod(p.current.from, p.current.to)
  return p.comparison ? `${cur} vs ${formatPeriod(p.comparison.from, p.comparison.to)}` : cur
})

const approved = computed(() => sections.value.filter((s) => s.status === 'approved').length)

function onUpdated(updated: ReviewSection) {
  sections.value = sections.value.map((s) =>
    s.marketplace === updated.marketplace ? { ...updated, comments: s.comments } : s,
  )
}

/* Comments side panel. TODO(backend): POST/PATCH /reviews/:type/:marketplace/comments */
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

function addComment(body: string) {
  activeSection.value?.comments.push({
    id: crypto.randomUUID(),
    author: me.value,
    body,
    createdAt: new Date().toISOString(),
    resolved: false,
    replies: [],
  } satisfies Comment)
}
function reply(id: string, body: string) {
  activeSection.value?.comments
    .find((c) => c.id === id)
    ?.replies.push({
      id: crypto.randomUUID(),
      author: me.value,
      body,
      createdAt: new Date().toISOString(),
    })
}
function resolve(id: string, resolved: boolean) {
  const c = activeSection.value?.comments.find((x) => x.id === id)
  if (c) c.resolved = resolved
}

/* Version history (mock) */
const historyOpen = ref(false)
function restore(label: string) {
  historyOpen.value = false
  toast.add({
    title: `Restored ${label}`,
    description: 'Demo only: content was not changed.',
    icon: 'i-lucide-history',
  })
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
            v-if="i > 0"
            size="xs"
            color="neutral"
            variant="link"
            class="px-0"
            icon="i-lucide-rotate-ccw"
            :label="`Restore ${v.label}`"
            @click="restore(v.label)"
          />
        </li>
      </ol>
    </SidePanel>

    <SendToClientModal v-if="data" v-model:open="sendOpen" :doc="{ ...data, sections }" />
  </div>
</template>
