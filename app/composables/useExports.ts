/**
 * Registry of exportable things on the current page. Charts and tables register on mount
 * (client only) so the top bar Export menu always lists what is actually visible.
 */
export interface ChartExport {
  id: string
  title: () => string
  toDataURL: () => string | undefined
}

export interface TableExport {
  id: string
  title: () => string
  exportCsv: () => void
}

const charts = shallowReactive(new Map<string, ChartExport>())
const tables = shallowReactive(new Map<string, TableExport>())

/** Title of the card a chart or table sits in, falling back to a default */
export function sectionTitle(el: Element | null | undefined, fallback: string) {
  return el?.closest('section, article')?.querySelector('h2')?.textContent?.trim() || fallback
}

export function useExportRegistry() {
  return { charts, tables }
}

export function registerChart(entry: ChartExport) {
  onMounted(() => charts.set(entry.id, entry))
  onBeforeUnmount(() => charts.delete(entry.id))
}

export function registerTable(entry: TableExport) {
  onMounted(() => tables.set(entry.id, entry))
  onBeforeUnmount(() => tables.delete(entry.id))
}

/** Stack every chart on the page into one PNG with titles, then download it. */
export async function downloadChartsPng(
  filename: string,
  heading: string,
  background: string,
  text: string,
) {
  const entries = [...charts.values()]
    .map((c) => ({ title: c.title(), url: c.toDataURL() }))
    .filter((c): c is { title: string; url: string } => !!c.url)
  if (!entries.length) return false

  const images = await Promise.all(
    entries.map(
      (e) =>
        new Promise<{ title: string; img: HTMLImageElement }>((resolve, reject) => {
          const img = new Image()
          img.onload = () => resolve({ title: e.title, img })
          img.onerror = reject
          img.src = e.url
        }),
    ),
  )

  const pad = 48
  const titleH = 56
  const width = Math.max(...images.map((i) => i.img.width)) + pad * 2
  const height = 120 + images.reduce((s, i) => s + titleH + i.img.height + pad, 0)
  const canvas = document.createElement('canvas')
  canvas.width = width
  canvas.height = height
  const ctx = canvas.getContext('2d')!
  ctx.fillStyle = background
  ctx.fillRect(0, 0, width, height)
  ctx.fillStyle = text
  ctx.font = '600 40px Inter, system-ui, sans-serif'
  ctx.fillText(heading, pad, 80)

  let y = 120
  for (const { title, img } of images) {
    ctx.font = '600 28px Inter, system-ui, sans-serif'
    ctx.fillText(title, pad, y + 36)
    y += titleH
    ctx.drawImage(img, pad, y)
    y += img.height + pad
  }

  const a = document.createElement('a')
  a.href = canvas.toDataURL('image/png')
  a.download = filename.endsWith('.png') ? filename : `${filename}.png`
  a.click()
  return true
}
