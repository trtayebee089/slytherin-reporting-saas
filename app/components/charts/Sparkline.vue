<script setup lang="ts">
/**
 * Tiny trend line for KPI cards. Plain SVG (not ECharts) so it renders on the server
 * without a loading flash and costs nothing when a page shows dozens of them.
 */
const props = withDefaults(
  defineProps<{
    data: Array<number | null>
    tone?: 'positive' | 'negative' | 'neutral' | 'primary'
    height?: number
    /** Optional horizontal reference (e.g. a TACoS ceiling) */
    reference?: number | null
  }>(),
  { tone: 'primary', height: 32, reference: null },
)

const W = 120
const id = useId()

const geometry = computed(() => {
  const values = props.data.filter((v): v is number => v !== null && Number.isFinite(v))
  if (values.length < 2) return null
  const all = props.reference !== null ? [...values, props.reference] : values
  const min = Math.min(...all)
  const max = Math.max(...all)
  const span = max - min || 1
  const h = props.height
  const y = (v: number) => h - 2 - ((v - min) / span) * (h - 4)
  const step = W / (props.data.length - 1)
  const pts = props.data.map((v, i) => (v === null ? null : ([i * step, y(v)] as const)))
  const line = pts.reduce((d, pt, i) => {
    if (!pt) return d
    const prev = pts[i - 1]
    return `${d}${prev ? 'L' : 'M'}${pt[0].toFixed(1)},${pt[1].toFixed(1)}`
  }, '')
  const valid = pts.filter((pt): pt is readonly [number, number] => !!pt)
  const area = `${line}L${valid.at(-1)![0].toFixed(1)},${h}L${valid[0]![0].toFixed(1)},${h}Z`
  return {
    line,
    area,
    last: valid.at(-1)!,
    ref: props.reference !== null ? y(props.reference) : null,
  }
})

const color = computed(
  () =>
    ({
      positive: 'var(--metric-positive)',
      negative: 'var(--metric-negative)',
      neutral: 'var(--metric-neutral)',
      primary: 'var(--ui-primary)',
    })[props.tone],
)
</script>

<template>
  <svg
    :viewBox="`0 0 ${W} ${height}`"
    preserveAspectRatio="none"
    class="w-full overflow-visible"
    :style="{ height: `${height}px` }"
    aria-hidden="true"
  >
    <template v-if="geometry">
      <defs>
        <linearGradient :id="`${id}-fill`" x1="0" x2="0" y1="0" y2="1">
          <stop offset="0%" :stop-color="color" stop-opacity="0.18" />
          <stop offset="100%" :stop-color="color" stop-opacity="0" />
        </linearGradient>
      </defs>
      <line
        v-if="geometry.ref !== null"
        x1="0"
        :x2="W"
        :y1="geometry.ref"
        :y2="geometry.ref"
        stroke="var(--metric-warning)"
        stroke-width="1"
        stroke-dasharray="3 3"
        vector-effect="non-scaling-stroke"
      />
      <path :d="geometry.area" :fill="`url(#${id}-fill)`" />
      <path
        :d="geometry.line"
        fill="none"
        :stroke="color"
        stroke-width="1.75"
        stroke-linejoin="round"
        stroke-linecap="round"
        vector-effect="non-scaling-stroke"
      />
    </template>
  </svg>
</template>
