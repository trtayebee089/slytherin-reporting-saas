// https://nuxt.com/docs/api/configuration/nuxt-config
export default defineNuxtConfig({
  compatibilityDate: '2026-10-01',
  devtools: { enabled: true },

  modules: ['@nuxt/ui', '@nuxt/eslint', '@pinia/nuxt', '@vueuse/nuxt'],

  css: ['~/assets/css/main.css'],

  // Components are referenced by file name (KpiCard, DataTable…), not folder-prefixed
  components: [{ path: '~/components', pathPrefix: false }],

  typescript: {
    strict: true,
    typeCheck: false,
  },

  runtimeConfig: {
    public: {
      // Overridden by NUXT_PUBLIC_API_BASE_URL / NUXT_PUBLIC_USE_MOCKS
      apiBaseUrl: '',
      useMocks: true,
      defaultTimezone: 'Asia/Dhaka',
    },
  },

  colorMode: {
    preference: 'system',
    fallback: 'light',
    storageKey: 'app-color-mode',
  },

  fonts: {
    families: [{ name: 'Inter', provider: 'google', weights: [400, 500, 600, 700] }],
  },

  icon: {
    // Bundle the icon set locally instead of fetching from the Iconify API
    serverBundle: { collections: ['lucide'] },
    clientBundle: { scan: true },
  },

  app: {
    head: {
      htmlAttrs: { lang: 'en' },
      link: [{ rel: 'icon', type: 'image/svg+xml', href: '/logo.svg' }],
    },
  },

  vite: {
    // Pre-bundle so Vite never re-optimizes (and reloads) on first chart render
    optimizeDeps: {
      include: [
        'dayjs',
        'dayjs/plugin/isoWeek',
        'dayjs/plugin/timezone',
        'dayjs/plugin/utc',
        'vue-echarts',
        'echarts/core',
        'echarts/charts',
        'echarts/components',
        'echarts/renderers',
      ],
    },
  },

  eslint: {
    config: { stylistic: false },
  },
})
