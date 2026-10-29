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
