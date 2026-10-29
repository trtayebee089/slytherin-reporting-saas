import type {
  AlertItem,
  AlertRule,
  AlertUpdateRequest,
  MarketplaceCode,
  Severity,
  TimePoint,
} from '~~/app/types/api'
import { addDays, eachDay } from '~~/shared/utils/period'
import { CURRENCY, DATA_END, getCatalog, TEAM } from './catalog'
import { byDay, derive, type Facts, totals } from './engine'
import { inventoryRows } from './inventory'
import { between, hashString, mix, pick, rng } from './rng'

export const TACOS_CEILING = 0.165

const cache = new Map<string, AlertItem[]>()
/** User changes (assign, snooze, resolve…) kept in memory for the life of the server */
const overrides = new Map<string, Partial<AlertItem>>()

const last = (days: number) => ({ from: addDays(DATA_END, -(days - 1)), to: DATA_END })

function series(daily: Map<string, Facts>, days: string[], fn: (f: Facts) => number): TimePoint[] {
  return days.map((d) => ({
    date: d,
    value: Math.round(fn(daily.get(d) ?? ({} as Facts)) * 10000) / 10000 || 0,
  }))
}

function money(v: number, mp: MarketplaceCode) {
  return new Intl.NumberFormat('en-US', {
    style: 'currency',
    currency: CURRENCY[mp],
    maximumFractionDigits: 0,
  }).format(v)
}

