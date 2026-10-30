// Captures representative responses from the Nuxt mock API into tests/Fixtures/mock/*.json.
// MockContractTest compares their shape (keys and value types) with the real API's responses.
//
// Usage (with the front end running in mock mode):
//   node tests/Fixtures/capture-mock.mjs http://localhost:3000/api/mock
import { mkdir, writeFile } from 'node:fs/promises'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

const base = process.argv[2] ?? 'http://localhost:3000/api/mock'
const out = join(dirname(fileURLToPath(import.meta.url)), 'mock')
const f = 'client=wavesrx&marketplace=ALL&from=2026-10-08&to=2026-10-21&compare=previous'
const headers = { Authorization: 'Bearer capture', 'Content-Type': 'application/json' }

async function get(path) {
  const res = await fetch(base + path, { headers })
  if (!res.ok) throw new Error(`${path} → ${res.status}`)
  return res.json()
}
async function send(method, path, body) {
  const res = await fetch(base + path, { method, headers, body: JSON.stringify(body) })
  if (!res.ok) throw new Error(`${method} ${path} → ${res.status}`)
  return res.json()
}
async function upload(path, fields, filename, content) {
  const form = new FormData()
  for (const [k, v] of Object.entries(fields)) form.append(k, v)
  form.append('file', new Blob([content], { type: 'text/csv' }), filename)
  const res = await fetch(base + path, { method: 'POST', headers: { Authorization: headers.Authorization }, body: form })
  if (!res.ok) throw new Error(`upload ${path} → ${res.status}`)
  return res.json()
}

// Data Feeder: same CSV as MockContractTest uses on the real API
const FEEDER_CSV = 'Date,Sales,Units,PPC Cost,PPC Sales,PPC Orders,PPC Units,PPC Impressions,PPC Clicks\n2026-10-01,100.50,4,10,30,2,2,500,20\n2026-10-02,oops,1,1,1,1,1,1,1\n'
const uploaded = await upload('/data-feeder/imports?client=wavesrx', { importType: 'marketplace_daily_metrics', source: 'generic', market: 'US' }, 'feeder.csv', FEEDER_CSV)
const previewed = await send('POST', `/data-feeder/imports/${uploaded.id}/preview?client=wavesrx`, {})
const fee = await send('POST', '/data-feeder/fees?client=wavesrx', { market: 'US', category: 'awd_storage_fee', periodStart: '2026-10-08', periodEnd: '2026-10-21', amount: 120.5, currency: 'USD', referenceType: 'settlement', reference: 'S-1', notes: 'n', sourceDescription: 's' })
await send('PUT', `/data-feeder/fees/${fee.entryId}?client=wavesrx`, { market: 'US', category: 'awd_storage_fee', periodStart: '2026-10-08', periodEnd: '2026-10-21', amount: 125, currency: 'USD', referenceType: 'settlement', reference: 'S-1', notes: 'n', sourceDescription: 's', reason: 'Invoice' })
const firstAsin = (await get(`/products/options?client=wavesrx&marketplace=ALL`)).find((o) => !o.isParent).asin
const cost = await send('POST', '/data-feeder/cogs?client=wavesrx', { asin: firstAsin, marketplace: 'US', unitCost: 8, currency: 'USD', effectiveFrom: '2026-01-01', supplierCost: 6, notes: 'n', reference: 'PO-1' })

const options = await get(`/products/options?${f}`)
const asin = options.find((o) => !o.isParent).asin
const launches = await get(`/launches?${f}`)

const captures = {
  login: () => send('POST', '/auth/login', { email: 'x@example.test', password: 'x', remember: true }),
  me: () => get('/auth/me'),
  meta: () => get('/meta'),
  'products-options': async () => options,
  'team-members': () => get('/team/members'),
  overview: () => get(`/overview?${f}`),
  sales: () => get(`/sales?${f}&granularity=week`),
  'sales-asins': () => get(`/sales/asins?${f}&pageSize=3`),
  advertising: () => get(`/advertising?${f}`),
  'advertising-campaigns': () => get(`/advertising/campaigns?${f}&pageSize=3`),
  'advertising-ad-groups': () => get(`/advertising/ad-groups?${f}&pageSize=3`),
  'advertising-targets': () => get(`/advertising/targets?${f}&pageSize=3`),
  'advertising-search-terms': () => get(`/advertising/search-terms?${f}&pageSize=3`),
  products: () => get(`/products?${f}&pageSize=3`),
  'product-detail': () => get(`/products/${asin}?${f}`),
  'product-note': () => send('POST', `/products/${asin}/notes?client=wavesrx`, { body: 'Captured note' }),
  inventory: () => get(`/inventory?${f}`),
  forecast: () => get(`/forecast?${f}`),
  profit: () => get(`/profit?${f}`),
  launches: async () => launches,
  'launch-curve': () => get(`/launches/${launches.launches[0].asin}/curve?${f}`),
  alerts: () => get(`/alerts?${f}&pageSize=3`),
  'alert-rules': () => get('/alerts/rules'),
  'reviews-weekly': () => get(`/reviews/weekly?${f}`),
  ask: () => send('POST', `/ask?${f}`, { question: 'What were my top 5 products by sales?' }),
  'ask-suggestions': () => get('/ask/suggestions'),
  workspace: () => get('/workspace?client=wavesrx&marketplace=ALL'),
  settings: () => get('/settings?client=wavesrx'),
  'feeder-meta': () => get('/data-feeder/meta'),
  'feeder-upload': async () => uploaded,
  'feeder-preview': async () => previewed,
  'feeder-rows': () => get(`/data-feeder/imports/${uploaded.id}/rows?client=wavesrx`),
  'feeder-imports': () => get('/data-feeder/imports?client=wavesrx'),
  'feeder-cogs': () => get(`/data-feeder/cogs?client=wavesrx&marketplace=US&search=${firstAsin}&date=2026-10-21`),
  'feeder-cost': async () => cost,
  'feeder-cost-history': () => get(`/data-feeder/cogs/${firstAsin}?client=wavesrx`),
  'feeder-fees': () => get('/data-feeder/fees?client=wavesrx&market=US&from=2026-10-08&to=2026-10-21'),
  'feeder-fee-history': () => get(`/data-feeder/fees/${fee.entryId}?client=wavesrx`),
}

// Only the shape matters: keep at most three elements of every array
const trim = (v) =>
  Array.isArray(v)
    ? v.slice(0, 3).map(trim)
    : v && typeof v === 'object'
      ? Object.fromEntries(Object.entries(v).map(([k, x]) => [k, trim(x)]))
      : v

await mkdir(out, { recursive: true })
for (const [name, fn] of Object.entries(captures)) {
  const data = await fn()
  await writeFile(join(out, `${name}.json`), JSON.stringify(trim(data), null, 1) + '\n')
  console.log(`captured ${name}`)
}
