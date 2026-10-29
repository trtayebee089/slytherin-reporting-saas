import type {
  AdGroupRow,
  AdPerformance,
  AdType,
  AdvertisingResponse,
  BudgetPacingRow,
  CampaignRow,
  Paginated,
  SearchTermRow,
  TargetRow,
  WastedSpendRow,
} from '~~/app/types/api'
import { daysBetween } from '~~/shared/utils/period'
import { type AdFacts, adTree, campaignFacts, getCampaigns } from './ads'
import { DATA_END } from './catalog'
import { byDay, emptyFacts, type Facts, addFacts } from './engine'
import {
  change,
  csvParam,
  F,
  kpi,
  paginate,
  type ParsedQuery,
  periodContext,
  round,
  sortRows,
} from './query'

const TYPES: AdType[] = ['SP', 'SB', 'SD']

function perf(f: AdFacts, prev: AdFacts | undefined, hasPrev: boolean): AdPerformance {
  return {
    impressions: Math.round(f.impressions),
    clicks: Math.round(f.clicks),
    spend: round(f.spend),
    sales: round(f.sales),
    orders: Math.round(f.orders),
    ctr: f.impressions ? round(f.clicks / f.impressions, 4) : 0,
    cpc: f.clicks ? round(f.spend / f.clicks) : 0,
    acos: f.sales ? round(f.spend / f.sales, 4) : 0,
    roas: f.spend ? round(f.sales / f.spend) : 0,
    conversionRate: f.clicks ? round(f.orders / f.clicks, 4) : 0,
    spendChange: hasPrev ? change(f.spend, prev?.spend ?? 0) : null,
    salesChange: hasPrev ? change(f.sales, prev?.sales ?? 0) : null,
  }
}

function scopedCampaigns(q: ParsedQuery) {
  return getCampaigns(q.client).filter(
    (c) => q.mps.includes(c.mp) && (!q.asins || c.asins.some((a) => q.asins!.has(a))),
  )
}

/** Money in campaign facts follows the scope (USD when all marketplaces are selected). */
function factsFor(q: ParsedQuery, range: ParsedQuery['current'] | null) {
  return campaignFacts(scopedCampaigns(q), q.scope, range)
}

export function buildAdvertising(q: ParsedQuery): AdvertisingResponse {
  const daily = byDay(q.scope, q.current)
  const prevDaily = q.comparison ? byDay(q.scope, q.comparison) : new Map<string, Facts>()
  const sum = (m: Map<string, Facts>) =>
    [...m.values()].reduce((a, f) => addFacts(a, f), emptyFacts())
  const cur = sum(daily)
  const prev = q.comparison ? sum(prevDaily) : null

  const campaigns = scopedCampaigns(q)
  const cfacts = factsFor(q, q.current)
  const { targets, terms } = adTree(campaigns, cfacts)

  const wasted: WastedSpendRow[] = [
    ...targets
      .filter((t) => t.facts.spend > 1 && t.facts.sales === 0)
      .map((t) => ({
        id: t.target.id,
        level: 'target' as const,
        text: t.target.text,
        campaignId: t.campaign.id,
        campaignName: t.campaign.name,
        marketplace: t.campaign.mp,
        spend: round(t.facts.spend),
        clicks: Math.round(t.facts.clicks),
      })),
    ...terms
      .filter((t) => t.facts.sales > 0 && t.termFacts.spend > 1 && t.termFacts.sales === 0)
      .map((t) => ({
        id: t.term.id,
        level: 'search_term' as const,
        text: t.term.text,
        campaignId: t.campaign.id,
        campaignName: t.campaign.name,
        marketplace: t.campaign.mp,
        spend: round(t.termFacts.spend),
        clicks: Math.round(t.termFacts.clicks),
      })),
  ].sort((a, b) => b.spend - a.spend)

  // Month-to-date pacing against each campaign's monthly budget
  const month = DATA_END.slice(0, 7)
  const mtd = { from: `${month}-01`, to: DATA_END }
  const daysInMonth = new Date(Date.UTC(+month.slice(0, 4), +month.slice(5, 7), 0)).getUTCDate()
  const elapsed = (daysBetween(mtd.from, mtd.to) + 1) / daysInMonth
  const local = { ...q.scope, toUsd: false }
  const mtdFacts = campaignFacts(campaigns, local, mtd)
  const pacing: BudgetPacingRow[] = campaigns
    .filter((c) => c.status === 'enabled')
    .map((c) => {
      const monthly = c.dailyBudget * daysInMonth
      const spend = mtdFacts.get(c.id)?.spend ?? 0
      const pace = monthly ? spend / (monthly * elapsed) : 0
      return {
        campaignId: c.id,
        campaignName: c.name,
        type: c.type,
        marketplace: c.mp,
        monthlyBudget: round(monthly),
        spendMtd: round(spend),
        elapsed: round(elapsed, 4),
        pace: round(pace, 4),
        status: (pace > 1.05
          ? 'over'
          : pace < 0.85
            ? 'under'
            : 'on_pace') as BudgetPacingRow['status'],
      }
    })
    .sort((a, b) => Math.abs(b.pace - 1) - Math.abs(a.pace - 1))

  const spendKey = { SP: 'spSpend', SB: 'sbSpend', SD: 'sdSpend' } as const
  const salesKey = { SP: 'spSales', SB: 'sbSales', SD: 'sdSales' } as const

  return {
    period: periodContext(q),
    kpis: {
      spend: kpi(F.adSpend, cur, prev, daily, q.current),
      adSales: kpi(F.adSales, cur, prev, daily, q.current),
      acos: kpi(F.acos, cur, prev, daily, q.current, 4),
      roas: kpi(F.roas, cur, prev, daily, q.current),
      tacos: kpi(F.tacos, cur, prev, daily, q.current, 4),
      cpc: kpi(F.cpc, cur, prev, daily, q.current),
      ctr: kpi(F.ctr, cur, prev, daily, q.current, 4),
    },
    daily: [...daily.entries()].map(([date, f]) => ({
      date,
      spend: { SP: round(f.spSpend), SB: round(f.sbSpend), SD: round(f.sdSpend) },
      sales: { SP: round(f.spSales), SB: round(f.sbSales), SD: round(f.sdSales) },
      totalSales: round(f.sales),
    })),
    byType: TYPES.map((type) => ({
      type,
      spend: round(cur[spendKey[type]]),
      sales: round(cur[salesKey[type]]),
      acos: cur[salesKey[type]] ? round(cur[spendKey[type]] / cur[salesKey[type]], 4) : 0,
    })),
    budgetPacing: pacing,
    wastedSpend: wasted.slice(0, 20),
    wastedTotal: round(wasted.filter((w) => w.level === 'target').reduce((s, w) => s + w.spend, 0)),
  }
}

