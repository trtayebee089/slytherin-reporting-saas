<script setup lang="ts">
/**
 * "Ask the Data" box for the top of the Overview. Shares the conversation with the full
 * /ask page (useAsk keeps it in app state), shows the latest answer inline and links through
 * for the full thread. Answers use the current client and filters unless the question names
 * its own marketplace or dates.
 */
const { turns, ask, suggestions, clear } = useAsk()
const filters = useFiltersStore()

const question = ref('')
const busy = computed(() => turns.value.some((t) => t.pending))
const latest = computed(() => turns.value.at(-1) ?? null)
const earlier = computed(() => Math.max(0, turns.value.length - 1))

async function submit(q = question.value) {
  const text = q.trim()
  if (!text || busy.value) return
  question.value = ''
  await ask(text)
}

function onKeydown(e: KeyboardEvent) {
  if (e.key === 'Enter' && !e.shiftKey) {
    e.preventDefault()
    void submit()
  }
}

const engineLabel = computed(() => {
  const e = latest.value?.response?.engine
  return !e || e === 'rules' ? 'Built-in engine' : e
})
</script>

<template>
  <section class="card overflow-hidden" aria-labelledby="ask-panel-title" data-present-section>
    <div
      class="flex flex-col gap-3 border-b border-default bg-gradient-to-r from-primary/8 via-primary/3 to-transparent px-4 py-3"
    >
      <div class="flex flex-wrap items-center justify-between gap-2">
        <div class="flex items-center gap-2">
          <div class="grid size-7 place-items-center rounded-full bg-primary/15 text-primary">
            <UIcon name="i-lucide-sparkles" class="size-4" />
          </div>
          <h2 id="ask-panel-title" class="text-sm font-semibold text-highlighted">Ask the Data</h2>
          <span class="hidden sm:inline text-xs text-muted">
            Sales, PPC, TACoS, profit — by marketplace or date range
          </span>
        </div>
        <div class="flex items-center gap-1">
          <UButton
            v-if="turns.length"
            size="xs"
            color="neutral"
            variant="ghost"
            icon="i-lucide-eraser"
            label="Clear"
            @click="clear"
          />
          <UButton
            size="xs"
            color="neutral"
            variant="ghost"
            trailing-icon="i-lucide-arrow-up-right"
            :label="earlier ? `Full conversation (${turns.length})` : 'Open full page'"
            :to="{ path: '/ask', query: filters.urlQuery }"
          />
        </div>
      </div>

      <form class="flex items-end gap-2" @submit.prevent="submit()">
        <UTextarea
          v-model="question"
          :rows="1"
          :maxrows="4"
          autoresize
          placeholder="e.g. What was PPC spend and ACOS in the UK last month?"
          class="flex-1"
          aria-label="Ask a question about your data"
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

      <div v-if="!latest" class="flex flex-wrap gap-1.5">
        <UButton
          v-for="s in (suggestions.data.value ?? []).slice(0, 5)"
          :key="s"
          size="xs"
          color="neutral"
          variant="outline"
          :label="s"
          @click="submit(s)"
        />
      </div>
    </div>

    <div v-if="latest" class="flex flex-col gap-3 p-4" aria-live="polite">
      <div class="flex items-start justify-between gap-3">
        <p class="text-sm font-medium text-highlighted">
          <UIcon
            name="i-lucide-message-circle-question"
            class="mr-1 size-4 align-[-3px] text-muted"
          />
          {{ latest.question }}
        </p>
        <span v-if="latest.response" class="shrink-0 text-[11px] text-dimmed">{{
          engineLabel
        }}</span>
      </div>
      <div v-if="latest.pending" class="flex flex-col gap-2" aria-busy="true">
        <span class="sr-only">Working on it…</span>
        <USkeleton class="h-3 w-3/4" />
        <USkeleton class="h-3 w-1/2" />
        <USkeleton class="h-24 w-full mt-1" />
      </div>
      <ErrorState
        v-else-if="latest.error"
        compact
        :message="latest.error"
        @retry="submit(latest.question)"
      />
      <AskAnswer v-else-if="latest.response" :response="latest.response" @ask="submit" />
    </div>
  </section>
</template>
