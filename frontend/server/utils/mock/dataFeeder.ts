/**
 * Mock Data Feeder: in-memory imports, COGS and fees so the feature can be demonstrated without
 * the Laravel API. CSV uploads are parsed for real; XLSX contents are NOT parsed in mock mode (a
 * canned Scale Insights layout is shown instead). Nothing here is persisted.
 */
import type {
  AmazonFeeEntry,
  AuditEntry,
  CogsProductRow,
  DataFeederMeta,
  ImportBatchDetail,
  ImportBatchSummary,
  ImportCounts,
  ImportPreviewRequest,
  ImportRowOutcome,
  ImportSource,
  ImportType,
  MarketplaceCode,
  ProductCostEntry,
  SaveCostRequest,
  SaveFeeRequest,
} from '~~/app/types/api'
import { getCatalog } from './catalog'

const F = (key: string, label: string, type: string, required: boolean) => ({
  key,
  label,
  type,
  required,
})

export const META: DataFeederMeta = {
  types: [
    {
      key: 'marketplace_daily_metrics',
      label: 'Marketplace daily metrics',
      fields: [
        F('start_date', 'Date', 'date', true),
        F('end_date', 'End date (must equal date)', 'date', false),
        F('sales', 'Sales', 'money', true),
        F('units', 'Units', 'integer', true),
        F('ppc_cost', 'PPC cost', 'money', true),
        F('ppc_sales', 'PPC sales', 'money', true),
        F('ppc_orders', 'PPC orders', 'integer', true),
        F('ppc_units', 'PPC units', 'integer', true),
        F('ppc_impressions', 'PPC impressions', 'integer', true),
        F('ppc_clicks', 'PPC clicks', 'integer', true),
        F('orders', 'Orders', 'integer', false),
        F('sessions', 'Sessions', 'integer', false),
        F('refund_units', 'Refund units', 'integer', false),
        F('refund_cost', 'Refund cost', 'money', false),
        F('promotion_value', 'Promotion value', 'money', false),
        F('referral_fees', 'Referral fees', 'money', false),
        F('fulfillment_fees', 'Fulfillment fees', 'money', false),
        F('cost_of_goods', 'Cost of goods', 'money', false),
        F('vat', 'VAT', 'money', false),
        F('recoverable_vat_on_fees', 'Recoverable VAT on fees', 'money', false),
        F('promotions', 'Promotions (count)', 'integer', false),
        F('payout', 'Payout (as exported)', 'money', false),
        F('profits', 'Profit (as exported)', 'money', false),
      ],
    },
    {
      key: 'marketplace_period_metrics',
      label: 'Marketplace period totals',
      fields: [
        F('market', 'Marketplace / country', 'market', false),
        F('currency', 'Currency', 'currency', false),
        F('period_start', 'Period start', 'date', false),
        F('period_end', 'Period end', 'date', false),
        F('sales', 'Sales', 'money', true),
        F('units', 'Units', 'integer', true),
        F('advertising_cost', 'Advertising cost', 'money', true),
        F('net_profit', 'Net profit (as exported)', 'money', true),
      ],
    },
    {
      key: 'product_costs',
      label: 'Product COGS',
      fields: [
        F('asin', 'ASIN', 'asin', false),
        F('sku', 'SKU', 'text', false),
        F('marketplace', 'Marketplace (blank = all)', 'dashboard_marketplace', false),
        F('unit_cost', 'Unit cost', 'money', true),
        F('currency', 'Currency', 'currency', false),
        F('effective_from', 'Effective from', 'date', true),
      ],
    },
  ] as DataFeederMeta['types'],
  sources: [
    {
      key: 'scale_insights',
      label: 'Scale Insights',
      types: ['marketplace_daily_metrics'],
      note: 'Daily metrics tab, one marketplace per file or sheet. The header row is detected automatically.',
    },
    {
      key: 'sellerboard',
      label: 'Sellerboard',
      types: ['marketplace_period_metrics', 'product_costs'],
      note: 'Flat table: one row per marketplace (and optionally per period).',
    },
    {
      key: 'generic',
      label: 'Other / generic CSV or XLSX',
      types: ['marketplace_daily_metrics', 'marketplace_period_metrics', 'product_costs'],
      note: 'Any flat table. Map each column in the preview step.',
    },
  ],
  markets: Object.entries({
    US: 'USD',
    CA: 'CAD',
    UK: 'GBP',
    DE: 'EUR',
    FR: 'EUR',
    ES: 'EUR',
    IT: 'EUR',
    NL: 'EUR',
    SE: 'SEK',
    PL: 'PLN',
    AU: 'AUD',
  }).map(([code, currency]) => ({ code, currency })),
  currencies: ['USD', 'CAD', 'GBP', 'EUR', 'SEK', 'PLN', 'AUD'],
  feeCategories: [
    { key: 'referral_fee', label: 'Referral fee', markets: null, coveredByAsinFacts: true },
    {
      key: 'fba_fulfillment_fee',
      label: 'FBA per-unit fulfilment fee',
      markets: null,
      coveredByAsinFacts: true,
    },
    { key: 'fba_storage_fee', label: 'FBA storage fee', markets: null, coveredByAsinFacts: true },
    {
      key: 'inbound_placement_fee',
      label: 'FBA inbound placement fee',
      markets: ['US'],
      coveredByAsinFacts: false,
    },
    {
      key: 'awd_storage_fee',
      label: 'AWD storage fee',
      markets: ['US'],
      coveredByAsinFacts: false,
    },
    {
      key: 'refund_administration_fee',
      label: 'Refund administration fee',
      markets: null,
      coveredByAsinFacts: false,
    },
    {
      key: 'reimbursement',
      label: 'Reimbursement / compensated clawback (credit)',
      markets: null,
      coveredByAsinFacts: false,
    },
    { key: 'other', label: 'Other Amazon charge', markets: null, coveredByAsinFacts: false },
  ],
  limits: { maxFileBytes: 20 * 1024 * 1024, maxRows: 100_000 },
}

