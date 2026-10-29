import type { Client, Currency, MarketplaceCode } from '~~/app/types/api'
import { between, hashString, intBetween, makeAsin, mix, rng } from './rng'

/* ───────────── Constants shared by every generator ───────────── */

/** First and last day of generated data (≈3 years) */
export const DATA_START = '2023-10-26'
export const DATA_END = '2026-10-25'

export const MARKETPLACES: MarketplaceCode[] = ['US', 'UK', 'CA', 'AU']

export const CURRENCY: Record<MarketplaceCode, Currency> = {
  US: 'USD',
  UK: 'GBP',
  CA: 'CAD',
  AU: 'AUD',
}

/** Fixed FX used to roll marketplaces up to USD */
export const FX_TO_USD: Record<MarketplaceCode, number> = { US: 1, UK: 1.27, CA: 0.73, AU: 0.66 }

/** Price level in local currency relative to the US price */
export const PRICE_LEVEL: Record<MarketplaceCode, number> = { US: 1, UK: 0.86, CA: 1.33, AU: 1.52 }

/** Demand size relative to the US */
export const MARKET_SCALE: Record<MarketplaceCode, number> = { US: 1, UK: 0.34, CA: 0.24, AU: 0.17 }

export const CPC_LEVEL: Record<MarketplaceCode, number> = { US: 1.18, UK: 0.82, CA: 1.02, AU: 0.94 }

export const TEAM = [
  'Ayesha Rahman',
  'Tanvir Hasan',
  'Nusrat Jahan',
  'Rafiq Ahmed',
  'Maria Lopez',
  'Demo User',
]

/* ───────────── Clients ───────────── */

interface ClientDef extends Client {
  /** Overall size multiplier */
  scale: number
  brand: string
  families: FamilyDef[]
}

interface FamilyDef {
  name: string
  short: string
  category: string
  bsrCategory: string
  /** US price of the first variation */
  price: number
  /** Popularity weight of the family */
  demand: number
  keywords: string[]
  variations: string[]
}

