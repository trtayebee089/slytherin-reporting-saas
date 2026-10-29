/**
 * Mock content that is not pure metrics: goals, checklists, review documents,
 * Ask the Data answers, team workspace and settings. Mutations live in memory.
 */
import type {
  ActivityItem,
  AskResponse,
  ChecklistItem,
  Client,
  Comment,
  CreateClientRequest,
  DataConnection,
  GoalPacing,
  InviteUserRequest,
  MarketplaceCode,
  MarketplaceNote,
  MonthlyGoal,
  Mover,
  NotificationPrefs,
  ReviewDocument,
  ReviewSection,
  ReviewSectionUpdate,
  ReviewStatus,
  SettingsResponse,
  TaskUpdateRequest,
  TeamMember,
  UserProfile,
  WorkspaceResponse,
  WorkspaceTask,
} from '~~/app/types/api'
import { addDays, comparisonRange, daysBetween, resolvePeriod } from '~~/shared/utils/period'
import { listAlerts } from './alerts'
import { inventoryRows } from './inventory'
import {
  CURRENCY,
  DATA_END,
  FX_TO_USD,
  getCatalog,
  listClients,
  registerClient,
  TEAM,
} from './catalog'
import { byAsin, byDay, byMarketplace, derive, emptyFacts, type Facts, totals } from './engine'
import { change, metric, type ParsedQuery, periodContext, round } from './query'
import { between, hashString, mix, pick, rng } from './rng'

const fmtMoney = (v: number, mp: MarketplaceCode | 'USD') =>
  new Intl.NumberFormat('en-US', {
    style: 'currency',
    currency: mp === 'USD' ? 'USD' : CURRENCY[mp],
    notation: Math.abs(v) >= 10000 ? 'compact' : 'standard',
    maximumFractionDigits: Math.abs(v) >= 10000 ? 1 : 0,
  }).format(v)
const fmtPct = (v: number, signed = false) =>
  `${signed && v > 0 ? '+' : ''}${(v * 100).toFixed(1)}%`

/* ───────────── Goals ───────────── */

const goalsStore = new Map<string, MonthlyGoal[]>()

export function getGoals(clientId: string): MonthlyGoal[] {
  const hit = goalsStore.get(clientId)
  if (hit) return hit
  const catalog = getCatalog(clientId)
  // Targets sit a little above what the month is actually tracking to
  const oct = { from: '2026-10-01', to: '2026-10-31' }
  const perMp = byMarketplace(
    { catalog, mps: catalog.client.marketplaces, asins: null, toUsd: false },
    oct,
  )
  const r = rng(mix(hashString(clientId), 55))
  const goals = catalog.client.marketplaces.flatMap((mp) => {
    const f = perMp.get(mp) ?? emptyFacts()
    return ['2026-10', '2026-11', '2026-12'].map((month, i) => ({
      marketplace: mp,
      month,
      salesTarget: Math.round((f.sales * [between(r, 0.98, 1.12), 1.3, 1.42][i]!) / 100) * 100,
      marginTarget: 0.22,
      tacosCeiling: 0.165,
      currency: CURRENCY[mp],
    }))
  })
  goalsStore.set(clientId, goals)
  return goals
}

export function saveGoals(clientId: string, goals: MonthlyGoal[]): MonthlyGoal[] {
  goalsStore.set(clientId, goals)
  return goals
}

