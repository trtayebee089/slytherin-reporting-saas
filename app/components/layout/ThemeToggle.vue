<script setup lang="ts">
import type { DropdownMenuItem } from '@nuxt/ui'

const colorMode = useColorMode()

const MODES = [
  { value: 'light', label: 'Light', icon: 'i-lucide-sun' },
  { value: 'dark', label: 'Dark', icon: 'i-lucide-moon' },
  { value: 'system', label: 'System', icon: 'i-lucide-monitor' },
] as const

const current = computed(() => MODES.find((m) => m.value === colorMode.preference) ?? MODES[2])

const items = computed<DropdownMenuItem[]>(() =>
  MODES.map((m) => ({
    label: m.label,
    icon: m.icon,
    type: 'checkbox',
    checked: colorMode.preference === m.value,
    onSelect: () => {
      colorMode.preference = m.value
    },
  })),
)
</script>

<template>
  <!-- Preference lives in localStorage, so only the client knows the right icon -->
  <ClientOnly>
    <UDropdownMenu :items="items" :content="{ align: 'end' }">
      <UButton
        color="neutral"
        variant="ghost"
        :icon="current.icon"
        :aria-label="`Theme: ${current.label}. Change theme`"
      />
    </UDropdownMenu>
    <template #fallback>
      <UButton
        color="neutral"
        variant="ghost"
        icon="i-lucide-monitor"
        aria-label="Change theme"
        disabled
      />
    </template>
  </ClientOnly>
</template>
