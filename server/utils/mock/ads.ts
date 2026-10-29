/**
 * Advertising structure (campaigns → ad groups → targets → search terms) and metrics.
 * Campaign spend/sales are carved out of the ASIN-level ad totals from the engine, so campaign
 * totals always reconcile with the Advertising KPIs and with the ASIN filter.
 */
import type { AdStatus, AdType, DateRange, MarketplaceCode, TargetRow } from '~~/app/types/api'
import { type Catalog, getCatalog, type Product } from './catalog'
import { byAsinAndMarketplace, type Scope } from './engine'
import { between, hashString, lognormal, makeAsin, mix, rng } from './rng'

export interface AdFacts {
  spend: number
  sales: number
  clicks: number
  impressions: number
  orders: number
}

const emptyAd = (): AdFacts => ({ spend: 0, sales: 0, clicks: 0, impressions: 0, orders: 0 })

interface Node {
  id: string
  weight: number
  salesWeight: number
}

export interface SearchTermDef extends Node {
  text: string
}

export interface TargetDef extends Node {
  text: string
  matchType: TargetRow['matchType']
  bid: number
  status: AdStatus
  terms: SearchTermDef[]
}

export interface AdGroupDef extends Node {
  name: string
  defaultBid: number
  status: AdStatus
  targets: TargetDef[]
}

export interface CampaignDef {
  id: string
  name: string
  type: AdType
  status: AdStatus
  mp: MarketplaceCode
  targeting: 'manual' | 'auto'
  asins: string[]
  /** Relative share when several campaigns of a type advertise the same ASIN */
  weight: number
  dailyBudget: number
  adGroups: AdGroupDef[]
}

const PLAN: Record<MarketplaceCode, { SP: number; SB: number; SD: number }> = {
  US: { SP: 14, SB: 5, SD: 3 },
  UK: { SP: 9, SB: 3, SD: 2 },
  CA: { SP: 8, SB: 2, SD: 2 },
  AU: { SP: 7, SB: 3, SD: 2 },
}

const SD_TACTICS = [
  {
    name: 'Retargeting | Views 30d',
    targets: ['Views remarketing – 30 days', 'Views remarketing – 14 days'],
  },
  {
    name: 'Contextual | Competitor ASINs',
    targets: ['Category: Epoxy Adhesives', 'Similar to advertised products'],
  },
  {
    name: 'Audiences | In-market',
    targets: [
      'In-market: Arts & Crafts',
      'Lifestyle: DIY & Home Improvement',
      'Purchases remarketing – 60 days',
    ],
  },
]

const TERM_PATTERNS = [
  '{k}',
  'best {k}',
  '{k} for wood',
  '{k} kit',
  'cheap {k}',
  '{k} clear',
  '{k} near me',
  'how to use {k}',
]

const structureCache = new Map<string, CampaignDef[]>()

function familyGroups(products: Product[]): Product[][] {
  const groups = new Map<string, Product[]>()
  for (const p of products) {
    const k = p.parentAsin ?? p.asin
    groups.set(k, [...(groups.get(k) ?? []), p])
  }
  return [...groups.values()].sort(
    (a, b) => b.reduce((s, p) => s + p.baseUnits, 0) - a.reduce((s, p) => s + p.baseUnits, 0),
  )
}

function buildTargets(
  r: () => number,
  idBase: number,
  type: AdType,
  products: Product[],
  sdTargets?: string[],
): TargetDef[] {
  const targets: TargetDef[] = []
  const add = (text: string, matchType: TargetRow['matchType'], terms: string[]) => {
    const tid = mix(idBase, targets.length)
    const wasted = r() < 0.12
    targets.push({
      id: `t_${tid.toString(36)}`,
      text,
      matchType,
      bid: Math.round(between(r, 0.55, 2.4) * 100) / 100,
      status: r() < 0.08 ? 'paused' : 'enabled',
      weight: lognormal(r, 0.7),
      salesWeight: wasted ? 0 : lognormal(r, 0.8),
      terms: terms.map((t, i) => ({
        id: `st_${mix(tid, i).toString(36)}`,
        text: t,
        weight: lognormal(r, 0.8),
        salesWeight: i > 0 && r() < 0.22 ? 0 : lognormal(r, 0.8),
      })),
    })
  }
  if (type === 'SD') {
    for (const t of sdTargets ?? []) add(t, t.startsWith('Category') ? 'category' : 'audience', [])
    return targets
  }
  const keywords = [...new Set(products.flatMap((p) => p.keywords))]
  const n = Math.min(keywords.length, type === 'SB' ? 3 : 5)
  for (let i = 0; i < n; i++) {
    const k = keywords[(i + Math.floor(r() * keywords.length)) % keywords.length]!
    const matchType = type === 'SB' ? 'phrase' : (['exact', 'phrase', 'broad'] as const)[i % 3]!
    const terms = Array.from({ length: 2 + Math.floor(r() * 3) }, (_, j) =>
      TERM_PATTERNS[(j + i) % TERM_PATTERNS.length]!.replace('{k}', k),
    )
    add(k, matchType, [...new Set(terms)])
  }
  if (type === 'SP') {
    const comp = makeAsin(mix(idBase, 77))
    add(`asin="${comp}"`, 'asin', [comp.toLowerCase(), makeAsin(mix(idBase, 78)).toLowerCase()])
  }
  return targets
}