/** Month-to-date pacing for the month containing the last data day. */
export function goalPacing(q: ParsedQuery): GoalPacing[] {
  const month = DATA_END.slice(0, 7)
  const mtd = { from: `${month}-01`, to: DATA_END }
  const daysInMonth = new Date(Date.UTC(+month.slice(0, 4), +month.slice(5, 7), 0)).getUTCDate()
  const elapsed = (daysBetween(mtd.from, mtd.to) + 1) / daysInMonth
  const goals = getGoals(q.client).filter((g) => g.month === month && q.mps.includes(g.marketplace))
  const fx = (mp: MarketplaceCode) => (q.scope.toUsd ? FX_TO_USD[mp] : 1)
  const salesTarget = goals.reduce((s, g) => s + g.salesTarget * fx(g.marketplace), 0)
  const f = totals(q.scope, mtd)
  const status = (pace: number): GoalPacing['status'] =>
    pace >= 0.98 ? 'on_track' : pace >= 0.9 ? 'at_risk' : 'behind'
  const salesPace = salesTarget ? f.sales / (salesTarget * elapsed) : 0
  const margin = derive.margin(f)
  const marginTarget = goals[0]?.marginTarget ?? 0.22
  return [
    {
      id: 'goal_sales',
      label: 'Monthly sales',
      metric: 'sales',
      marketplace: q.marketplace,
      month,
      target: round(salesTarget),
      actual: round(f.sales),
      elapsed: round(elapsed, 4),
      pace: round(salesPace, 4),
      status: status(salesPace),
      format: 'money',
    },
    {
      id: 'goal_margin',
      label: 'Contribution margin',
      metric: 'margin',
      marketplace: q.marketplace,
      month,
      target: marginTarget,
      actual: round(margin, 4),
      elapsed: round(elapsed, 4),
      pace: round(margin / marginTarget, 4),
      status: status(margin / marginTarget),
      format: 'percent',
    },
  ]
}

/* ───────────── Ready-for-Thursday checklist ───────────── */

const CHECK_KINDS: Array<[ChecklistItem['kind'], string]> = [
  ['sales_note', 'Sales note'],
  ['tacos_note', 'TACoS note'],
  ['top_movers', 'Top movers'],
  ['risks', 'Risks & asks'],
]

export function checklist(q: ParsedQuery): ChecklistItem[] {
  return q.mps.flatMap((mp) =>
    CHECK_KINDS.map(([kind, label], i) => {
      const r = rng(mix(hashString(q.client + q.current.from + mp), i))
      const x = r()
      return {
        id: `chk_${mp}_${kind}`,
        marketplace: mp,
        kind,
        label,
        status: x < 0.3 ? 'ready' : x < 0.65 ? 'draft' : 'missing',
        owner: pick(r, TEAM.slice(0, 5)),
      }
    }),
  )
}

/* ───────────── Weekly / monthly review documents ───────────── */

const reviewEdits = new Map<
  string,
  ReviewSectionUpdate & { updatedAt: string; updatedBy: string }
>()

function movers(q: ParsedQuery, mp: MarketplaceCode): { gainers: Mover[]; losers: Mover[] } {
  const scope = { ...q.scope, mps: [mp], toUsd: false }
  const cur = byAsin(scope, q.current)
  const prev = byAsin(scope, q.comparison ?? resolvePrev(q))
  const rows = q.catalog.products
    .filter((p) => p.marketplaces.includes(mp))
    .map((p) => {
      const c = cur.get(p.asin)?.sales ?? 0
      const pr = prev.get(p.asin)?.sales ?? 0
      return {
        asin: p.asin,
        title: p.shortTitle,
        sales: round(c),
        change: change(c, pr) ?? 0,
        delta: round(c - pr),
      }
    })
  const sorted = [...rows].sort((a, b) => b.delta - a.delta)
  return {
    gainers: sorted.filter((x) => x.delta > 0).slice(0, 5),
    losers: sorted
      .reverse()
      .filter((x) => x.delta < 0)
      .slice(0, 5),
  }
}

function resolvePrev(q: ParsedQuery) {
  const len = daysBetween(q.current.from, q.current.to) + 1
  return { from: addDays(q.current.from, -len), to: addDays(q.current.from, -1) }
}