const ALIASES: Record<string, string[]> = {
  start_date: ['start date', 'date', 'day'],
  end_date: ['end date'],
  sales: ['sales', 'revenue'],
  units: ['units'],
  ppc_cost: ['ppc cost', 'ad spend', 'advertising cost'],
  ppc_sales: ['ppc sales', 'ad sales'],
  ppc_orders: ['ppc orders'],
  ppc_units: ['ppc units'],
  ppc_impressions: ['ppc impressions', 'impressions'],
  ppc_clicks: ['ppc clicks', 'clicks'],
  orders: ['orders'],
  sessions: ['sessions'],
  refund_units: ['refund units'],
  refund_cost: ['refund cost'],
  promotion_value: ['promotion value'],
  referral_fees: ['referral fees'],
  fulfillment_fees: ['fulfillment fees', 'fba fees'],
  cost_of_goods: ['cost of goods', 'cogs'],
  vat: ['vat'],
  recoverable_vat_on_fees: ['recoverable vat on fees'],
  promotions: ['promotions'],
  payout: ['payout'],
  profits: ['profits', 'profit'],
  market: ['marketplace', 'market', 'country'],
  currency: ['currency'],
  period_start: ['period start'],
  period_end: ['period end'],
  advertising_cost: ['advertising cost', 'ads'],
  net_profit: ['net profit'],
  asin: ['asin'],
  sku: ['sku'],
  marketplace: ['marketplace'],
  unit_cost: ['unit cost', 'cogs', 'cost'],
  effective_from: ['effective from', 'effective date'],
}

// Calculated Scale Insights columns (mirrors config/data_feeder.php "ignored")
const IGNORED = new Set(
  [
    'ROI',
    'Margin',
    'Refund/Unit',
    'Organic Orders',
    'Organic Units',
    'Conversions',
    'Unit Session %',
    'PPC Sales %',
    'Cost Per Click',
    'PPC Conversions',
    'ACOS',
    'TACOS',
    'CTR',
    'PPC Cost Per Order',
    'Avg Sales Price',
    'PPC Data',
  ].map((h) => h.toLowerCase()),
)