function buildCampaign(
  catalog: Catalog,
  mp: MarketplaceCode,
  type: AdType,
  name: string,
  products: Product[],
  opts: { status?: AdStatus; targeting?: 'manual' | 'auto'; sdTargets?: string[] } = {},
): CampaignDef {
  const seed = mix(hashString(catalog.client.id), hashString(mp + type + name))
  const r = rng(seed)
  const groupCount = type === 'SD' ? 1 : 1 + Math.floor(r() * (type === 'SP' ? 3 : 2))
  const adGroups: AdGroupDef[] = Array.from({ length: groupCount }, (_, gi) => {
    const gseed = mix(seed, gi, 11)
    const gProducts = products.filter((_, pi) => pi % groupCount === gi || products.length <= gi)
    const label =
      type === 'SD' ? 'Audience' : gi === 0 ? 'Core' : gi === 1 ? 'Long tail' : 'Competitor'
    return {
      id: `ag_${gseed.toString(36)}`,
      name: `${label} | ${(gProducts[0] ?? products[0])!.shortTitle}`,
      defaultBid: Math.round(between(r, 0.6, 1.9) * 100) / 100,
      status: 'enabled',
      weight: lognormal(r, 0.5),
      salesWeight: lognormal(r, 0.5),
      targets: buildTargets(
        r,
        gseed,
        type,
        gProducts.length ? gProducts : products,
        opts.sdTargets,
      ),
    }
  })
  return {
    id: `c_${seed.toString(36)}`,
    name,
    type,
    status: opts.status ?? 'enabled',
    mp,
    targeting: opts.targeting ?? (type === 'SP' && name.includes('Auto') ? 'auto' : 'manual'),
    asins: products.map((p) => p.asin),
    weight: lognormal(r, 0.4),
    dailyBudget: 0,
    adGroups,
  }
}

export function getCampaigns(clientId: string): CampaignDef[] {
  const cached = structureCache.get(clientId)
  if (cached) return cached
  const catalog = getCatalog(clientId)
  const campaigns: CampaignDef[] = []

  for (const mp of catalog.client.marketplaces) {
    const plan = PLAN[mp]
    const groups = familyGroups(catalog.products.filter((p) => p.marketplaces.includes(mp)))
    // SP: one exact campaign per family, the tail rolled into a catch-all auto campaign
    const exactCount = Math.min(plan.SP - 1, groups.length)
    groups.slice(0, exactCount).forEach((g) => {
      campaigns.push(
        buildCampaign(
          catalog,
          mp,
          'SP',
          `SP | ${g[0]!.parentTitle ? g[0]!.shortTitle.split(' ').slice(0, 2).join(' ') : g[0]!.shortTitle} | Manual Exact`,
          g,
        ),
      )
    })
    const tail = groups.slice(exactCount).flat()
    campaigns.push(
      buildCampaign(
        catalog,
        mp,
        'SP',
        'SP | Catch-all | Auto',
        tail.length ? tail : groups.flat(),
        { targeting: 'auto' },
      ),
    )
    // Paused and archived campaigns carry no spend
    campaigns.push(
      buildCampaign(
        catalog,
        mp,
        'SP',
        `SP | ${groups[0]![0]!.shortTitle} | Broad Test`,
        groups[0]!,
        { status: 'paused' },
      ),
    )
    if (mp === 'US') {
      campaigns.push(
        buildCampaign(catalog, mp, 'SP', 'SP | Q4 Gifting | Archived', groups[1] ?? groups[0]!, {
          status: 'archived',
        }),
      )
    }
    // SB: families spread across headline/video campaigns
    for (let i = 0; i < plan.SB; i++) {
      const chunk = groups.filter((_, gi) => gi % plan.SB === i).flat()
      const kind = i === 0 ? 'Brand Defense | Headline' : i % 2 ? 'Video' : 'Store Spotlight'
      campaigns.push(
        buildCampaign(
          catalog,
          mp,
          'SB',
          `SB | ${kind} | ${chunk[0]!.shortTitle.split(' ')[0]}`,
          chunk,
        ),
      )
    }
    // SD: every tactic covers the whole catalog
    for (let i = 0; i < plan.SD; i++) {
      const t = SD_TACTICS[i % SD_TACTICS.length]!
      campaigns.push(
        buildCampaign(catalog, mp, 'SD', `SD | ${t.name}`, groups.flat(), { sdTargets: t.targets }),
      )
    }
  }

  // Budgets sized from typical spend (last 30 days of data), some deliberately tight
  const recent: DateRange = { from: '2026-09-26', to: '2026-10-25' }
  for (const mp of catalog.client.marketplaces) {
    const scope: Scope = { catalog, mps: [mp], asins: null, toUsd: false }
    const facts = campaignFacts(
      campaigns.filter((c) => c.mp === mp),
      scope,
      recent,
    )
    for (const c of campaigns.filter((x) => x.mp === mp)) {
      const daily = (facts.get(c.id)?.spend ?? 0) / 30
      const r = rng(mix(hashString(c.id), 5))
      c.dailyBudget =
        c.status === 'enabled' ? Math.max(5, Math.round(daily * between(r, 0.8, 1.3))) : 10
    }
  }

  structureCache.set(clientId, campaigns)
  return campaigns
}