function narrative(
  mp: MarketplaceCode,
  f: Facts,
  p: Facts,
  m: { gainers: Mover[]; losers: Mover[] },
  risks: string[],
): string {
  const salesChange = change(f.sales, p.sales) ?? 0
  const tacos = derive.tacos(f)
  const tacosPrev = derive.tacos(p)
  const dir = salesChange >= 0 ? 'up' : 'down'
  const g = m.gainers[0]
  const l = m.losers[0]
  return [
    `<p><strong>Sales were ${fmtMoney(f.sales, mp)}, ${dir} ${fmtPct(Math.abs(salesChange))}</strong> versus the comparison period on ${f.units.toLocaleString('en-US')} units. ` +
      (g ? `Growth was led by <strong>${g.title}</strong> (+${fmtMoney(g.delta, mp)}). ` : '') +
      (l
        ? `The biggest drag was <strong>${l.title}</strong> (${fmtMoney(l.delta, mp)}).</p>`
        : '</p>'),
    `<p>TACoS finished at <strong>${fmtPct(tacos)}</strong> (${tacos <= 0.165 ? 'inside' : 'above'} the 16.5% ceiling), ${tacos > tacosPrev ? 'up' : 'down'} from ${fmtPct(tacosPrev)}. ` +
      `Ad sales made up ${fmtPct(derive.adShare(f))} of revenue and contribution margin was ${fmtPct(derive.margin(f))}.</p>`,
    risks.length
      ? `<p>Watch items: ${risks.slice(0, 2).join('; ')}.</p>`
      : '<p>No open risks this period.</p>',
  ].join('')
}

/** Monthly reviews always cover a whole calendar month, whatever period the filter shows */
function monthlyPeriod(q: ParsedQuery, type: 'weekly' | 'monthly') {
  if (type === 'monthly' && q.preset !== 'month') {
    q.current = resolvePeriod('month', DATA_END)
    q.comparison = comparisonRange(q.current, q.compare, 'month')
    q.preset = 'month'
  }
}

export function buildReview(q: ParsedQuery, type: 'weekly' | 'monthly'): ReviewDocument {
  monthlyPeriod(q, type)
  const alerts = listAlerts(q.client).filter((a) => a.status === 'open')
  const sections: ReviewSection[] = q.mps.map((mp) => {
    const scope = { ...q.scope, mps: [mp], toUsd: false }
    const f = totals(scope, q.current)
    const p = totals(scope, q.comparison ?? resolvePrev(q))
    const m = movers(q, mp)
    const mpAlerts = alerts.filter((a) => a.marketplace === mp)
    const key = `${q.client}|${type}|${q.current.from}|${mp}`
    const edit = reviewEdits.get(key)
    const r = rng(mix(hashString(key), 3))
    const statuses: ReviewStatus[] = ['draft', 'in_review', 'approved']
    const status = edit?.status ?? statuses[Math.floor(r() * 2.4)]!
    const comments: Comment[] = Array.from({ length: Math.floor(r() * 3) }, (_, i) => ({
      id: `cm_${mp}_${i}`,
      author: pick(r, TEAM.slice(0, 5)),
      body: pick(r, [
        'Can we add the coupon impact here? The client asked about it last week.',
        'TACoS line reads a bit alarming. Mention that Q4 spend ramps on purpose.',
        'Please double-check the units number against Seller Central.',
        'Add the inbound ETA for the restock so they know when it recovers.',
      ]),
      createdAt: new Date(Date.parse(`${DATA_END}T10:00:00Z`) - i * 7_200_000).toISOString(),
      resolved: i === 1,
      replies:
        i === 0
          ? [
              {
                id: `cm_${mp}_${i}_r`,
                author: 'Demo User',
                body: 'Good call, updating now.',
                createdAt: new Date(Date.parse(`${DATA_END}T11:00:00Z`)).toISOString(),
              },
            ]
          : [],
    }))
    return {
      marketplace: mp,
      currency: CURRENCY[mp],
      status,
      narrativeHtml:
        edit?.narrativeHtml ??
        narrative(
          mp,
          f,
          p,
          m,
          mpAlerts.map((a) => a.title),
        ),
      kpis: {
        sales: metric(f.sales, p.sales),
        units: metric(f.units, p.units, 0),
        tacos: metric(derive.tacos(f), derive.tacos(p), 4),
        margin: metric(derive.margin(f), derive.margin(p), 4),
      },
      gainers: m.gainers,
      losers: m.losers,
      risks: mpAlerts.slice(0, 4).map((a) => ({ severity: a.severity, text: a.title })),
      comments,
      updatedAt:
        edit?.updatedAt ??
        new Date(
          Date.parse(`${DATA_END}T08:00:00Z`) - Math.floor(r() * 30) * 3_600_000,
        ).toISOString(),
      updatedBy: edit?.updatedBy ?? 'AI draft',
      approvedBy:
        status === 'approved'
          ? edit?.status === 'approved'
            ? edit.updatedBy
            : 'Ayesha Rahman'
          : null,
    }
  })
  const label = type === 'weekly' ? 'Weekly business review' : 'Monthly business review'
  return {
    id: `rev_${type}_${q.client}_${q.current.from}`,
    type,
    title: `${label} · ${q.catalog.client.name}`,
    period: periodContext(q),
    sections,
    versions: [
      {
        id: 'v4',
        label: 'v4',
        author: 'Ayesha Rahman',
        createdAt: `${DATA_END}T09:40:00Z`,
        marketplace: 'US',
        summary: 'Tightened the TACoS paragraph',
      },
      {
        id: 'v3',
        label: 'v3',
        author: 'Tanvir Hasan',
        createdAt: `${addDays(DATA_END, -1)}T15:05:00Z`,
        marketplace: 'UK',
        summary: 'Added restock ETA for the hero kit',
      },
      {
        id: 'v2',
        label: 'v2',
        author: 'Nusrat Jahan',
        createdAt: `${addDays(DATA_END, -1)}T11:22:00Z`,
        marketplace: 'CA',
        summary: 'Reworded ad spend explanation',
      },
      {
        id: 'v1',
        label: 'v1',
        author: 'AI draft',
        createdAt: `${addDays(DATA_END, -2)}T06:00:00Z`,
        marketplace: 'US',
        summary: 'Initial AI-generated draft',
      },
    ],
    recipients: ['ops@wavesrx.example', 'founder@wavesrx.example'],
  }
}

