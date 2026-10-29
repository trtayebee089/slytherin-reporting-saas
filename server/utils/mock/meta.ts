import type { MetaResponse, ProductOption } from '~~/app/types/api'
import { addDays } from '~~/shared/utils/period'
import { DATA_END, getCatalog, listClients } from './catalog'

/** CA reports land a day later than the other marketplaces */
const LAG: Record<string, number> = { US: 0, UK: 0, CA: 1, AU: 0 }

export function buildMeta(): MetaResponse {
  const freshness = (['US', 'UK', 'CA', 'AU'] as const).map((mp) => {
    const dataThrough = addDays(DATA_END, -LAG[mp]!)
    return {
      marketplace: mp,
      dataThrough,
      lastSyncAt: `${addDays(DATA_END, 1)}T0${3 + LAG[mp]! * 4}:15:00Z`,
      status: LAG[mp] ? ('stale' as const) : ('fresh' as const),
    }
  })
  return {
    clients: listClients(),
    freshness,
    dataThrough: freshness.map((f) => f.dataThrough).sort()[0]!,
  }
}

export function productOptions(clientId: string, marketplaces: string[]): ProductOption[] {
  const catalog = getCatalog(clientId)
  const inScope = catalog.products.filter((p) =>
    p.marketplaces.some((m) => marketplaces.includes(m)),
  )
  const ids = new Set(inScope.map((p) => p.asin))
  const out: ProductOption[] = []
  for (const parent of catalog.parents) {
    const children = parent.children.filter((c) => ids.has(c.asin))
    if (!children.length) continue
    out.push({
      asin: parent.asin,
      parentAsin: null,
      title: parent.title,
      sku: null,
      isParent: true,
    })
    children.forEach((c) =>
      out.push({
        asin: c.asin,
        parentAsin: parent.asin,
        title: c.title,
        sku: c.sku,
        isParent: false,
      }),
    )
  }
  inScope
    .filter((p) => !p.parentAsin)
    .forEach((p) =>
      out.push({ asin: p.asin, parentAsin: null, title: p.title, sku: p.sku, isParent: false }),
    )
  return out
}