/* ───────────── Tables ───────────── */

type Level = 'campaigns' | 'ad-groups' | 'targets' | 'search-terms'

export function buildAdTable(
  q: ParsedQuery,
  level: Level,
): Paginated<CampaignRow | AdGroupRow | TargetRow | SearchTermRow> {
  const status = csvParam(q.raw.status)
  const types = csvParam(q.raw.type)
  const minSpend = Number(q.raw.minSpend) || 0
  const search = (q.raw.search ?? '').toLowerCase()
  const campaignId = q.raw.campaignId

  let campaigns = scopedCampaigns(q)
  if (types) campaigns = campaigns.filter((c) => types.includes(c.type))
  if (campaignId) campaigns = campaigns.filter((c) => c.id === campaignId)

  const has = !!q.comparison
  const cur = adTree(campaigns, factsFor(q, q.current))
  const prev = adTree(campaigns, factsFor(q, q.comparison))
  const prevBy = <T extends { facts: AdFacts }>(list: T[], id: (x: T) => string) =>
    new Map(list.map((x) => [id(x), x.facts]))

  let rows: Array<CampaignRow | AdGroupRow | TargetRow | SearchTermRow>
  if (level === 'campaigns') {
    const cf = factsFor(q, q.current)
    const pf = factsFor(q, q.comparison)
    rows = campaigns.map((c) => ({
      id: c.id,
      name: c.name,
      type: c.type,
      status: c.status,
      marketplace: c.mp,
      dailyBudget: c.dailyBudget,
      targeting: c.targeting,
      ...perf(cf.get(c.id)!, pf.get(c.id), has),
    }))
  } else if (level === 'ad-groups') {
    const p = prevBy(prev.adGroups, (x) => x.adGroup.id)
    rows = cur.adGroups.map(({ campaign: c, adGroup: g, facts }) => ({
      id: g.id,
      name: g.name,
      campaignId: c.id,
      campaignName: c.name,
      type: c.type,
      status: c.status === 'enabled' ? g.status : c.status,
      marketplace: c.mp,
      defaultBid: g.defaultBid,
      ...perf(facts, p.get(g.id), has),
    }))
  } else if (level === 'targets') {
    const p = prevBy(prev.targets, (x) => x.target.id)
    rows = cur.targets.map(({ campaign: c, adGroup: g, target: t, facts }) => ({
      id: t.id,
      text: t.text,
      matchType: t.matchType,
      adGroupId: g.id,
      campaignId: c.id,
      campaignName: c.name,
      type: c.type,
      status: c.status === 'enabled' ? t.status : c.status,
      marketplace: c.mp,
      bid: t.bid,
      ...perf(facts, p.get(t.id), has),
    }))
  } else {
    const p = new Map(prev.terms.map((x) => [x.term.id, x.termFacts]))
    rows = cur.terms.map(({ campaign: c, target: t, term, termFacts }) => ({
      id: term.id,
      searchTerm: term.text,
      targetId: t.id,
      targetText: t.text,
      campaignId: c.id,
      campaignName: c.name,
      type: c.type,
      marketplace: c.mp,
      ...perf(termFacts, p.get(term.id), has),
    }))
  }

  rows = rows.filter((r) => {
    if (status && 'status' in r && !status.includes(r.status)) return false
    if (minSpend && r.spend < minSpend) return false
    if (search) {
      const text = ('name' in r ? r.name : 'text' in r ? r.text : r.searchTerm).toLowerCase()
      if (!text.includes(search)) return false
    }
    return true
  })
  return paginate(sortRows(rows, q.sort, 'spend'), q)
}