const WAVES_FAMILIES: FamilyDef[] = [
  {
    name: 'Crystal Clear Epoxy Resin Kit',
    short: 'Clear Epoxy Kit',
    category: 'resin',
    bsrCategory: 'Epoxy Adhesives',
    price: 24.99,
    demand: 1,
    keywords: [
      'epoxy resin',
      'clear epoxy resin kit',
      'epoxy resin for wood',
      'art resin',
      'table top epoxy',
      'resin kit for beginners',
      'crystal clear epoxy',
    ],
    variations: ['16 oz', '32 oz', '1 Gallon', '2 Gallon'],
  },
  {
    name: 'Deep Pour Epoxy Resin',
    short: 'Deep Pour Epoxy',
    category: 'resin',
    bsrCategory: 'Epoxy Adhesives',
    price: 109.99,
    demand: 0.35,
    keywords: ['deep pour epoxy', 'river table epoxy', 'casting resin', 'thick pour epoxy resin'],
    variations: ['1.5 Gallon', '3 Gallon'],
  },
  {
    name: '5-Minute Quick Set Epoxy',
    short: 'Quick Set Epoxy',
    category: 'adhesive',
    bsrCategory: 'Epoxy Adhesives',
    price: 8.99,
    demand: 0.8,
    keywords: [
      '5 minute epoxy',
      'quick set epoxy',
      'epoxy glue',
      'two part epoxy glue',
      'epoxy for metal',
    ],
    variations: ['1 oz Tube', '4.5 oz Syringe 2-Pack'],
  },
  {
    name: 'Marine Grade Epoxy',
    short: 'Marine Epoxy',
    category: 'resin',
    bsrCategory: 'Epoxy Adhesives',
    price: 39.99,
    demand: 0.3,
    keywords: ['marine epoxy', 'boat epoxy', 'waterproof epoxy', 'fiberglass resin'],
    variations: ['1 Quart', '1 Gallon'],
  },
  {
    name: 'Industrial Super Glue',
    short: 'Super Glue',
    category: 'adhesive',
    bsrCategory: 'Super Glue',
    price: 9.99,
    demand: 0.9,
    keywords: [
      'super glue',
      'cyanoacrylate glue',
      'ca glue',
      'instant glue',
      'super glue for plastic',
    ],
    variations: ['20 g', '50 g', '20 g 3-Pack'],
  },
  {
    name: 'Heavy Duty Construction Adhesive',
    short: 'Construction Adhesive',
    category: 'adhesive',
    bsrCategory: 'Construction Adhesives',
    price: 7.49,
    demand: 0.45,
    keywords: [
      'construction adhesive',
      'heavy duty glue',
      'subfloor adhesive',
      'liquid nails alternative',
    ],
    variations: ['10 oz Cartridge', '28 oz Cartridge', '10 oz 12-Pack'],
  },
  {
    name: 'Wood Glue Pro',
    short: 'Wood Glue',
    category: 'adhesive',
    bsrCategory: 'Wood Glue',
    price: 6.99,
    demand: 0.55,
    keywords: ['wood glue', 'carpenters glue', 'waterproof wood glue', 'wood glue for furniture'],
    variations: ['8 oz', '16 oz', '1 Gallon'],
  },
  {
    name: 'Epoxy Pigment Powder Set',
    short: 'Pigment Powder',
    category: 'pigment',
    bsrCategory: 'Resin Pigments',
    price: 15.99,
    demand: 0.6,
    keywords: ['mica powder', 'epoxy pigment', 'resin colorant', 'metallic pigment powder'],
    variations: ['15 Colors', '24 Colors', 'Metallic 12 Colors'],
  },
  {
    name: 'Silicone Resin Mold Kit',
    short: 'Resin Molds',
    category: 'mold',
    bsrCategory: 'Casting Molds',
    price: 19.99,
    demand: 0.5,
    keywords: ['silicone resin molds', 'coaster molds', 'resin tray mold', 'river table mold'],
    variations: ['Coaster Set', 'Tray Set', 'River Table Mold'],
  },
  {
    name: 'Hot Glue Gun Kit',
    short: 'Glue Gun',
    category: 'tool',
    bsrCategory: 'Hot Glue Guns',
    price: 14.99,
    demand: 0.7,
    keywords: ['hot glue gun', 'glue gun kit', 'cordless glue gun', 'mini glue gun', 'glue sticks'],
    variations: ['Mini 20W', 'Full Size 100W', 'Cordless', 'Glue Sticks 100-Pack'],
  },
  {
    name: 'Resin Mixing Tools Kit',
    short: 'Mixing Tools',
    category: 'tool',
    bsrCategory: 'Craft Tools',
    price: 12.99,
    demand: 0.55,
    keywords: ['resin mixing cups', 'epoxy mixing sticks', 'resin tools kit', 'resin torch'],
    variations: ['Mixing Cups 100-Pack', 'Stir Sticks & Spreaders', 'Butane Torch'],
  },
  {
    name: 'Two-Part Epoxy Putty',
    short: 'Epoxy Putty',
    category: 'adhesive',
    bsrCategory: 'Epoxy Adhesives',
    price: 9.49,
    demand: 0.35,
    keywords: ['epoxy putty', 'plumbing putty', 'putty stick', 'metal repair putty'],
    variations: ['4 oz Stick', '4 oz 2-Pack'],
  },
  {
    name: 'Dripless Caulk Gun',
    short: 'Caulk Gun',
    category: 'tool',
    bsrCategory: 'Caulking Guns',
    price: 16.99,
    demand: 0.3,
    keywords: ['caulk gun', 'dripless caulking gun', 'heavy duty caulk gun'],
    variations: ['Standard 10:1', 'Heavy Duty 18:1'],
  },
  {
    name: 'UV Resin Kit',
    short: 'UV Resin',
    category: 'resin',
    bsrCategory: 'Epoxy Adhesives',
    price: 21.99,
    demand: 0.5,
    keywords: ['uv resin', 'uv resin kit with lamp', 'hard uv resin', 'jewelry resin'],
    variations: ['100 g + UV Lamp', '200 g Refill'],
  },
  {
    name: 'Resin Heat Gun 350W',
    short: 'Heat Gun',
    category: 'tool',
    bsrCategory: 'Heat Guns',
    price: 22.99,
    demand: 0.35,
    keywords: ['heat gun for resin', 'embossing heat gun', 'mini heat gun'],
    variations: [],
  },
  {
    name: 'Nitrile Gloves 100-Pack',
    short: 'Nitrile Gloves',
    category: 'tool',
    bsrCategory: 'Disposable Gloves',
    price: 13.99,
    demand: 0.4,
    keywords: ['nitrile gloves', 'disposable gloves', 'black nitrile gloves'],
    variations: [],
  },
]

