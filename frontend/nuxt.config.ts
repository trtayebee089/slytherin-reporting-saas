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
      // Overridden by NUXT_PUBLIC_API_BASE_URL (the Laravel API, including /api)
      apiBaseUrl: '',
      defaultTimezone: 'Asia/Dhaka',
      // NUXT_PUBLIC_TARGET_PLANNER_MOCK=true serves the Target Planner from in-browser sample
      // data (app/utils/targetsMock.ts); every other page still uses the API
      targetPlannerMock: false,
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

  // Production build for Hostinger shared hosting (no long-running Node process): a static SPA
  // served by LiteSpeed from public_html. Build with `pnpm generate:hostinger` (see
  // docs/deployment-hostinger.md). The token is a client-readable cookie, so nothing needs SSR.
  $env: {
    hostinger: {
      ssr: false,
      devtools: { enabled: false },
      runtimeConfig: {
        public: {
          // NUXT_PUBLIC_API_BASE_URL still overrides this at build time
          apiBaseUrl: 'https://analyticsapi.zonhack.com/api',
        },
      },
    },
  },
})
