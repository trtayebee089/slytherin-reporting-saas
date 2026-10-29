<script setup lang="ts">
/**
 * Threaded comments with replies and resolve. The parent owns the data;
 * this component emits `add` / `reply` / `resolve` and renders optimistically.
 */
import type { Comment } from '~/types/api'

const props = withDefaults(
  defineProps<{
    comments: Comment[]
    currentUser?: string
    showResolved?: boolean
    placeholder?: string
  }>(),
  { currentUser: 'Demo User', showResolved: true, placeholder: 'Add a comment…' },
)

const emit = defineEmits<{
  add: [body: string]
  reply: [commentId: string, body: string]
  resolve: [commentId: string, resolved: boolean]
}>()

const draft = ref('')
const replyTo = ref<string | null>(null)
const replyDraft = ref('')

const visible = computed(() =>
  props.showResolved ? props.comments : props.comments.filter((c) => !c.resolved),
)

function initials(name: string) {
  return name
    .split(' ')
    .map((w) => w[0])
    .join('')
    .slice(0, 2)
    .toUpperCase()
}

const ago = (iso: string) => formatRelative(iso)

function submit() {
  const body = draft.value.trim()
  if (!body) return
  emit('add', body)
  draft.value = ''
}

function submitReply(id: string) {
  const body = replyDraft.value.trim()
  if (!body) return
  emit('reply', id, body)
  replyDraft.value = ''
  replyTo.value = null
}
</script>

<template>
  <div class="flex flex-col gap-4">
    <p v-if="!visible.length" class="text-sm text-muted">No comments yet.</p>

    <ul class="flex flex-col gap-4">
      <li
        v-for="c in visible"
        :key="c.id"
        class="flex gap-3"
        :class="c.resolved ? 'opacity-60' : ''"
      >
        <UAvatar
          :text="initials(c.author)"
          size="sm"
          color="neutral"
          class="shrink-0"
          :alt="c.author"
        />
        <div class="flex-1 min-w-0">
          <div class="flex items-center gap-2 text-xs">
            <span class="font-medium text-highlighted">{{ c.author }}</span>
            <time :datetime="c.createdAt" class="text-dimmed">{{ ago(c.createdAt) }}</time>
            <StatusChip v-if="c.resolved" status="resolved" size="xs" />
          </div>
          <p class="mt-0.5 text-sm text-default whitespace-pre-line">{{ c.body }}</p>

          <ul v-if="c.replies.length" class="mt-2 flex flex-col gap-2 border-l border-default pl-3">
            <li v-for="r in c.replies" :key="r.id" class="text-sm">
              <span class="text-xs font-medium text-highlighted">{{ r.author }}</span>
              <time :datetime="r.createdAt" class="ms-2 text-xs text-dimmed">{{
                ago(r.createdAt)
              }}</time>
              <p class="text-default">{{ r.body }}</p>
            </li>
          </ul>

          <div class="mt-1.5 flex gap-1">
            <UButton
              size="xs"
              variant="link"
              color="neutral"
              class="px-0"
              label="Reply"
              @click="replyTo = replyTo === c.id ? null : c.id"
            />
            <UButton
              size="xs"
              variant="link"
              color="neutral"
              :label="c.resolved ? 'Reopen' : 'Resolve'"
              @click="emit('resolve', c.id, !c.resolved)"
            />
          </div>

          <form v-if="replyTo === c.id" class="mt-2 flex gap-2" @submit.prevent="submitReply(c.id)">
            <UInput
              v-model="replyDraft"
              size="sm"
              placeholder="Write a reply…"
              class="flex-1"
              autofocus
              :aria-label="`Reply to ${c.author}`"
            />
            <UButton type="submit" size="sm" label="Reply" :disabled="!replyDraft.trim()" />
          </form>
        </div>
      </li>
    </ul>

    <form class="flex flex-col gap-2 border-t border-default pt-4" @submit.prevent="submit">
      <UTextarea
        v-model="draft"
        :placeholder="placeholder"
        :rows="2"
        autoresize
        aria-label="New comment"
        @keydown.meta.enter="submit"
        @keydown.ctrl.enter="submit"
      />
      <div class="flex items-center justify-between">
        <span class="text-xs text-dimmed">Ctrl + Enter to send</span>
        <UButton
          type="submit"
          size="sm"
          icon="i-lucide-send"
          label="Comment"
          :disabled="!draft.trim()"
        />
      </div>
    </form>
  </div>
</template>
