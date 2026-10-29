import type { Currency, MarketplaceCode } from '~/types/api'

export type { MarketplaceCode }

/**
 * Global product settings. Rename the product here and it changes everywhere.
 */
export const APP_CONFIG = {
  name: '[PRODUCT NAME]',
  shortName: 'PN',
  tagline: 'Amazon business reporting',
  logo: '/logo.svg',
  defaultClient: 'wavesrx',
  defaultTimezone: 'Asia/Dhaka',
} as const

export interface MarketplaceMeta {
  code: MarketplaceCode
  name: string
  currency: Currency
  locale: string
}

export const MARKETPLACES: readonly MarketplaceMeta[] = [
  { code: 'US', name: 'United States', currency: 'USD', locale: 'en-US' },
  { code: 'UK', name: 'United Kingdom', currency: 'GBP', locale: 'en-GB' },
  { code: 'CA', name: 'Canada', currency: 'CAD', locale: 'en-CA' },
  { code: 'AU', name: 'Australia', currency: 'AUD', locale: 'en-AU' },
] as const

export const MARKETPLACE_CODES = MARKETPLACES.map((m) => m.code)

export function currencyFor(marketplace: MarketplaceCode | 'ALL'): Currency {
  return MARKETPLACES.find((m) => m.code === marketplace)?.currency ?? 'USD'
}
