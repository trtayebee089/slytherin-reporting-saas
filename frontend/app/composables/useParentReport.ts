import type {
  MarketplaceCode,
  ReportParent,
  SellerboardParentImport,
  SellerboardParentImportResult,
} from '~/types/api'

/** Active parent list of the 10-day report (Overview › Period report) */
export function useReportParents() {
  const filters = useFiltersStore()
  return useApiFetch<{ items: ReportParent[] }>('/report-parents', () => ({
    client: filters.client,
  }))
}

/** Recent Sellerboard "Products, group by parent" imports */
export function useSellerboardParentImports() {
  const filters = useFiltersStore()
  return useApiFetch<{ items: SellerboardParentImport[] }>(
    '/data-feeder/sellerboard-parents',
    () => ({
      client: filters.client,
    }),
  )
}

export function useParentReportActions() {
  const api = useApi()
  const filters = useFiltersStore()
  const client = () => ({ client: filters.client })
  return {
    saveParents(items: { asin: string; title?: string | null }[]) {
      return api.put<{ items: ReportParent[] }>('/report-parents', { items }, client())
    },
    importSellerboard(
      file: File,
      opts: {
        marketplace: MarketplaceCode
        periodStart?: string | null
        periodEnd?: string | null
        dryRun: boolean
      },
    ) {
      const form = new FormData()
      form.append('file', file)
      form.append('marketplace', opts.marketplace)
      form.append('dryRun', opts.dryRun ? '1' : '0')
      if (opts.periodStart && opts.periodEnd) {
        form.append('periodStart', opts.periodStart)
        form.append('periodEnd', opts.periodEnd)
      }
      return api.upload<SellerboardParentImportResult>(
        '/data-feeder/sellerboard-parents',
        form,
        client(),
      )
    },
  }
}

/** A 10-character ASIN with letters and digits (so a 10-letter word is not taken for one) */
const ASIN_RE = /\b(?=[A-Z0-9]*\d)(?=[A-Z0-9]*[A-Z])([A-Z0-9]{10})\b/i
/** Column headers copied along with a sheet */
const HEADER_RE = /^(parent( asin| name)?|asin|name|title|product)$/i

/**
 * Parse a pasted active parent list. Accepts one parent per line with the name before or after
 * the ASIN ("B0HKMGHCTW TriAnchor", "TriAnchor\tB0HKMGHCTW"), or the name on its own line above
 * its ASIN, as copied from a two-column sheet. Header lines are skipped; duplicate ASINs keep the
 * first one. `invalid`: lines that look like a broken ASIN, and a name left without an ASIN.
 */
export function parseParentList(text: string): {
  items: { asin: string; title: string | null }[]
  invalid: string[]
} {
  const items = new Map<string, string | null>()
  const invalid: string[] = []
  let pendingName: string | null = null
  for (const raw of text.split(/\r?\n/)) {
    const line = raw.trim()
    if (!line || HEADER_RE.test(line.replace(/\s+/g, ' '))) continue
    const m = line.match(ASIN_RE)
    if (!m) {
      if (/^B0[A-Z0-9]*$/i.test(line)) invalid.push(line)
      else {
        if (pendingName) invalid.push(pendingName)
        pendingName = line
      }
      continue
    }
    const asin = m[1]!.toUpperCase()
    const rest = line
      .replace(m[0], ' ')
      .replace(/^[\s\t,;:|–-]+|[\s\t,;:|–-]+$/g, '')
      .trim()
    const title = rest || pendingName
    pendingName = null
    if (!items.has(asin)) items.set(asin, title || null)
  }
  if (pendingName) invalid.push(pendingName)
  return { items: [...items].map(([asin, title]) => ({ asin, title })), invalid }
}
