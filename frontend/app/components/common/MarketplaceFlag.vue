<script setup lang="ts">
import type { MarketplaceCode } from '~/config/app'

withDefaults(defineProps<{ code: MarketplaceCode; size?: 'sm' | 'md' }>(), { size: 'sm' })
</script>

<!-- Simplified inline flags: emoji flags do not render on Windows -->
<template>
  <svg
    viewBox="0 0 24 16"
    :class="[
      size === 'sm' ? 'h-3 w-[18px]' : 'h-4 w-6',
      'shrink-0 rounded-[2px] ring-1 ring-black/10',
    ]"
    aria-hidden="true"
  >
    <template v-if="code === 'US'">
      <rect width="24" height="16" fill="#fff" />
      <g fill="#b22234">
        <rect y="0" width="24" height="1.23" />
        <rect y="2.46" width="24" height="1.23" />
        <rect y="4.92" width="24" height="1.23" />
        <rect y="7.38" width="24" height="1.23" />
        <rect y="9.85" width="24" height="1.23" />
        <rect y="12.31" width="24" height="1.23" />
        <rect y="14.77" width="24" height="1.23" />
      </g>
      <rect width="10" height="8.6" fill="#3c3b6e" />
    </template>
    <template v-else-if="code === 'UK'">
      <rect width="24" height="16" fill="#012169" />
      <path d="M0 0L24 16M24 0L0 16" stroke="#fff" stroke-width="3.2" />
      <path d="M0 0L24 16M24 0L0 16" stroke="#c8102e" stroke-width="1.2" />
      <path d="M12 0V16M0 8H24" stroke="#fff" stroke-width="5" />
      <path d="M12 0V16M0 8H24" stroke="#c8102e" stroke-width="3" />
    </template>
    <template v-else-if="code === 'CA'">
      <rect width="24" height="16" fill="#fff" />
      <rect width="6" height="16" fill="#d52b1e" />
      <rect x="18" width="6" height="16" fill="#d52b1e" />
      <path
        d="M12 3.2l.9 1.9 1-.5-.4 2.4 1.4-1.3.3.9 1.4-.3-.5 1.5.6.3-2.4 1.9.3.9-2.2-.3V13h-.8v-2.4l-2.2.3.3-.9-2.4-1.9.6-.3-.5-1.5 1.4.3.3-.9 1.4 1.3-.4-2.4 1 .5z"
        fill="#d52b1e"
      />
    </template>
    <template v-else>
      <rect width="24" height="16" fill="#012169" />
      <g transform="scale(.5)">
        <path d="M0 0L24 16M24 0L0 16" stroke="#fff" stroke-width="3.2" />
        <path d="M12 0V16M0 8H24" stroke="#fff" stroke-width="5" />
        <path d="M12 0V16M0 8H24" stroke="#c8102e" stroke-width="3" />
      </g>
      <g fill="#fff">
        <circle cx="6" cy="12.2" r="1.3" />
        <circle cx="18" cy="3.2" r=".7" />
        <circle cx="15.5" cy="7" r=".7" />
        <circle cx="20.5" cy="6.4" r=".7" />
        <circle cx="18" cy="12.6" r=".8" />
      </g>
    </template>
  </svg>
</template>
