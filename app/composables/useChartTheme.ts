/**
 * Chart colors read from the design tokens in assets/css/main.css, so charts follow the brand
 * color and dark mode. ECharts cannot parse oklch(), so every token is resolved to rgb() by
 * painting it on a 1×1 canvas.
 */

export interface ChartPalette {
  primary: string
  current: string
  previous: string
  lastYear: string
  positive: string
  negative: string
  warning: string
  neutral: string
  grid: string
  axis: string
  text: string
  textMuted: string
  surface: string
  border: string
  /** Categorical series colors */
  series: string[]
}

const TOKENS = {
  primary: '--ui-primary',
  current: '--chart-current',
  previous: '--chart-previous',
  lastYear: '--chart-last-year',
  positive: '--metric-positive',
  negative: '--metric-negative',
  warning: '--metric-warning',
  neutral: '--metric-neutral',
  grid: '--chart-grid',
  axis: '--chart-axis',
  text: '--ui-text-highlighted',
  textMuted: '--ui-text-muted',
  surface: '--ui-bg',
  border: '--ui-border',
} as const

const SERIES_TOKENS = ['--chart-1', '--chart-2', '--chart-3', '--chart-4', '--chart-5', '--chart-6']

/** Server render fallback (charts only draw on the client anyway) */
const FALLBACK: ChartPalette = {
  primary: '#4f46e5',
  current: '#4f46e5',
  previous: '#94a3b8',
  lastYear: '#f59e0b',
  positive: '#10b981',
  negative: '#ef4444',
  warning: '#f59e0b',
  neutral: '#64748b',
  grid: '#e2e8f0',
  axis: '#64748b',
  text: '#0f172a',
  textMuted: '#64748b',
  surface: '#ffffff',
  border: '#e2e8f0',
  series: ['#4f46e5', '#14b8a6', '#f59e0b', '#f43f5e', '#0ea5e9', '#8b5cf6'],
}

let ctx: CanvasRenderingContext2D | null = null

function toRgb(color: string): string {
  if (!color) return ''
  ctx ??= document.createElement('canvas').getContext('2d', { willReadFrequently: true })
  if (!ctx) return color
  ctx.clearRect(0, 0, 1, 1)
  ctx.fillStyle = '#000'
  ctx.fillStyle = color
  ctx.fillRect(0, 0, 1, 1)
  const [r, g, b, a] = ctx.getImageData(0, 0, 1, 1).data
  return a === 255
    ? `rgb(${r}, ${g}, ${b})`
    : `rgba(${r}, ${g}, ${b}, ${((a ?? 255) / 255).toFixed(3)})`
}

function readPalette(): ChartPalette {
  const style = getComputedStyle(document.documentElement)
  const read = (token: string, fallback: string) =>
    toRgb(style.getPropertyValue(token).trim()) || fallback
  const out = { ...FALLBACK }
  for (const [key, token] of Object.entries(TOKENS)) {
    out[key as keyof typeof TOKENS] = read(token, FALLBACK[key as keyof typeof TOKENS])
  }
  out.series = SERIES_TOKENS.map((t, i) => read(t, FALLBACK.series[i]!))
  return out
}

/** Reactive palette; recomputed when the color mode changes. */
export function useChartTheme() {
  const colorMode = useColorMode()
  const palette = useState<ChartPalette>('chart-palette', () => FALLBACK)

  if (import.meta.client) {
    const refresh = () => {
      // Wait one frame so the .dark class has been applied before reading tokens
      requestAnimationFrame(() => (palette.value = readPalette()))
    }
    onMounted(refresh)
    watch(() => colorMode.value, refresh)
  }
  return palette
}

/** Shared axis/tooltip styling so every chart looks the same. */
export function baseChartOptions(p: ChartPalette) {
  return {
    textStyle: { fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif', color: p.textMuted },
    // No chart animation when the OS asks for reduced motion
    animation:
      typeof window === 'undefined' ||
      !window.matchMedia('(prefers-reduced-motion: reduce)').matches,
    animationDuration: 400,
    grid: { left: 8, right: 12, top: 28, bottom: 8, containLabel: true },
    tooltip: {
      trigger: 'axis' as const,
      backgroundColor: p.surface,
      borderColor: p.border,
      borderWidth: 1,
      padding: [8, 10],
      textStyle: { color: p.text, fontSize: 12 },
      extraCssText: 'box-shadow: 0 4px 16px rgba(15,23,42,.08); border-radius: 8px;',
      axisPointer: { type: 'line' as const, lineStyle: { color: p.axis, type: 'dashed' as const } },
    },
    legend: {
      top: 0,
      left: 0,
      icon: 'roundRect',
      itemWidth: 10,
      itemHeight: 10,
      textStyle: { color: p.textMuted, fontSize: 12 },
      inactiveColor: p.grid,
    },
  }
}

export function axisStyle(p: ChartPalette) {
  return {
    axisLine: { lineStyle: { color: p.grid } },
    axisTick: { show: false },
    axisLabel: { color: p.axis, fontSize: 11 },
    splitLine: { lineStyle: { color: p.grid, type: 'dashed' as const } },
  }
}
