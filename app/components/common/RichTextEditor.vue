<script setup lang="ts">
/**
 * Lightweight rich-text editor (bold, italic, lists, link, undo/redo) on contenteditable.
 * Output is always passed through sanitizeHtml(). Pasted content arrives as plain text.
 * Client-only: wrap in <ClientOnly> or render inside a client-rendered parent.
 */
const model = defineModel<string>({ required: true })

const props = withDefaults(
  defineProps<{ readonly?: boolean; label: string; placeholder?: string }>(),
  { readonly: false, placeholder: 'Write the narrative…' },
)

const el = useTemplateRef<HTMLDivElement>('el')
const focused = ref(false)

// Only write into the DOM when the value changes from outside, so the caret never jumps
function syncFromModel() {
  if (el.value && el.value.innerHTML !== model.value) el.value.innerHTML = sanitizeHtml(model.value)
}
onMounted(syncFromModel)
watch(model, () => {
  if (!focused.value) syncFromModel()
})

function onInput() {
  if (el.value) model.value = sanitizeHtml(el.value.innerHTML)
}

function onPaste(e: ClipboardEvent) {
  e.preventDefault()
  const text = e.clipboardData?.getData('text/plain') ?? ''
  document.execCommand('insertText', false, text)
}

// execCommand is deprecated but universally supported and ideal for a tiny toolbar
function exec(cmd: string, value?: string) {
  if (props.readonly) return
  el.value?.focus()
  document.execCommand(cmd, false, value)
  onInput()
}

/* Link popover: remember the text selection, since focusing the URL field clears it */
const linkOpen = ref(false)
const linkUrl = ref('https://')
let savedRange: Range | null = null
const validUrl = computed(() => /^https?:\/\/\S+\.\S+/i.test(linkUrl.value))

watch(linkOpen, (open) => {
  if (!open) return
  const sel = window.getSelection()
  savedRange =
    sel && sel.rangeCount && el.value?.contains(sel.anchorNode)
      ? sel.getRangeAt(0).cloneRange()
      : null
  linkUrl.value = 'https://'
})

function applyLink() {
  if (!validUrl.value) return
  el.value?.focus()
  const sel = window.getSelection()
  if (savedRange && sel) {
    sel.removeAllRanges()
    sel.addRange(savedRange)
  }
  // With no selected text, insert the URL itself as the link text
  if (!savedRange || savedRange.collapsed) document.execCommand('insertText', false, linkUrl.value)
  if (sel && savedRange?.collapsed !== false) {
    const r = sel.getRangeAt(0)
    r.setStart(r.endContainer, Math.max(0, r.endOffset - linkUrl.value.length))
  }
  exec('createLink', linkUrl.value)
  linkOpen.value = false
}

const TOOLS = [
  { cmd: 'bold', icon: 'i-lucide-bold', label: 'Bold (Ctrl+B)' },
  { cmd: 'italic', icon: 'i-lucide-italic', label: 'Italic (Ctrl+I)' },
  { cmd: 'insertUnorderedList', icon: 'i-lucide-list', label: 'Bulleted list' },
  { cmd: 'insertOrderedList', icon: 'i-lucide-list-ordered', label: 'Numbered list' },
]

const isEmpty = computed(() => !htmlToText(model.value).trim())
</script>

<template>
  <div
    class="rounded-md ring ring-default transition-shadow"
    :class="[focused ? 'ring-2 ring-primary' : '', readonly ? 'bg-elevated/40' : 'bg-default']"
  >
    <div
      v-if="!readonly"
      role="toolbar"
      :aria-label="`${label} formatting`"
      class="flex items-center gap-0.5 border-b border-default px-1.5 py-1"
    >
      <UButton
        v-for="t in TOOLS"
        :key="t.cmd"
        :icon="t.icon"
        size="xs"
        color="neutral"
        variant="ghost"
        :aria-label="t.label"
        @mousedown.prevent
        @click="exec(t.cmd)"
      />
      <UPopover v-model:open="linkOpen" :content="{ align: 'start', sideOffset: 6 }">
        <UButton
          icon="i-lucide-link"
          size="xs"
          color="neutral"
          variant="ghost"
          aria-label="Add link"
          @mousedown.prevent
        />
        <template #content>
          <form class="flex items-end gap-2 p-2.5 w-80" @submit.prevent="applyLink">
            <UFormField label="Link URL" size="xs" class="flex-1">
              <UInput
                v-model="linkUrl"
                type="url"
                size="sm"
                class="w-full"
                autofocus
                placeholder="https://"
              />
            </UFormField>
            <UButton type="submit" size="sm" label="Add" :disabled="!validUrl" />
          </form>
        </template>
      </UPopover>
      <span class="mx-1 h-4 w-px bg-(--ui-border)" aria-hidden="true" />
      <UButton
        icon="i-lucide-undo-2"
        size="xs"
        color="neutral"
        variant="ghost"
        aria-label="Undo"
        @mousedown.prevent
        @click="exec('undo')"
      />
      <UButton
        icon="i-lucide-redo-2"
        size="xs"
        color="neutral"
        variant="ghost"
        aria-label="Redo"
        @mousedown.prevent
        @click="exec('redo')"
      />
    </div>
    <div class="relative">
      <div
        ref="el"
        :contenteditable="!readonly"
        role="textbox"
        aria-multiline="true"
        :aria-label="label"
        :aria-readonly="readonly"
        class="prose-review min-h-28 px-3 py-2.5 text-sm leading-relaxed text-default outline-none"
        @input="onInput"
        @paste="onPaste"
        @focus="focused = true"
        @blur="((focused = false), syncFromModel())"
      />
      <p
        v-if="isEmpty && !focused"
        class="pointer-events-none absolute left-3 top-2.5 text-sm text-dimmed"
      >
        {{ placeholder }}
      </p>
    </div>
  </div>
</template>

<style scoped>
.prose-review :deep(p) {
  margin: 0 0 0.6em;
}
.prose-review :deep(p:last-child) {
  margin-bottom: 0;
}
.prose-review :deep(strong) {
  color: var(--ui-text-highlighted);
  font-weight: 600;
}
.prose-review :deep(ul),
.prose-review :deep(ol) {
  margin: 0 0 0.6em 1.25em;
}
.prose-review :deep(ul) {
  list-style: disc;
}
.prose-review :deep(ol) {
  list-style: decimal;
}
.prose-review :deep(a) {
  color: var(--ui-primary);
  text-decoration: underline;
}
</style>