export function updateReviewSection(
  q: ParsedQuery,
  type: 'weekly' | 'monthly',
  mp: MarketplaceCode,
  patch: ReviewSectionUpdate,
) {
  monthlyPeriod(q, type)
  const key = `${q.client}|${type}|${q.current.from}|${mp}`
  reviewEdits.set(key, {
    ...reviewEdits.get(key),
    ...patch,
    updatedAt: new Date().toISOString(),
    updatedBy: 'Demo User',
  })
  return buildReview(q, type).sections.find((s) => s.marketplace === mp) ?? null
}

/* ───────────── Ask the Data ───────────── */

export const ASK_SUGGESTIONS = [
  'What were my top 5 products by sales?',
  'How did TACoS trend by marketplace?',
  'Show daily sales for this period',
  'Which campaigns wasted the most spend?',
  'Which products are at risk of stocking out?',
  'Compare sales by marketplace',
]

export function answer(q: ParsedQuery, question: string): AskResponse {
  const text = question.toLowerCase()
  const id = `ask_${hashString(question + q.current.from).toString(36)}`
  const cur = q.currency
  const where = `client = '${q.client}' AND date BETWEEN '${q.current.from}' AND '${q.current.to}'${q.marketplace === 'ALL' ? '' : ` AND marketplace = '${q.marketplace}'`}`
  const local: MarketplaceCode | 'USD' = q.marketplace === 'ALL' ? 'USD' : q.marketplace
  const base = {
    id,
    question,
    currency: cur,
    suggestions: ASK_SUGGESTIONS.filter((s) => s.toLowerCase() !== text).slice(0, 3),
  }

  if (/top|best|product/.test(text) && !/stock/.test(text)) {
    const rows = [...byAsin(q.scope, q.current).entries()]
      .map(([asin, f]) => ({
        asin,
        title: q.catalog.byAsin.get(asin)!.shortTitle,
        sales: round(f.sales),
        units: f.units,
        tacos: round(derive.tacos(f), 4),
      }))
      .sort((a, b) => b.sales - a.sales)
      .slice(0, 5)
    return {
      ...base,
      answer: `Your top product was ${rows[0]?.title} with ${fmtMoney(rows[0]?.sales ?? 0, local)} in sales. The top 5 together made ${fmtMoney(
        rows.reduce((s, r) => s + r.sales, 0),
        local,
      )}.`,
      visualization: {
        type: 'table',
        columns: [
          { key: 'title', label: 'Product', format: 'text' },
          { key: 'asin', label: 'ASIN', format: 'text' },
          { key: 'sales', label: 'Sales', format: 'money' },
          { key: 'units', label: 'Units', format: 'number' },
          { key: 'tacos', label: 'TACoS', format: 'percent' },
        ],
        rows,
      },
      query: `SELECT asin, title, SUM(sales) AS sales, SUM(units) AS units, SUM(ad_spend)/SUM(sales) AS tacos\nFROM daily_asin_metrics\nWHERE ${where}\nGROUP BY asin, title\nORDER BY sales DESC\nLIMIT 5;`,
    }
  }
  if (/tacos|acos|ad spend/.test(text)) {
    const per = q.catalog.client.marketplaces.map((mp) => ({
      mp,
      f: totals({ ...q.scope, mps: [mp], toUsd: false }, q.current),
    }))
    return {
      ...base,
      answer: `TACoS was ${per.map(({ mp, f }) => `${fmtPct(derive.tacos(f))} in ${mp}`).join(', ')}. ${
        per
          .filter(({ f }) => derive.tacos(f) > 0.165)
          .map((x) => x.mp)
          .join(' and ') || 'No marketplace'
      } ran above the 16.5% ceiling.`,
      visualization: {
        type: 'bar',
        xLabel: 'Marketplace',
        yFormat: 'percent',
        categories: per.map((x) => x.mp),
        series: [{ name: 'TACoS', data: per.map(({ f }) => round(derive.tacos(f), 4)) }],
      },
      query: `SELECT marketplace, SUM(ad_spend)/SUM(sales) AS tacos\nFROM daily_asin_metrics\nWHERE ${where.replace(/ AND marketplace = '\w+'/, '')}\nGROUP BY marketplace;`,
    }
  }
  if (/stock|inventory|run out/.test(text)) {
    const rows = inventoryRows(q.client)
      .filter((r) => q.mps.includes(r.marketplace) && r.daysOfCover !== null)
      .sort((a, b) => (a.daysOfCover ?? 0) - (b.daysOfCover ?? 0))
      .slice(0, 8)
      .map((r) => ({
        title: q.catalog.byAsin.get(r.asin)!.shortTitle,
        marketplace: r.marketplace,
        available: r.available,
        daysOfCover: Math.round(r.daysOfCover ?? 0),
        stockout: r.projectedStockout
          ? new Date(`${r.projectedStockout}T00:00:00Z`).toLocaleDateString('en-US', {
              month: 'short',
              day: 'numeric',
              timeZone: 'UTC',
            })
          : '—',
        restock: r.suggestedRestock,
      }))
    return {
      ...base,
      answer: `${rows.filter((r) => r.daysOfCover < 14).length} products are under 14 days of cover. Restock suggestions assume a 30-day lead time and 60 days target cover.`,
      visualization: {
        type: 'table',
        columns: [
          { key: 'title', label: 'Product', format: 'text' },
          { key: 'marketplace', label: 'MP', format: 'text' },
          { key: 'available', label: 'Available', format: 'number' },
          { key: 'daysOfCover', label: 'Days cover', format: 'number' },
          { key: 'stockout', label: 'Stockout', format: 'text' },
          { key: 'restock', label: 'Restock qty', format: 'number' },
        ],
        rows,
      },
      query: `SELECT asin, marketplace, available, days_of_cover\nFROM inventory_snapshot\nWHERE client = '${q.client}'\nORDER BY days_of_cover ASC\nLIMIT 10;`,
    }
  }
  if (/marketplace|compare|country/.test(text)) {
    const per = q.catalog.client.marketplaces.map((mp) => ({
      mp,
      f: totals({ ...q.scope, mps: [mp], toUsd: true }, q.current),
    }))
    return {
      ...base,
      currency: 'USD',
      answer: `${per.sort((a, b) => b.f.sales - a.f.sales)[0]?.mp} was the largest marketplace. Values are converted to USD.`,
      visualization: {
        type: 'bar',
        xLabel: 'Marketplace',
        yFormat: 'money',
        categories: per.map((x) => x.mp),
        series: [{ name: 'Sales (USD)', data: per.map((x) => round(x.f.sales)) }],
      },
      query: `SELECT marketplace, SUM(sales * fx_to_usd) AS sales_usd\nFROM daily_asin_metrics\nWHERE ${where.replace(/ AND marketplace = '\w+'/, '')}\nGROUP BY marketplace;`,
    }
  }
  // Default: daily sales trend
  const daily = [...byDay(q.scope, q.current).entries()].map(([d, f]) => [d, f.sales] as const)
  return {
    ...base,
    answer: `Sales totalled ${fmtMoney(
      daily.reduce((s, [, v]) => s + v, 0),
      local,
    )} between ${q.current.from} and ${q.current.to}. Here is the daily trend.`,
    visualization: {
      type: 'line',
      xLabel: 'Date',
      yFormat: 'money',
      categories: daily.map(([d]) => d),
      series: [{ name: 'Sales', data: daily.map(([, v]) => round(v)) }],
    },
    query: `SELECT date, SUM(sales) AS sales\nFROM daily_asin_metrics\nWHERE ${where}\nGROUP BY date\nORDER BY date;`,
  }
}