const TYPE_SPEND = { SP: 'spSpend', SB: 'sbSpend', SD: 'sdSpend' } as const
const TYPE_SALES = { SP: 'spSales', SB: 'sbSales', SD: 'sdSales' } as const

/** Campaign-level totals for a range; only enabled campaigns receive spend. */
export function campaignFacts(
  campaigns: CampaignDef[],
  scope: Scope,
  range: DateRange | null,
): Map<string, AdFacts> {
  const out = new Map<string, AdFacts>(campaigns.map((c) => [c.id, emptyAd()]))
  if (!range) return out
  const cells = byAsinAndMarketplace(scope, range)
  const live = campaigns.filter((c) => c.status === 'enabled')

  for (const [key, f] of cells) {
    const [asin, mp] = key.split('|') as [string, MarketplaceCode]
    for (const type of ['SP', 'SB', 'SD'] as const) {
      const owners = live.filter((c) => c.type === type && c.mp === mp && c.asins.includes(asin))
      const wSum = owners.reduce((s, c) => s + c.weight, 0)
      if (!wSum) continue
      const spend = f[TYPE_SPEND[type]]
      const sales = f[TYPE_SALES[type]]
      const share = f.adSpend ? spend / f.adSpend : 0
      const salesShare = f.adSales ? sales / f.adSales : 0
      for (const c of owners) {
        const w = c.weight / wSum
        const a = out.get(c.id)!
        a.spend += spend * w
        a.sales += sales * w
        a.clicks += f.clicks * share * w
        a.impressions += f.impressions * share * w * (type === 'SD' ? 4 : type === 'SB' ? 1.6 : 1)
        a.orders += f.adOrders * salesShare * w
      }
    }
  }
  return out
}

function split(parent: AdFacts, node: Node, siblings: Node[]): AdFacts {
  const w = siblings.reduce((s, n) => s + n.weight, 0) || 1
  const sw = siblings.reduce((s, n) => s + n.salesWeight, 0)
  const fs = node.weight / w
  const fsales = sw ? node.salesWeight / sw : 0
  return {
    spend: parent.spend * fs,
    clicks: parent.clicks * fs,
    impressions: parent.impressions * fs,
    sales: parent.sales * fsales,
    orders: parent.orders * fsales,
  }
}

export interface FlatTarget {
  campaign: CampaignDef
  adGroup: AdGroupDef
  target: TargetDef
  facts: AdFacts
}

/** Walk the tree and attach facts at every level for a range. */
export function adTree(campaigns: CampaignDef[], cfacts: Map<string, AdFacts>) {
  const adGroups: Array<{ campaign: CampaignDef; adGroup: AdGroupDef; facts: AdFacts }> = []
  const targets: FlatTarget[] = []
  const terms: Array<FlatTarget & { term: SearchTermDef; termFacts: AdFacts }> = []
  for (const c of campaigns) {
    const cf = cfacts.get(c.id) ?? emptyAd()
    for (const g of c.adGroups) {
      const gf = split(cf, g, c.adGroups)
      adGroups.push({ campaign: c, adGroup: g, facts: gf })
      for (const t of g.targets) {
        const tf = split(gf, t, g.targets)
        targets.push({ campaign: c, adGroup: g, target: t, facts: tf })
        for (const st of t.terms) {
          terms.push({
            campaign: c,
            adGroup: g,
            target: t,
            facts: tf,
            term: st,
            termFacts: split(tf, st, t.terms),
          })
        }
      }
    }
  }
  return { adGroups, targets, terms }
}