function buildAlerts(clientId: string): AlertItem[] {
  const catalog = getCatalog(clientId)
  const seed = hashString(clientId)
  const out: Omit<AlertItem, 'id' | 'createdAt' | 'owner' | 'status' | 'read' | 'snoozedUntil'>[] =
    []
  const window = last(28)
  const days = eachDay(window)

  // Inventory
  for (const row of inventoryRows(clientId)) {
    if (row.status !== 'critical' && row.status !== 'out_of_stock') continue
    const p = catalog.byAsin.get(row.asin)!
    const daily = byDay(
      { catalog, mps: [row.marketplace], asins: new Set([row.asin]), toUsd: false },
      window,
    )
    out.push({
      severity: row.status === 'out_of_stock' ? 'critical' : 'high',
      title:
        row.status === 'out_of_stock'
          ? `${p.shortTitle} is out of stock in ${row.marketplace}`
          : `${p.shortTitle} runs out in ${Math.round(row.daysOfCover ?? 0)} days (${row.marketplace})`,
      description: `${row.available} units available, selling ${row.velocity}/day. ${row.inbound ? `${row.inbound} units inbound.` : 'No inbound shipment.'} Suggested restock: ${row.suggestedRestock} units.`,
      source: 'Inventory',
      marketplace: row.marketplace,
      asin: row.asin,
      metric: {
        name: 'Units sold per day',
        format: 'number',
        threshold: null,
        series: series(daily, days, (f) => f.units),
      },
    })
  }

  // TACoS above ceiling (last 14 days) per marketplace / product
  for (const mp of catalog.client.marketplaces) {
    for (const p of catalog.products.filter((x) => x.marketplaces.includes(mp))) {
      const scope = { catalog, mps: [mp], asins: new Set([p.asin]), toUsd: false }
      const f = totals(scope, last(14))
      const tacos = derive.tacos(f)
      if (f.sales < 200 || tacos < TACOS_CEILING * 1.3) continue
      const daily = byDay(scope, window)
      out.push({
        severity: tacos > TACOS_CEILING * 2 ? 'high' : 'medium',
        title: `TACoS ${(tacos * 100).toFixed(1)}% on ${p.shortTitle} (${mp})`,
        description: `Ad spend of ${money(f.adSpend, mp)} against ${money(f.sales, mp)} sales over the last 14 days, above the ${(TACOS_CEILING * 100).toFixed(1)}% ceiling.`,
        source: 'Ads',
        marketplace: mp,
        asin: p.asin,
        metric: {
          name: 'TACoS',
          format: 'percent',
          threshold: TACOS_CEILING,
          series: series(daily, days, derive.tacos),
        },
      })
    }
  }

  // Listing suppression (anomaly in the engine)
  const hero = catalog.products[0]!
  {
    const daily = byDay({ catalog, mps: ['US'], asins: new Set([hero.asin]), toUsd: false }, window)
    out.push({
      severity: 'critical',
      title: `${hero.shortTitle} listing was suppressed in US (Oct 14–16)`,
      description:
        'Listing suppressed for a missing Safety Data Sheet. Sales dropped ~85% for three days before reinstatement. Upload the SDS to prevent a repeat.',
      source: 'Compliance',
      marketplace: 'US',
      asin: hero.asin,
      metric: {
        name: 'Sales',
        format: 'money',
        threshold: null,
        series: series(daily, days, (f) => f.sales),
      },
    })
  }

  // Buy box loss
  const bbProduct = catalog.products[16]
  if (bbProduct?.marketplaces.includes('AU')) {
    const daily = byDay(
      { catalog, mps: ['AU'], asins: new Set([bbProduct.asin]), toUsd: false },
      window,
    )
    out.push({
      severity: 'high',
      title: `Buy Box lost on ${bbProduct.shortTitle} (AU)`,
      description:
        'A third-party seller is winning the Buy Box ~45% of the time since Oct 12. Check for a hijacker and file a brand registry complaint.',
      source: 'Sales',
      marketplace: 'AU',
      asin: bbProduct.asin,
      metric: {
        name: 'Buy Box %',
        format: 'percent',
        threshold: 0.9,
        series: series(daily, days, derive.buyBox),
      },
    })
  }

  // Week-over-week sales drop per marketplace
  for (const mp of catalog.client.marketplaces) {
    const scope = { catalog, mps: [mp], asins: null, toUsd: false }
    const cur = totals(scope, last(7)).sales
    const prev = totals(scope, { from: addDays(DATA_END, -13), to: addDays(DATA_END, -7) }).sales
    if (prev && cur / prev < 0.93) {
      const daily = byDay(scope, window)
      out.push({
        severity: 'medium',
        title: `${mp} sales down ${Math.round((1 - cur / prev) * 100)}% week over week`,
        description: `${money(cur, mp)} in the last 7 days vs ${money(prev, mp)} the week before.`,
        source: 'Sales',
        marketplace: mp,
        asin: null,
        metric: {
          name: 'Sales',
          format: 'money',
          threshold: null,
          series: series(daily, days, (f) => f.sales),
        },
      })
    }
  }

  // Account health, reviews, compliance and ClickUp (templated)
  const extra: Array<[Severity, string, string, AlertItem['source'], MarketplaceCode]> = [
    [
      'high',
      'On-time delivery rate 88.4% in CA (target 90%)',
      'Late deliveries from the YYZ4 carrier lane. Review shipping templates and handling time.',
      'Compliance',
      'CA',
    ],
    [
      'medium',
      'Hazmat SDS expires in 14 days for Marine Grade Epoxy',
      'Upload a renewed Safety Data Sheet in Seller Central to avoid suppression.',
      'Compliance',
      'US',
    ],
    [
      'low',
      'UKCA marking document requested',
      'Amazon requested a UKCA declaration for the Hot Glue Gun Kit.',
      'Compliance',
      'UK',
    ],
    [
      'medium',
      `Rating dropped to 4.1★ on ${catalog.products[4]?.shortTitle ?? 'a product'}`,
      '6 one-star reviews this week mention leaking packaging.',
      'Reviews',
      'US',
    ],
    [
      'low',
      'New 2★ review on Silicone Resin Mold Kit',
      '“Mold tore after three uses.” Consider a reply and a quality check.',
      'Reviews',
      'UK',
    ],
    [
      'medium',
      'Weekly review tasks overdue (3)',
      'Three “Ready for Thursday” tasks are past due in ClickUp.',
      'ClickUp',
      'US',
    ],
    [
      'low',
      'ClickUp task unassigned: AU coupon calendar',
      'Created by Maria Lopez two days ago, still without an owner.',
      'ClickUp',
      'AU',
    ],
    [
      'medium',
      `${money(1840, 'US')} spent on search terms with no sales`,
      '11 search terms spent over the last 14 days without a single order. Add them as negatives.',
      'Ads',
      'US',
    ],
  ]
  for (const [severity, title, description, source, mp] of extra) {
    if (!catalog.client.marketplaces.includes(mp)) continue
    out.push({ severity, title, description, source, marketplace: mp, asin: null, metric: null })
  }

  return out.map((a, i) => {
    const id = `al_${mix(seed, i, hashString(a.title)).toString(36)}`
    const ar = rng(mix(seed, i, 7))
    const ageHours = Math.floor(between(ar, 1, 24 * 10))
    const resolved = i > 6 && ar() < 0.15
    const snoozed = !resolved && ar() < 0.1
    return {
      ...a,
      id,
      createdAt: new Date(Date.parse(`${DATA_END}T22:00:00Z`) - ageHours * 3_600_000).toISOString(),
      owner: ar() < 0.65 ? pick(ar, TEAM.slice(0, 5)) : null,
      status: resolved ? 'resolved' : snoozed ? 'snoozed' : 'open',
      read: ar() < 0.45,
      snoozedUntil: snoozed ? addDays(DATA_END, 3) : null,
    }
  })
}