const MONTHS = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec']

/** YYYY-MM-DD, DD.MM.YYYY or DD-Mon-YY(YY) → ISO date, or null (mirrors ValueParser::date) */
function mockDate(raw: string): string | null {
  let m = /^(\d{4})-(\d{2})-(\d{2})/.exec(raw)
  if (m) return `${m[1]}-${m[2]}-${m[3]}`
  m = /^(\d{1,2})\.(\d{1,2})\.(\d{4})$/.exec(raw)
  if (m) return `${m[3]}-${m[2]!.padStart(2, '0')}-${m[1]!.padStart(2, '0')}`
  m = /^(\d{1,2})[- ]([A-Za-z]{3,9})[- ,]+(\d{2}|\d{4})$/.exec(raw)
  const month = m ? MONTHS.indexOf(m[2]!.slice(0, 3).toLowerCase()) + 1 : 0
  if (!m || !month) return null
  const year = m[3]!.length === 2 ? `20${m[3]}` : m[3]
  return `${year}-${String(month).padStart(2, '0')}-${m[1]!.padStart(2, '0')}`
}

interface MockBatch extends ImportBatchDetail {
  allRows: Array<{ row: number; cells: string[] }>
  outcomes: ImportRowOutcome[]
}

const batches: MockBatch[] = []
const audit: Array<AuditEntry & { client: string; subjectType: string }> = []
let seq = 100

/** AuditEntry as the API returns it (internal scoping fields removed) */
function trail(client: string, subjectType: string, subjectId: string): AuditEntry[] {
  return audit
    .filter((a) => a.client === client && a.subjectType === subjectType && a.subjectId === subjectId)
    .map(({ client: _c, subjectType: _t, ...a }) => a)
}

function log(
  client: string,
  event: string,
  subjectType: string,
  subjectId: string,
  extra: Partial<AuditEntry> = {},
) {
  audit.unshift({
    id: String(++seq),
    event,
    actor: 'Demo User',
    at: new Date().toISOString(),
    subjectId,
    before: null,
    after: null,
    meta: null,
    client,
    subjectType,
    ...extra,
  })
}

/** Small RFC 4180 parser (quotes, escaped quotes, CRLF) for mock uploads */
export function parseCsv(text: string): string[][] {
  const rows: string[][] = []
  let row: string[] = []
  let cell = ''
  let quoted = false
  const src = text.replace(new RegExp(`^${String.fromCharCode(0xfeff)}`), '')
  for (let i = 0; i < src.length; i++) {
    const ch = src[i]!
    if (quoted) {
      if (ch === '"' && src[i + 1] === '"') {
        cell += '"'
        i++
      } else if (ch === '"') quoted = false
      else cell += ch
    } else if (ch === '"') quoted = true
    else if (ch === ',') {
      row.push(cell)
      cell = ''
    } else if (ch === '\n' || ch === '\r') {
      if (ch === '\r' && src[i + 1] === '\n') i++
      row.push(cell)
      rows.push(row)
      row = []
      cell = ''
    } else cell += ch
  }
  if (cell || row.length) rows.push([...row, cell])
  return rows
}

const SCALE_HEADER = [
  'Start Date',
  'End Date',
  'Sales',
  'Units',
  'Orders',
  'Sessions',
  'PPC Cost',
  'PPC Sales',
  'PPC Orders',
  'PPC Units',
  'PPC Impressions',
  'PPC Clicks',
  'ROI',
]

function counts(outcomes: ImportRowOutcome[]): ImportCounts {
  const n = (s: string) => outcomes.filter((o) => o.status === s).length
  return {
    total: outcomes.length,
    valid: n('valid'),
    rejected: n('invalid') + n('duplicate'),
    identical: n('identical'),
    conflict: n('conflict'),
    imported: n('imported'),
  }
}