const NORTHWIND_FAMILIES: FamilyDef[] = [
  {
    name: 'Bamboo Drawer Organizer',
    short: 'Drawer Organizer',
    category: 'home',
    bsrCategory: 'Drawer Organizers',
    price: 26.99,
    demand: 1,
    keywords: ['drawer organizer', 'bamboo organizer'],
    variations: ['Small', 'Large', 'Expandable'],
  },
  {
    name: 'Linen Storage Basket',
    short: 'Storage Basket',
    category: 'home',
    bsrCategory: 'Storage Baskets',
    price: 21.99,
    demand: 0.8,
    keywords: ['storage basket', 'linen basket'],
    variations: ['Set of 3', 'Set of 6'],
  },
  {
    name: 'Stainless Steel Spice Rack',
    short: 'Spice Rack',
    category: 'home',
    bsrCategory: 'Spice Racks',
    price: 32.99,
    demand: 0.6,
    keywords: ['spice rack', 'spice organizer'],
    variations: ['2-Tier', '3-Tier'],
  },
  {
    name: 'Under Sink Organizer',
    short: 'Under Sink',
    category: 'home',
    bsrCategory: 'Cabinet Organizers',
    price: 29.99,
    demand: 0.7,
    keywords: ['under sink organizer'],
    variations: ['Single', 'Double'],
  },
  {
    name: 'Velvet Clothes Hangers 50-Pack',
    short: 'Hangers',
    category: 'home',
    bsrCategory: 'Hangers',
    price: 27.99,
    demand: 0.9,
    keywords: ['velvet hangers'],
    variations: [],
  },
]

const KESTREL_FAMILIES: FamilyDef[] = [
  {
    name: 'Ultralight Camping Hammock',
    short: 'Hammock',
    category: 'outdoor',
    bsrCategory: 'Hammocks',
    price: 34.99,
    demand: 1,
    keywords: ['camping hammock', 'portable hammock'],
    variations: ['Single', 'Double'],
  },
  {
    name: 'Insulated Water Bottle',
    short: 'Water Bottle',
    category: 'outdoor',
    bsrCategory: 'Water Bottles',
    price: 24.99,
    demand: 0.9,
    keywords: ['insulated water bottle'],
    variations: ['20 oz', '32 oz', '40 oz'],
  },
  {
    name: 'LED Camping Lantern',
    short: 'Lantern',
    category: 'outdoor',
    bsrCategory: 'Camping Lanterns',
    price: 19.99,
    demand: 0.6,
    keywords: ['camping lantern', 'led lantern'],
    variations: ['2-Pack', '4-Pack'],
  },
  {
    name: 'Trekking Poles Carbon',
    short: 'Trekking Poles',
    category: 'outdoor',
    bsrCategory: 'Trekking Poles',
    price: 49.99,
    demand: 0.45,
    keywords: ['trekking poles'],
    variations: [],
  },
  {
    name: 'Waterproof Dry Bag',
    short: 'Dry Bag',
    category: 'outdoor',
    bsrCategory: 'Dry Bags',
    price: 17.99,
    demand: 0.7,
    keywords: ['dry bag'],
    variations: ['10L', '20L', '30L'],
  },
]