/* ───────────── Team workspace ───────────── */

const tasksStore = new Map<string, WorkspaceTask[]>()
const notesStore = new Map<string, MarketplaceNote[]>()

const TASK_TITLES = [
  'Write US sales note for Thursday review',
  'Update TACoS commentary (CA)',
  'Pull top movers for UK',
  'Confirm restock ETA for hero kit (UK)',
  'Negate wasted search terms (US)',
  'Prepare Q4 coupon calendar (AU)',
  'Review buy box hijacker case (AU)',
  'Refresh main image test results',
  'Reconcile September P&L with finance',
  'Upload renewed hazmat SDS',
  'Draft monthly review for client',
  'Check late shipment root cause (CA)',
  'Launch plan: cordless glue gun day-45 review',
  'Set Black Friday budgets per marketplace',
]

export function getWorkspace(clientId: string, mps: MarketplaceCode[]): WorkspaceResponse {
  let tasks = tasksStore.get(clientId)
  if (!tasks) {
    const r = rng(mix(hashString(clientId), 808))
    tasks = TASK_TITLES.map((title, i) => {
      const mp =
        (title.match(/\b(US|UK|CA|AU)\b/)?.[1] as MarketplaceCode | undefined) ??
        (['US', 'UK', 'CA', 'AU'] as const)[i % 4] ??
        'US'
      return {
        id: `tk_${i + 1}`,
        title,
        status: i < 6 ? 'todo' : i < 10 ? 'in_progress' : 'done',
        assignee: pick(r, TEAM.slice(0, 5)),
        marketplace: mp,
        dueDate: addDays(DATA_END, Math.floor(between(r, -3, 9))),
        priority: pick(r, ['urgent', 'high', 'normal', 'normal', 'low'] as const),
        tags: [pick(r, ['review', 'ads', 'inventory', 'listing', 'finance'])],
        clickupUrl: `https://app.clickup.com/t/${(9000 + i).toString(36)}`,
        order: i,
      }
    })
    tasksStore.set(clientId, tasks)
  }
  let notes = notesStore.get(clientId)
  if (!notes) {
    notes = (['US', 'UK', 'CA', 'AU'] as const).map((mp, i) => ({
      marketplace: mp,
      body: [
        'Hero kit suppression resolved Oct 16. Keep an eye on the SDS renewal. Coupon test ends Oct 31.',
        'Restock landed Sep 28; rank is recovering. Do not raise bids until cover is above 21 days.',
        'Construction adhesive campaign overspent; bids cut 25% on Oct 21. Late shipment rate needs a carrier review.',
        'Hijacker on wood glue 8 oz reported to Brand Registry (case 1182). Monitor buy box daily.',
      ][i]!,
      updatedAt: `${addDays(DATA_END, -i)}T07:30:00Z`,
      updatedBy: TEAM[i]!,
    }))
    notesStore.set(clientId, notes)
  }
  const activity: ActivityItem[] = [
    ['Ayesha Rahman', 'approved', 'US section of the weekly review', 'i-lucide-check-circle'],
    ['Tanvir Hasan', 'commented on', 'UK top movers', 'i-lucide-message-square'],
    [
      'Nusrat Jahan',
      'moved',
      '“Pull top movers for UK” to In progress',
      'i-lucide-arrow-right-left',
    ],
    ['Rafiq Ahmed', 'snoozed', 'alert “Rating dropped to 4.1★”', 'i-lucide-alarm-clock'],
    [
      'Maria Lopez',
      'created',
      'ClickUp task “Prepare Q4 coupon calendar (AU)”',
      'i-lucide-plus-circle',
    ],
    ['AI assistant', 'drafted', 'the weekly review for all marketplaces', 'i-lucide-sparkles'],
    ['Ayesha Rahman', 'updated', 'November sales goals', 'i-lucide-target'],
    ['Tanvir Hasan', 'resolved', 'alert “Listing suppressed (US)”', 'i-lucide-shield-check'],
    ['Nusrat Jahan', 'edited', 'CA marketplace note', 'i-lucide-pencil'],
    ['Rafiq Ahmed', 'exported', 'September P&L to CSV', 'i-lucide-download'],
  ].map(([actor, action, target, icon], i) => ({
    id: `act_${i}`,
    actor: actor!,
    action: action!,
    target: target!,
    icon: icon!,
    createdAt: new Date(Date.parse(`${DATA_END}T12:00:00Z`) - i * 5_400_000).toISOString(),
  }))
  return {
    tasks: [...tasks]
      .sort((a, b) => a.order - b.order)
      .filter((t) => !t.marketplace || mps.includes(t.marketplace)),
    activity,
    notes: notes.filter((n) => mps.includes(n.marketplace)),
    members: getUsers(),
  }
}

