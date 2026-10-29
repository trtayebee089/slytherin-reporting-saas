<script setup lang="ts">
useHead({ title: 'Ask the Data' })

const auth = useAuthStore()
const periodLabel = usePeriodLabel()
const { turns, ask, suggestions, clear } = useAsk()

const question = ref('')
const thread = useTemplateRef<HTMLElement>('thread')
const busy = computed(() => turns.value.some((t) => t.pending))

async function submit(q = question.value) {
  const text = q.trim()
  if (!text || busy.value) return
  question.value = ''
  const done = ask(text)
  await nextTick()
  thread.value?.lastElementChild?.scrollIntoView({ behavior: 'smooth', block: 'start' })
  await done
}

function onKeydown(e: KeyboardEvent) {
  if (e.key === 'Enter' && !e.shiftKey) {
    e.preventDefault()
    void submit()
  }
}

const initials = computed(() =>
  (auth.user?.name ?? 'You')
    .split(' ')
    .map((w) => w[0])
    .join('')
    .slice(0, 2),
)
</script>

<template>
  <div class="flex flex-col gap-6 max-w-4xl w-full mx-auto">
    <PageHeader
      title="Ask the Data"
      :subtitle="`Answers use your current filters · ${periodLabel}`"
    >
      <template v-if="turns.length" #actions>
        <UButton
          color="neutral"
          variant="ghost"
          size="sm"
          icon="i-lucide-eraser"
          label="Clear conversation"
          @click="clear"
        />
      </template>
    </PageHeader>

    <!-- Empty state with suggestions -->
    <div v-if="!turns.length" class="card p-6 flex flex-col items-center text-center gap-4">
      <div class="grid size-12 place-items-center rounded-full bg-primary/10 text-primary">
        <UIcon name="i-lucide-sparkles" class="size-6" />
      </div>
      <div>
        <p class="text-base font-semibold text-highlighted">What do you want to know?</p>
        <p class="text-sm text-muted">
          Ask in plain English. Each answer shows the query it ran, so you can check it.
        </p>
      </div>
      <div class="flex flex-wrap justify-center gap-2 max-w-2xl">
        <UButton
          v-for="s in suggestions.data.value ?? []"
          :key="s"
          color="neutral"
          variant="outline"
          size="sm"
          :label="s"
          @click="submit(s)"
        />
      </div>
    </div>

    <!-- Conversation -->
    <ol
      v-else
      ref="thread"
      class="flex flex-col gap-6"
      aria-live="polite"
      aria-label="Conversation"
    >
      <li v-for="t in turns" :key="t.id" class="flex flex-col gap-3 scroll-mt-4">
        <div class="flex justify-end gap-2">
          <p
            class="max-w-[80%] rounded-2xl rounded-tr-sm bg-primary px-4 py-2 text-sm text-inverted"
          >
            {{ t.question }}
          </p>
          <UAvatar
            :text="initials"
            size="sm"
            color="primary"
            class="shrink-0"
            :alt="auth.user?.name"
          />
        </div>
        <div class="flex gap-2">
          <div
            class="grid size-8 shrink-0 place-items-center rounded-full bg-primary/10 text-primary"
          >
            <UIcon name="i-lucide-sparkles" class="size-4" />
          </div>
          <div class="card flex-1 min-w-0 p-4">
            <div v-if="t.pending" class="flex flex-col gap-2" aria-busy="true">
              <span class="sr-only">Working on it…</span>
              <USkeleton class="h-3 w-3/4" />
              <USkeleton class="h-3 w-1/2" />
              <USkeleton class="h-40 w-full mt-2" />
            </div>
            <ErrorState
              v-else-if="t.error"
              compact
              :message="t.error"
              @retry="submit(t.question)"
            />
            <AskAnswer v-else-if="t.response" :response="t.response" @ask="submit" />
          </div>
        </div>
      </li>
    </ol>

    <!-- Composer -->
    <form
      class="sticky bottom-4 card p-2 flex items-end gap-2 shadow-lg"
      @submit.prevent="submit()"
    >
      <UTextarea
        v-model="question"
        :rows="1"
        :maxrows="5"
        autoresize
        variant="none"
        placeholder="e.g. What were my top 5 products by sales?"
        class="flex-1"
        aria-label="Your question"
        @keydown="onKeydown"
      />
      <UButton
        type="submit"
        icon="i-lucide-arrow-up"
        aria-label="Ask"
        :loading="busy"
        :disabled="!question.trim()"
      />
    </form>
  </div>
</template>