const CLIENT_DEFS: ClientDef[] = [
  {
    id: 'wavesrx',
    name: 'Waves RX',
    marketplaces: ['US', 'UK', 'CA', 'AU'],
    timezone: 'America/New_York',
    scale: 1,
    brand: 'Waves RX',
    families: WAVES_FAMILIES,
  },
  {
    id: 'northwind',
    name: 'Northwind Home',
    marketplaces: ['US', 'CA'],
    timezone: 'America/Toronto',
    scale: 0.6,
    brand: 'Northwind',
    families: NORTHWIND_FAMILIES,
  },
  {
    id: 'kestrel',
    name: 'Kestrel Outdoors',
    marketplaces: ['US', 'UK'],
    timezone: 'Europe/London',
    scale: 0.45,
    brand: 'Kestrel',
    families: KESTREL_FAMILIES,
  },
]

/** Clients added at runtime from Settings → Clients (demo data reuses a generic catalog) */
export function registerClient(client: Client): Client {
  if (!CLIENT_DEFS.some((c) => c.id === client.id)) {
    CLIENT_DEFS.push({ ...client, scale: 0.3, brand: client.name, families: NORTHWIND_FAMILIES })
  }
  return client
}

export function listClients(): Client[] {
  return CLIENT_DEFS.map(({ id, name, marketplaces, timezone }) => ({
    id,
    name,
    marketplaces,
    timezone,
  }))
}

export function getClientDef(id: string): ClientDef {
  return CLIENT_DEFS.find((c) => c.id === id) ?? CLIENT_DEFS[0]!
}

/* ───────────── Products ───────────── */

export interface Product {
  /** Stable index inside the client catalog (used for seeding) */
  idx: number
  asin: string
  parentAsin: string | null
  parentTitle: string | null
  title: string
  shortTitle: string
  sku: string
  brand: string
  category: string
  bsrCategory: string
  keywords: string[]
  /** US list price */
  price: number
  /** Unit cost as a share of price */
  cogsRatio: number
  /** FBA fee per unit in USD */
  fbaFee: number
  refundRate: number
  /** Baseline US units/day at launch-maturity, before seasonality */
  baseUnits: number
  conversion: number
  buyBox: number
  tacosBase: number
  roas: number
  ctr: number
  rating: number
  reviewBase: number
  launchDate: string
  marketplaces: MarketplaceCode[]
}

export interface Parent {
  asin: string
  title: string
  shortTitle: string
  children: Product[]
}

export interface Catalog {
  client: ClientDef
  products: Product[]
  parents: Parent[]
  byAsin: Map<string, Product>
}

/** Launches inside the data window, keyed by "<family index>:<variation index>" */
const WAVES_LAUNCHES: Record<string, string> = {
  '13:1': '2026-05-12', // UV Resin 200 g refill
  '1:1': '2026-07-02', // Deep pour 3 gal
  '7:2': '2026-08-20', // Pigment metallic
  '9:2': '2026-09-15', // Cordless glue gun
  '0:3': '2024-03-04',
  '4:2': '2024-06-17',
  '8:2': '2024-09-09',
  '10:2': '2025-01-20',
  '6:2': '2025-04-07',
  '9:3': '2025-06-30',
  '12:1': '2025-10-13',
}

const catalogCache = new Map<string, Catalog>()