export function createBatch(input: {
  client: string
  importType: ImportType
  source: ImportSource
  filename: string
  bytes: Uint8Array
  market?: string
  currency?: string
}): MockBatch {
  const isCsv = /\.csv$/i.test(input.filename)
  const parsed = isCsv
    ? parseCsv(new TextDecoder().decode(input.bytes)).filter((r) => r.some((c) => c.trim()))
    : [
        SCALE_HEADER,
        [
          '2026-10-20',
          '2026-10-20',
          '1520.40',
          '61',
          '58',
          '930',
          '210.15',
          '640.20',
          '19',
          '21',
          '15200',
          '204',
          '0.4',
        ],
        [
          '2026-10-21',
          '2026-10-21',
          '1388.10',
          '55',
          '52',
          '901',
          '198.40',
          '602.75',
          '18',
          '19',
          '14390',
          '191',
          '0.4',
        ],
      ]
  const header = parsed[0] ?? []
  const type = META.types.find((t) => t.key === input.importType)!
  const columns = header.map((h, index) => {
    const field =
      type.fields.find((f) => ALIASES[f.key]?.includes(h.trim().toLowerCase()))?.key ?? null
    return {
      index,
      header: h,
      field,
      status: field ? 'mapped' : IGNORED.has(h.trim().toLowerCase()) ? 'ignored' : 'unmapped',
    } as ImportBatchDetail['columns'][number]
  })
  const allRows = parsed.slice(1).map((cells, i) => ({ row: i + 2, cells }))
  const batch: MockBatch = {
    id: String(++seq),
    client: input.client,
    importType: input.importType,
    source: input.source,
    status: 'uploaded',
    filename: input.filename.split(/[\\/]/).pop() ?? 'upload',
    fileFormat: isCsv ? 'csv' : 'xlsx',
    fileSize: input.bytes.length,
    market: input.market ?? null,
    currency: input.currency ?? null,
    periodStart: null,
    periodEnd: null,
    counts: counts([]),
    errorSummary: isCsv
      ? null
      : 'Mock mode: XLSX contents are not parsed; a sample Scale Insights layout is shown.',
    uploadedBy: 'Demo User',
    uploadedAt: new Date().toISOString(),
    committedAt: null,
    committedBy: null,
    fileAvailable: true,
    sheets: isCsv ? [] : ['Scale Insights (US)'],
    sheet: isCsv ? null : 'Scale Insights (US)',
    headerRow: 1,
    dateFormat: 'auto',
    mappingVersion: 1,
    columns,
    fields: type.fields.map((f) => ({
      ...f,
      column: columns.find((c) => c.field === f.key)?.index ?? null,
    })),
    sampleRows: allRows.slice(0, 10),
    previewHash: null,
    previewedAt: null,
    allRows,
    outcomes: [],
  }
  batches.unshift(batch)
  log(input.client, 'import.uploaded', 'import_batch', batch.id)
  return batch
}

export function findBatch(client: string, id: string) {
  return batches.find((b) => b.id === id && b.client === client)
}

/** ImportBatchSummary (the list endpoint does not send mapping details) */
export function listBatches(client: string): ImportBatchSummary[] {
  return batches
    .filter((b) => b.client === client)
    .map((b) => ({
      id: b.id,
      client: b.client,
      importType: b.importType,
      source: b.source,
      status: b.status,
      filename: b.filename,
      fileFormat: b.fileFormat,
      fileSize: b.fileSize,
      market: b.market,
      currency: b.currency,
      periodStart: b.periodStart,
      periodEnd: b.periodEnd,
      counts: b.counts,
      errorSummary: b.errorSummary,
      uploadedBy: b.uploadedBy,
      uploadedAt: b.uploadedAt,
      committedAt: b.committedAt,
      committedBy: b.committedBy,
      fileAvailable: b.fileAvailable,
    }))
}

export function publicBatch(b: MockBatch): ImportBatchDetail {
  const { allRows: _rows, outcomes: _out, ...rest } = b
  return rest
}

