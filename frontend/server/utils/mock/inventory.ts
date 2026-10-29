import type {
  AccountHealth,
  FbaCapacity,
  InboundShipment,
  InventoryRow,
  MarketplaceCode,
  StockHealth,
} from '~~/app/types/api'
import { addDays } from '~~/shared/utils/period'
import { DATA_END, getCatalog, type Product } from './catalog'
import { byAsinAndMarketplace } from './engine'
import { between, hashString, lognormal, mix, rng } from './rng'

const VELOCITY_DAYS = 30
const LEAD_TIME = 30
const TARGET_COVER = 60

/** Hand-picked situations so the inventory page always has something to say */
const COVER_OVERRIDES: Record<string, number> = {
  '0|UK': 6, // hero kit just back in stock in the UK
  '2|US': 11,
  '5|US': 23,
  '17|CA': 19,
  '27|US': 168,
  '33|UK': 210,
  '13|AU': 0, // construction adhesive sold out in Australia
}

export function statusFor(available: number, cover: number | null): StockHealth {
  if (available <= 0) return 'out_of_stock'
  if (cover === null) return 'overstock'
  if (cover < 14) return 'critical'
  if (cover < 30) return 'low'
  if (cover > 120) return 'overstock'
  return 'healthy'
}

const cache = new Map<string, InventoryRow[]>()

/** Inventory snapshot as of the last data day, one row per ASIN × marketplace. */
export function inventoryRows(clientId: string): InventoryRow[] {
  const hit = cache.get(clientId)
  if (hit) return hit
  const catalog = getCatalog(clientId)
  const from = addDays(DATA_END, -(VELOCITY_DAYS - 1))
  const recent = byAsinAndMarketplace(
    { catalog, mps: catalog.client.marketplaces, asins: null, toUsd: false },
    { from, to: DATA_END },
  )
  const rows: InventoryRow[] = []
  for (const p of catalog.products) {
    for (const mp of p.marketplaces) {
      rows.push(row(p, mp, (recent.get(`${p.asin}|${mp}`)?.units ?? 0) / VELOCITY_DAYS, clientId))
    }
  }
  cache.set(clientId, rows)
  return rows
}

function row(p: Product, mp: MarketplaceCode, velocity: number, clientId: string): InventoryRow {
  const r = rng(mix(hashString(clientId), p.idx, hashString(mp), 41))
  const override = COVER_OVERRIDES[`${p.idx}|${mp}`]
  const cover = override ?? Math.max(16, 62 * lognormal(r, 0.45))
  const available = Math.round(velocity * cover)
  const reserved = Math.round(available * between(r, 0.04, 0.12))
  const needsStock = cover < 45
  const inbound =
    needsStock && r() < 0.75 ? Math.round((velocity * between(r, 35, 60)) / 12) * 12 : 0
  const daysOfCover = velocity > 0.05 ? Math.round((available / velocity) * 10) / 10 : null
  const suggested = Math.max(0, velocity * (TARGET_COVER + LEAD_TIME) - available - inbound)
  return {
    asin: p.asin,
    parentAsin: p.parentAsin,
    title: p.title,
    sku: p.sku,
    marketplace: mp,
    available,
    inbound,
    reserved,
    velocity: Math.round(velocity * 10) / 10,
    daysOfCover,
    projectedStockout: daysOfCover !== null ? addDays(DATA_END, Math.floor(daysOfCover)) : null,
    suggestedRestock: Math.ceil(suggested / 12) * 12,
    status: statusFor(available, daysOfCover),
  }
}

const CUBIC_FT: Record<string, number> = {
  resin: 0.32,
  adhesive: 0.06,
  pigment: 0.05,
  mold: 0.18,
  tool: 0.2,
}
const UTILISATION: Record<MarketplaceCode, number> = { US: 0.87, UK: 0.64, CA: 0.93, AU: 0.52 }

