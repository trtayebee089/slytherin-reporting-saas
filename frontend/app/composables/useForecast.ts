import type { ForecastResponse } from '~/types/api'

/** GET /forecast — 90-day sales forecast, inventory runway, ad scenario baseline */
export function useForecast() {
  return useFilteredFetch<ForecastResponse>('/forecast')
}

/**
 * Ad budget scenario computed client-side from the baseline's elasticity:
 * ad sales scale with (1 + Δbudget)^elasticity, organic sales get a halo from ad sales.
 */
export function projectScenario(base: ForecastResponse['scenario'], budgetChange: number) {
  const spend = base.adSpend * (1 + budgetChange)
  const adSales = base.adSales * Math.pow(1 + budgetChange, base.adSalesElasticity)
  const adLift = base.adSales ? adSales / base.adSales - 1 : 0
  const organic = base.organicSales * (1 + adLift * base.organicHalo)
  const sales = adSales + organic
  return { spend, adSales, organicSales: organic, sales, tacos: sales ? spend / sales : 0 }
}