export function previewBatch(
  b: MockBatch,
  req: ImportPreviewRequest,
): { error?: Record<string, string[]> } {
  if (req.market !== undefined) b.market = req.market
  if (req.currency !== undefined) b.currency = req.currency
  if (req.periodStart !== undefined) b.periodStart = req.periodStart
  if (req.periodEnd !== undefined) b.periodEnd = req.periodEnd
  if (req.mapping) {
    for (const [field, col] of Object.entries(req.mapping)) {
      const f = b.fields.find((x) => x.key === field)
      if (f) f.column = col ?? null
    }
    b.mappingVersion++
  }
  b.columns = b.columns.map((c) => {
    const field = b.fields.find((f) => f.column === c.index)?.key ?? null
    return {
      ...c,
      field,
      status: field ? 'mapped' : c.status === 'ignored' ? 'ignored' : 'unmapped',
    }
  })
  const errors: Record<string, string[]> = {}
  for (const f of b.fields) {
    if (f.required && f.column === null)
      errors[`mapping.${f.key}`] = [`Map a column to the required field "${f.label}".`]
  }
  if (b.importType === 'marketplace_daily_metrics' && !b.market)
    errors.market = ['Choose the marketplace this file covers.']
  if (Object.keys(errors).length) return { error: errors }

  const seen = new Map<string, number>()
  b.outcomes = b.allRows.map(({ row, cells }) => {
    const values: Record<string, string | null> = {}
    const sourceValues: Record<string, string> = {}
    const problems: string[] = []
    for (const f of b.fields) {
      if (f.column === null) continue
      const raw = (cells[f.column] ?? '').trim()
      sourceValues[b.columns[f.column]!.header] = raw
      if (!raw) {
        if (f.required) problems.push(`${f.label}: missing`)
        values[f.key] = null
      } else if (
        (f.type === 'money' || f.type === 'integer') &&
        !/^-?[\d,]*\.?\d+$/.test(raw.replace(/[$£€]/g, ''))
      ) {
        problems.push(`${f.label}: is not a number`)
      } else if (f.type === 'date') {
        const iso = mockDate(raw)
        if (iso) values[f.key] = iso
        else problems.push(`${f.label}: "${raw}" is not a recognised date (use YYYY-MM-DD)`)
      } else values[f.key] = raw
    }
    const key = JSON.stringify([
      values.start_date,
      values.period_start,
      values.market,
      values.asin,
      values.effective_from,
    ])
    let status: ImportRowOutcome['status'] = problems.length ? 'invalid' : 'valid'
    if (!problems.length && seen.has(key)) {
      status = 'duplicate'
      problems.push(`Same key as row ${seen.get(key)}`)
    } else if (!problems.length) seen.set(key, row)
    return { rowNumber: row, status, values, sourceValues, errors: problems, warnings: [] }
  })
  b.counts = counts(b.outcomes)
  b.status = 'preview_ready'
  b.previewHash = `mock-${b.id}-${b.mappingVersion}`.padEnd(64, '0')
  b.previewedAt = new Date().toISOString()
  b.errorSummary = b.counts.rejected
    ? `${b.counts.rejected} rows have problems; download the error report for details.`
    : null
  log(b.client, 'import.previewed', 'import_batch', b.id)
  return {}
}

export function confirmBatch(b: MockBatch, previewHash: string): string | null {
  if (b.status !== 'preview_ready')
    return `Import #${b.id} is ${b.status}; only a validated preview can be confirmed.`
  if (previewHash !== b.previewHash)
    return 'The preview is out of date. Validate the file again before confirming.'
  for (const o of b.outcomes) if (o.status === 'valid') o.status = 'imported'
  b.counts = counts(b.outcomes)
  b.counts.valid = 0
  b.status = 'committed'
  b.committedAt = new Date().toISOString()
  b.committedBy = 'Demo User'
  log(b.client, 'import.confirmed', 'import_batch', b.id)
  return null
}

export function retryBatch(b: MockBatch) {
  b.outcomes = []
  b.counts = counts([])
  b.status = 'uploaded'
  b.previewHash = null
  log(b.client, 'import.retried', 'import_batch', b.id)
}

