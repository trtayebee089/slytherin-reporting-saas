<script setup lang="ts">
/**
 * Presentation mode. Wraps the page; when `ui.presentMode` is on, the layout hides the
 * sidebar and filters, type gets larger, and ←/→ (or PageUp/PageDown, Space) step through
 * every element marked `data-present-section`. Esc exits.
 */
const ui = useUiStore()
const root = useTemplateRef<HTMLElement>('root')
const index = ref(0)
const count = ref(0)

function sections(): HTMLElement[] {
  return root.value ? [...root.value.querySelectorAll<HTMLElement>('[data-present-section]')] : []
}

function go(i: number) {
  const list = sections()
  count.value = list.length
  if (!list.length) return
  index.value = Math.max(0, Math.min(list.length - 1, i))
  const el = list[index.value]!
  el.scrollIntoView({ behavior: 'smooth', block: 'start' })
  list.forEach((s) => s.classList.toggle('present-active', s === el))
}

function exit() {
  ui.presentMode = false
}

function onKey(e: KeyboardEvent) {
  if (!ui.presentMode) return
  const target = e.target as HTMLElement | null
  if (target?.closest('input, textarea, [contenteditable="true"]')) return
  if (['ArrowRight', 'ArrowDown', 'PageDown', ' '].includes(e.key)) {
    e.preventDefault()
    go(index.value + 1)
  } else if (['ArrowLeft', 'ArrowUp', 'PageUp'].includes(e.key)) {
    e.preventDefault()
    go(index.value - 1)
  } else if (e.key === 'Home') {
    go(0)
  } else if (e.key === 'End') {
    go(sections().length - 1)
  } else if (e.key === 'Escape') {
    exit()
  }
}

if (import.meta.client) {
  useEventListener(window, 'keydown', onKey)
  // Leaving browser full screen (Esc) also leaves present mode
  useEventListener(document, 'fullscreenchange', () => {
    if (!document.fullscreenElement && ui.presentMode) exit()
  })

  watch(
    () => ui.presentMode,
    async (on) => {
      document.documentElement.classList.toggle('present-mode', on)
      if (on) {
        // Don't wait: the request can stay pending when the button that triggered it disappears
        void document.documentElement.requestFullscreen?.().catch(() => {})
        await nextTick()
        go(0)
      } else {
        sections().forEach((s) => s.classList.remove('present-active'))
        if (document.fullscreenElement) await document.exitFullscreen().catch(() => {})
      }
    },
  )
  onBeforeUnmount(() => document.documentElement.classList.remove('present-mode'))
}
</script>

<template>
  <div ref="root" class="contents">
    <slot />
    <Transition
      enter-active-class="transition duration-200"
      enter-from-class="opacity-0 translate-y-2"
      leave-active-class="transition duration-150"
      leave-to-class="opacity-0 translate-y-2"
    >
      <div
        v-if="ui.presentMode"
        role="toolbar"
        aria-label="Presentation controls"
        class="fixed bottom-5 left-1/2 -translate-x-1/2 z-50 flex items-center gap-1 rounded-full bg-inverted/90 text-inverted px-2 py-1.5 shadow-lg backdrop-blur"
      >
        <UButton
          icon="i-lucide-chevron-left"
          color="neutral"
          variant="link"
          class="text-inverted"
          aria-label="Previous section"
          @click="go(index - 1)"
        />
        <span class="text-sm num px-1" aria-live="polite">
          {{ count ? index + 1 : 0 }} / {{ count }}
        </span>
        <UButton
          icon="i-lucide-chevron-right"
          color="neutral"
          variant="link"
          class="text-inverted"
          aria-label="Next section"
          @click="go(index + 1)"
        />
        <span class="mx-1 h-4 w-px bg-inverted/30" aria-hidden="true" />
        <UButton
          icon="i-lucide-x"
          color="neutral"
          variant="link"
          class="text-inverted"
          label="Exit"
          @click="exit"
        />
      </div>
    </Transition>
  </div>
</template>