export function getCatalog(clientId: string): Catalog {
  const cached = catalogCache.get(clientId)
  if (cached) return cached

  const client = getClientDef(clientId)
  const cseed = hashString(client.id)
  const products: Product[] = []
  const parents: Parent[] = []

  client.families.forEach((fam, fi) => {
    const fr = rng(mix(cseed, fi, 17))
    const parentAsin = fam.variations.length ? makeAsin(mix(cseed, fi, 999)) : null
    const vars = fam.variations.length ? fam.variations : [null]
    const children: Product[] = []

    vars.forEach((variation, vi) => {
      const r = rng(mix(cseed, fi, vi, 3))
      const idx = products.length
      const sizeStep = 1 + vi * between(fr, 0.45, 0.9)
      // Larger sizes cost more; keep the .99 price endings
      const price = vi ? Math.round(fam.price * sizeStep) - 0.01 : fam.price
      const key = `${fi}:${vi}`
      const launchDate =
        (client.id === 'wavesrx' ? WAVES_LAUNCHES[key] : undefined) ??
        `20${intBetween(r, 19, 22)}-0${intBetween(r, 1, 9)}-1${intBetween(r, 0, 9)}`
      // Bigger sizes / bundles sell fewer units
      const baseUnits =
        33 * fam.demand * client.scale * (1 / (1 + vi * 0.55)) * between(r, 0.7, 1.3)

      // Smaller marketplaces carry fewer SKUs; hero products are everywhere
      const reach = between(r, 0, 1)
      const marketplaces = client.marketplaces.filter((mp) => {
        if (mp === 'US') return true
        if (vi === 0) return true
        return reach > { UK: 0.25, CA: 0.35, AU: 0.5, US: 0 }[mp]
      })

      const title = variation
        ? `${client.brand} ${fam.name}, ${variation}`
        : `${client.brand} ${fam.name}`
      const product: Product = {
        idx,
        asin: makeAsin(mix(cseed, fi, vi, 7)),
        parentAsin,
        parentTitle: parentAsin ? `${client.brand} ${fam.name}` : null,
        title,
        shortTitle: variation ? `${fam.short} ${variation}` : fam.short,
        sku: `${client.brand.slice(0, 2).toUpperCase()}-${fam.short
          .replace(/[^A-Za-z]/g, '')
          .slice(0, 4)
          .toUpperCase()}-${String(vi + 1).padStart(2, '0')}`,
        brand: client.brand,
        category: fam.category,
        bsrCategory: fam.bsrCategory,
        keywords: fam.keywords,
        price,
        cogsRatio: between(r, 0.22, 0.32),
        fbaFee: Math.min(3.4 + price * 0.06, 14) * between(r, 0.9, 1.1),
        refundRate: between(r, 0.012, 0.045),
        baseUnits,
        conversion: between(r, 0.085, 0.175),
        buyBox: between(r, 0.93, 0.995),
        tacosBase: between(r, 0.075, 0.15),
        roas: between(r, 2.6, 5.2),
        ctr: between(r, 0.0032, 0.0062),
        rating: Math.round(between(r, 3.9, 4.8) * 10) / 10,
        reviewBase: Math.round(baseUnits * between(r, 25, 60)),
        launchDate,
        marketplaces,
      }
      products.push(product)
      children.push(product)
    })

    if (parentAsin) {
      parents.push({
        asin: parentAsin,
        title: `${client.brand} ${fam.name}`,
        shortTitle: fam.short,
        children,
      })
    }
  })

  const catalog: Catalog = {
    client,
    products,
    parents,
    byAsin: new Map(products.map((p) => [p.asin, p])),
  }
  catalogCache.set(clientId, catalog)
  return catalog
}

/** Expand a comma list of parent/child ASINs to child products; null means "all". */
export function resolveAsins(catalog: Catalog, asinParam: string | undefined): Set<string> | null {
  if (!asinParam) return null
  const out = new Set<string>()
  for (const raw of asinParam.split(',')) {
    const asin = raw.trim().toUpperCase()
    if (!asin) continue
    const parent = catalog.parents.find((p) => p.asin === asin)
    if (parent) parent.children.forEach((c) => out.add(c.asin))
    else if (catalog.byAsin.has(asin)) out.add(asin)
  }
  return out.size ? out : null
}

export function priceIn(product: Product, mp: MarketplaceCode): number {
  return Math.round(product.price * PRICE_LEVEL[mp] * 100) / 100
}