/** CSV text that a spreadsheet would run as a formula is prefixed with an apostrophe */
export function csvCell(v: string | number | null): string {
  if (v === null) return ''
  let s = String(v)
  if (typeof v !== 'number' && /^[=+\-@\t\r]/.test(s)) s = `'${s}`
  return /[",\r\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s
}

/* ───────────── COGS ───────────── */

const costs = new Map<string, ProductCostEntry[]>()

const CURRENCY: Record<MarketplaceCode, string> = { US: 'USD', UK: 'GBP', CA: 'CAD', AU: 'AUD' }

export function cogsRows(client: string, mp: string, search: string, status: string, date: string) {
  const catalog = getCatalog(client)
  const rows: CogsProductRow[] = []
  for (const p of catalog.products) {
    const listed = p.marketplaces.filter((m) => mp === 'ALL' || m === mp)
    if (!listed.length) continue
    if (
      search &&
      ![p.title, p.asin, p.sku].some((v) => v.toLowerCase().includes(search.toLowerCase()))
    )
      continue
    const own = (costs.get(`${client}|${p.asin}`) ?? []).filter((c) => c.active)
    const applied = listed.map((m) => {
      const c =
        own
          .filter((x) => x.marketplace === m && x.effectiveFrom <= date)
          .sort((a, b) => b.effectiveFrom.localeCompare(a.effectiveFrom))[0] ??
        own
          .filter((x) => x.marketplace === null && x.effectiveFrom <= date)
          .sort((a, b) => b.effectiveFrom.localeCompare(a.effectiveFrom))[0]
      return {
        marketplace: m,
        unitCost: c?.unitCost ?? null,
        currency: c?.currency ?? null,
        effectiveFrom: c?.effectiveFrom ?? null,
        appliesFrom: c ? (c.marketplace ? 'marketplace' : 'default') : null,
        entryId: c?.id ?? null,
      } as CogsProductRow['costs'][number]
    })
    const configured = applied.filter((a) => a.unitCost !== null).length
    const st =
      configured === 0 ? 'unconfigured' : configured < applied.length ? 'partial' : 'configured'
    if (status !== 'all' && status !== st) continue
    const latest = [...own].sort((a, b) => b.createdAt.localeCompare(a.createdAt))[0]
    rows.push({
      asin: p.asin,
      parentAsin: p.parentAsin,
      sku: p.sku,
      title: p.title,
      productId: String(p.idx),
      marketplaces: listed,
      status: st,
      costs: applied,
      scheduled: own.filter((c) => c.effectiveFrom > date).length,
      lastUpdatedAt: latest?.createdAt ?? null,
      lastUpdatedBy: latest?.createdBy ?? null,
    })
  }
  return rows
}

export function costHistory(client: string, asin: string) {
  const p = getCatalog(client).byAsin.get(asin.toUpperCase())
  if (!p) return null
  return {
    asin: p.asin,
    sku: p.sku,
    title: p.title,
    entries: [...(costs.get(`${client}|${p.asin}`) ?? [])].sort((a, b) =>
      b.effectiveFrom.localeCompare(a.effectiveFrom),
    ),
    audit: trail(client, 'product', p.asin),
  }
}

export function saveCost(
  client: string,
  req: SaveCostRequest,
): { entry?: ProductCostEntry; error?: Record<string, string[]>; status?: number } {
  const p = getCatalog(client).byAsin.get(req.asin.toUpperCase())
  if (!p) return { status: 404 }
  const required = req.marketplace ? CURRENCY[req.marketplace] : 'USD'
  if (req.currency !== required)
    return {
      error: {
        currency: [
          req.marketplace
            ? `Costs for ${req.marketplace} must be entered in ${required}.`
            : 'Default costs (all marketplaces) must be entered in USD.',
        ],
      },
    }
  const list = costs.get(`${client}|${p.asin}`) ?? []
  const prev = list.find(
    (c) => c.active && c.marketplace === req.marketplace && c.effectiveFrom === req.effectiveFrom,
  )
  if (prev && !req.reason)
    return {
      error: { reason: ['A cost already starts on this date. Give a reason to correct it.'] },
    }
  const entry: ProductCostEntry = {
    id: String(++seq),
    marketplace: req.marketplace,
    unitCost: req.unitCost,
    currency: req.currency,
    effectiveFrom: req.effectiveFrom,
    supplierCost: req.supplierCost ?? null,
    notes: req.notes ?? null,
    reference: req.reference ?? null,
    source: 'manual',
    importBatchId: null,
    createdBy: 'Demo User',
    createdAt: new Date().toISOString(),
    supersededAt: null,
    changeReason: req.reason ?? null,
    active: true,
  }
  if (prev) Object.assign(prev, { active: false, supersededAt: entry.createdAt })
  costs.set(`${client}|${p.asin}`, [entry, ...list])
  log(client, prev ? 'cogs.corrected' : 'cogs.created', 'product', p.asin, {
    before: prev ? { unitCost: prev.unitCost, effectiveFrom: prev.effectiveFrom } : null,
    after: { unitCost: entry.unitCost, effectiveFrom: entry.effectiveFrom },
  })
  return { entry }
}

/* ───────────── Fees ───────────── */

const fees: Array<AmazonFeeEntry & { client: string }> = []

export function listFees(client: string, market: string, status: string) {
  return fees.filter(
    (f) =>
      f.client === client &&
      (market === 'ALL' || f.market === market) &&
      (status === 'all' ? f.status !== 'superseded' : f.status === status),
  )
}

export function feeHistory(client: string, entryId: string) {
  const versions = fees
    .filter((f) => f.client === client && f.entryId === entryId)
    .sort((a, b) => b.version - a.version)
  if (!versions.length) return null
  return {
    entryId,
    versions,
    audit: trail(client, 'fee', entryId),
  }
}

export function saveFee(
  client: string,
  req: SaveFeeRequest,
  current?: AmazonFeeEntry & { client: string },
): { entry?: AmazonFeeEntry; status?: number; message?: string } {
  const dup = fees.find(
    (f) =>
      f.client === client &&
      f.status === 'active' &&
      f.entryId !== current?.entryId &&
      f.market === req.market &&
      f.category === req.category &&
      f.periodStart === req.periodStart &&
      f.periodEnd === req.periodEnd &&
      f.amount === req.amount &&
      f.currency === req.currency &&
      (f.reference ?? null) === (req.reference ?? null),
  )
  if (dup && !req.confirmDuplicate)
    return {
      status: 409,
      message: `An identical fee is already recorded (entry #${dup.entryId}). Confirm if this is a separate charge.`,
    }
  const cat = META.feeCategories.find((c) => c.key === req.category)
  const id = String(++seq)
  const now = new Date().toISOString()
  const entry = {
    client,
    id,
    entryId: current?.entryId ?? id,
    version: (current?.version ?? 0) + 1,
    status: 'active' as const,
    market: req.market,
    category: req.category,
    categoryLabel: cat?.label ?? req.category,
    periodStart: req.periodStart,
    periodEnd: req.periodEnd,
    amount: req.amount,
    currency: req.currency,
    referenceType: req.referenceType ?? null,
    reference: req.reference ?? null,
    notes: req.notes ?? null,
    sourceDescription: req.sourceDescription ?? null,
    changeReason: req.reason ?? null,
    createdBy: 'Demo User',
    createdAt: now,
    updatedAt: now,
    coveredByAsinFacts: cat?.coveredByAsinFacts ?? false,
  }
  if (current) current.status = 'superseded'
  fees.unshift(entry)
  log(client, current ? 'fee.corrected' : 'fee.created', 'fee', entry.entryId, {
    meta: req.reason ? { reason: req.reason } : null,
  })
  return { entry }
}

export function currentFee(client: string, entryId: string) {
  return fees
    .filter((f) => f.client === client && f.entryId === entryId)
    .sort((a, b) => b.version - a.version)[0]
}

export function voidFee(fee: AmazonFeeEntry & { client: string }, reason: string) {
  fee.status = 'void'
  fee.changeReason = reason
  log(fee.client, 'fee.voided', 'fee', fee.entryId, { meta: { reason } })
}