export function updateTask(
  clientId: string,
  id: string,
  patch: TaskUpdateRequest,
): WorkspaceTask | null {
  const tasks = tasksStore.get(clientId) ?? getWorkspace(clientId, ['US', 'UK', 'CA', 'AU']).tasks
  const t = tasks.find((x) => x.id === id)
  if (!t) return null
  Object.assign(t, patch)
  return t
}

export function saveNote(clientId: string, mp: MarketplaceCode, body: string): MarketplaceNote {
  getWorkspace(clientId, [mp])
  const notes = notesStore.get(clientId)!
  const note = {
    marketplace: mp,
    body,
    updatedAt: new Date().toISOString(),
    updatedBy: 'Demo User',
  }
  const i = notes.findIndex((n) => n.marketplace === mp)
  if (i >= 0) notes[i] = note
  else notes.push(note)
  return note
}

/* ───────────── Settings ───────────── */

const users: TeamMember[] = [
  {
    id: 'u_1',
    name: 'Demo User',
    email: 'demo@company.com',
    role: 'admin',
    status: 'active',
    clients: ['wavesrx', 'northwind', 'kestrel'],
    lastActiveAt: `${DATA_END}T12:30:00Z`,
  },
  {
    id: 'u_2',
    name: 'Ayesha Rahman',
    email: 'ayesha@company.com',
    role: 'team_lead',
    status: 'active',
    clients: ['wavesrx', 'northwind'],
    lastActiveAt: `${DATA_END}T11:02:00Z`,
  },
  {
    id: 'u_3',
    name: 'Tanvir Hasan',
    email: 'tanvir@company.com',
    role: 'analyst',
    status: 'active',
    clients: ['wavesrx'],
    lastActiveAt: `${DATA_END}T09:45:00Z`,
  },
  {
    id: 'u_4',
    name: 'Nusrat Jahan',
    email: 'nusrat@company.com',
    role: 'analyst',
    status: 'active',
    clients: ['wavesrx', 'kestrel'],
    lastActiveAt: `${addDays(DATA_END, -1)}T16:20:00Z`,
  },
  {
    id: 'u_5',
    name: 'Rafiq Ahmed',
    email: 'rafiq@company.com',
    role: 'analyst',
    status: 'active',
    clients: ['northwind'],
    lastActiveAt: `${addDays(DATA_END, -2)}T08:10:00Z`,
  },
  {
    id: 'u_6',
    name: 'Maria Lopez',
    email: 'maria@company.com',
    role: 'team_lead',
    status: 'active',
    clients: ['kestrel', 'wavesrx'],
    lastActiveAt: `${addDays(DATA_END, -1)}T19:55:00Z`,
  },
  {
    id: 'u_7',
    name: 'Waves RX Founder',
    email: 'founder@wavesrx.example',
    role: 'client_viewer',
    status: 'active',
    clients: ['wavesrx'],
    lastActiveAt: `${addDays(DATA_END, -4)}T13:00:00Z`,
  },
  {
    id: 'u_8',
    name: '',
    email: 'ops@wavesrx.example',
    role: 'client_viewer',
    status: 'invited',
    clients: ['wavesrx'],
    lastActiveAt: null,
  },
]

