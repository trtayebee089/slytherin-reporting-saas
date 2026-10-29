<script setup lang="ts">
withDefaults(
  defineProps<{
    variant?: 'kpi' | 'chart' | 'table' | 'list' | 'text'
    rows?: number
    height?: number
    /** Render inside a card frame */
    framed?: boolean
  }>(),
  { variant: 'chart', rows: 5, height: 280, framed: true },
)
</script>

<template>
  <component
    :is="framed ? 'div' : 'span'"
    :class="framed ? 'card p-4 block' : 'block'"
    aria-busy="true"
    aria-live="polite"
  >
    <span class="sr-only">Loading…</span>
    <div v-if="variant === 'kpi'" class="flex flex-col gap-2">
      <USkeleton class="h-4 w-24" />
      <USkeleton class="h-8 w-36" />
      <USkeleton class="h-3 w-28" />
      <USkeleton class="h-8 w-full" />
    </div>
    <div v-else-if="variant === 'chart'" class="flex flex-col gap-3">
      <div class="flex gap-3">
        <USkeleton class="h-3 w-16" />
        <USkeleton class="h-3 w-16" />
        <USkeleton class="h-3 w-16" />
      </div>
      <div class="flex items-end gap-1.5" :style="{ height: `${height}px` }">
        <USkeleton
          v-for="i in 24"
          :key="i"
          class="flex-1 rounded-sm"
          :style="{ height: `${30 + ((i * 37) % 60)}%` }"
        />
      </div>
    </div>
    <div v-else-if="variant === 'table'" class="flex flex-col gap-2">
      <USkeleton class="h-8 w-full" />
      <USkeleton v-for="i in rows" :key="i" class="h-6 w-full opacity-70" />
    </div>
    <div v-else-if="variant === 'list'" class="flex flex-col gap-3">
      <div v-for="i in rows" :key="i" class="flex items-center gap-3">
        <USkeleton class="size-8 rounded-full" />
        <div class="flex-1 flex flex-col gap-1.5">
          <USkeleton class="h-3 w-2/3" />
          <USkeleton class="h-3 w-1/3" />
        </div>
      </div>
    </div>
    <div v-else class="flex flex-col gap-2">
      <USkeleton
        v-for="i in rows"
        :key="i"
        class="h-3"
        :style="{ width: `${60 + ((i * 23) % 40)}%` }"
      />
    </div>
  </component>
</template>