export function fbaCapacity(clientId: string, mps: MarketplaceCode[]): FbaCapacity[] {
  const catalog = getCatalog(clientId)
  const rows = inventoryRows(clientId)
  return mps.map((mp) => {
    const used = rows
      .filter((x) => x.marketplace === mp)
      .reduce((s, x) => {
        const p = catalog.byAsin.get(x.asin)!
        return s + (x.available + x.reserved) * (CUBIC_FT[p.category] ?? 0.15)
      }, 0)
    const limit = Math.ceil(used / UTILISATION[mp] / 50) * 50
    const months = ['2026-11', '2026-12', '2027-01'].map((month, i) => ({
      month,
      limit: Math.round(limit * [0.92, 0.85, 1][i]!),
      projectedUse: Math.round(used * [1.12, 0.94, 0.78][i]!),
    }))
    return { marketplace: mp, unit: 'cubic_feet' as const, limit, used: Math.round(used), months }
  })
}

const FC: Record<MarketplaceCode, string[]> = {
  US: ['ONT8', 'AVP1', 'FTW1', 'MDW2'],
  UK: ['LBA4', 'BHX4'],
  CA: ['YYZ4', 'YVR3'],
  AU: ['SYD1', 'MEL1'],
}
const SHIP_STATUSES: InboundShipment['status'][] = [
  'working',
  'shipped',
  'in_transit',
  'receiving',
  'closed',
]

export function inboundShipments(clientId: string, mps: MarketplaceCode[]): InboundShipment[] {
  const rows = inventoryRows(clientId).filter((x) => x.inbound > 0 && mps.includes(x.marketplace))
  const byMp = new Map<MarketplaceCode, InventoryRow[]>()
  rows.forEach((x) => byMp.set(x.marketplace, [...(byMp.get(x.marketplace) ?? []), x]))
  const out: InboundShipment[] = []
  for (const [mp, list] of byMp) {
    for (let i = 0; i < list.length; i += 3) {
      const chunk = list.slice(i, i + 3)
      const seed = mix(hashString(clientId + mp), i)
      const r = rng(seed)
      const status = SHIP_STATUSES[Math.floor(r() * 4)]!
      const created = addDays(DATA_END, -Math.floor(between(r, 3, 24)))
      out.push({
        id: `FBA${seed.toString(36).toUpperCase().slice(0, 8)}`,
        name: `${mp} restock ${created.slice(5).replace('-', '/')} (${chunk.length} SKUs)`,
        marketplace: mp,
        status,
        units: chunk.reduce((s, x) => s + x.inbound, 0),
        skus: chunk.length,
        createdAt: created,
        eta: addDays(DATA_END, Math.floor(between(r, 2, 21))),
        destination: FC[mp][Math.floor(r() * FC[mp].length)]!,
      })
    }
  }
  return out.sort((a, b) => a.eta.localeCompare(b.eta))
}

const HEALTH: Record<MarketplaceCode, Omit<AccountHealth, 'marketplace' | 'status'>> = {
  US: {
    onTimeDeliveryRate: 0.962,
    onTimeDeliveryTarget: 0.9,
    lateShipmentRate: 0.012,
    lateShipmentTarget: 0.04,
    orderDefectRate: 0.004,
    complianceIssues: 1,
  },
  UK: {
    onTimeDeliveryRate: 0.934,
    onTimeDeliveryTarget: 0.9,
    lateShipmentRate: 0.021,
    lateShipmentTarget: 0.04,
    orderDefectRate: 0.006,
    complianceIssues: 0,
  },
  CA: {
    onTimeDeliveryRate: 0.884,
    onTimeDeliveryTarget: 0.9,
    lateShipmentRate: 0.043,
    lateShipmentTarget: 0.04,
    orderDefectRate: 0.008,
    complianceIssues: 2,
  },
  AU: {
    onTimeDeliveryRate: 0.951,
    onTimeDeliveryTarget: 0.9,
    lateShipmentRate: 0.018,
    lateShipmentTarget: 0.04,
    orderDefectRate: 0.003,
    complianceIssues: 0,
  },
}

export function accountHealth(mps: MarketplaceCode[]): AccountHealth[] {
  return mps.map((mp) => {
    const h = HEALTH[mp]
    const bad =
      h.onTimeDeliveryRate < h.onTimeDeliveryTarget || h.lateShipmentRate > h.lateShipmentTarget
    return {
      marketplace: mp,
      ...h,
      status: bad ? 'critical' : h.complianceIssues ? 'at_risk' : 'good',
    }
  })
}