export function getUsers(): TeamMember[] {
  return users
}

export function inviteUser(req: InviteUserRequest): TeamMember {
  const member: TeamMember = {
    id: `u_${users.length + 1}`,
    name: '',
    email: req.email,
    role: req.role,
    status: 'invited',
    clients: req.clients,
    lastActiveAt: null,
  }
  users.push(member)
  return member
}

export function updateUserRole(id: string, role: TeamMember['role']): TeamMember | null {
  const u = users.find((x) => x.id === id)
  if (u) u.role = role
  return u ?? null
}

export function createClient(req: CreateClientRequest): Client {
  const id =
    req.name
      .toLowerCase()
      .replace(/[^a-z0-9]+/g, '')
      .slice(0, 20) || `client${Date.now()}`
  return registerClient({
    id,
    name: req.name,
    marketplaces: req.marketplaces,
    timezone: req.timezone,
  })
}

const connections: DataConnection[] = [
  {
    id: 'amazon_sp_api',
    name: 'Amazon SP-API',
    description: 'Orders, inventory, fees and catalog data',
    status: 'connected',
    lastSyncAt: `${DATA_END}T23:10:00Z`,
    detail: null,
    accounts: ['Waves RX NA', 'Waves RX EU', 'Waves RX AU'],
  },
  {
    id: 'amazon_ads',
    name: 'Amazon Ads',
    description: 'Sponsored Products, Brands and Display reports',
    status: 'error',
    lastSyncAt: `${addDays(DATA_END, -1)}T22:45:00Z`,
    detail: 'CA profile token expired. Reconnect to resume syncing.',
    accounts: ['US', 'UK', 'CA', 'AU'],
  },
  {
    id: 'clickup',
    name: 'ClickUp',
    description: 'Review tasks and team workflow',
    status: 'connected',
    lastSyncAt: `${DATA_END}T12:00:00Z`,
    detail: null,
    accounts: ['Agency workspace'],
  },
  {
    id: 'google_sheets',
    name: 'Google Sheets',
    description: 'COGS and goals import',
    status: 'not_connected',
    lastSyncAt: null,
    detail: null,
    accounts: [],
  },
]