export function listAlerts(clientId: string): AlertItem[] {
  let base = cache.get(clientId)
  if (!base) {
    base = buildAlerts(clientId)
    cache.set(clientId, base)
  }
  const order: Record<Severity, number> = { critical: 0, high: 1, medium: 2, low: 3 }
  return base
    .map((a) => ({ ...a, ...overrides.get(a.id) }))
    .sort((a, b) => order[a.severity] - order[b.severity] || b.createdAt.localeCompare(a.createdAt))
}

export function updateAlert(
  clientId: string,
  id: string,
  patch: AlertUpdateRequest,
): AlertItem | null {
  const current = listAlerts(clientId).find((a) => a.id === id)
  if (!current) return null
  overrides.set(id, { ...overrides.get(id), ...patch })
  return { ...current, ...patch }
}

const rules: AlertRule[] = [
  {
    id: 'rule_tacos',
    name: 'TACoS above ceiling',
    metric: 'tacos',
    condition: 'above',
    threshold: TACOS_CEILING,
    marketplace: 'ALL',
    channel: 'slack',
    severity: 'high',
    enabled: true,
    lastTriggeredAt: '2026-10-21T08:15:00Z',
  },
  {
    id: 'rule_cover',
    name: 'Stock cover under 14 days',
    metric: 'days_of_cover',
    condition: 'below',
    threshold: 14,
    marketplace: 'ALL',
    channel: 'clickup',
    severity: 'critical',
    enabled: true,
    lastTriggeredAt: '2026-10-24T05:02:00Z',
  },
  {
    id: 'rule_sales_drop',
    name: 'Sales drop week over week',
    metric: 'sales_change',
    condition: 'drops_by',
    threshold: 0.07,
    marketplace: 'ALL',
    channel: 'slack',
    severity: 'medium',
    enabled: true,
    lastTriggeredAt: '2026-10-22T06:30:00Z',
  },
  {
    id: 'rule_buybox',
    name: 'Buy Box under 90%',
    metric: 'buy_box_pct',
    condition: 'below',
    threshold: 0.9,
    marketplace: 'ALL',
    channel: 'email',
    severity: 'high',
    enabled: true,
    lastTriggeredAt: '2026-10-13T09:45:00Z',
  },
  {
    id: 'rule_rating',
    name: 'Rating under 4.2★',
    metric: 'rating',
    condition: 'below',
    threshold: 4.2,
    marketplace: 'ALL',
    channel: 'email',
    severity: 'medium',
    enabled: true,
    lastTriggeredAt: '2026-10-19T11:20:00Z',
  },
  {
    id: 'rule_waste',
    name: 'Spend with no sales (14 days)',
    metric: 'spend_no_sales',
    condition: 'above',
    threshold: 50,
    marketplace: 'ALL',
    channel: 'clickup',
    severity: 'medium',
    enabled: true,
    lastTriggeredAt: '2026-10-23T04:10:00Z',
  },
  {
    id: 'rule_acos_ca',
    name: 'CA ACoS above 40%',
    metric: 'acos',
    condition: 'above',
    threshold: 0.4,
    marketplace: 'CA',
    channel: 'slack',
    severity: 'medium',
    enabled: false,
    lastTriggeredAt: null,
  },
]

export function listRules(): AlertRule[] {
  return rules
}

export function saveRule(rule: AlertRule): AlertRule {
  const i = rules.findIndex((r) => r.id === rule.id)
  if (i >= 0) rules[i] = rule
  else rules.push(rule)
  return rule
}