let notifications: NotificationPrefs = {
  channels: { email: true, slack: true, clickup: false },
  digest: 'daily',
  events: {
    critical_alerts: true,
    review_ready: true,
    review_approved: false,
    sync_errors: true,
    mentions: true,
  },
}

let profile: UserProfile = {
  name: 'Demo User',
  email: 'demo@company.com',
  timezone: 'Asia/Dhaka',
  avatarUrl: null,
  defaultMarketplace: 'ALL',
}

export function getProfile(): UserProfile {
  return profile
}

export function saveProfile(patch: Partial<UserProfile>): UserProfile {
  // Email belongs to the identity provider; it cannot be changed here
  profile = { ...profile, ...patch, email: profile.email }
  return profile
}

export function getSettings(clientId: string): SettingsResponse {
  return {
    profile,
    users,
    clients: listClients(),
    connections,
    goals: getGoals(clientId),
    notifications,
  }
}

export function reconnect(id: DataConnection['id']): DataConnection | null {
  const c = connections.find((x) => x.id === id)
  if (!c) return null
  Object.assign(c, { status: 'connected', lastSyncAt: new Date().toISOString(), detail: null })
  return c
}

export function saveNotifications(prefs: NotificationPrefs): NotificationPrefs {
  notifications = prefs
  return prefs
}
