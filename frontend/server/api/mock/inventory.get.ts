import type { InventoryResponse, StockHealth } from '~~/app/types/api'
import { DATA_END } from '~~/server/utils/mock/catalog'
import {
  accountHealth,
  fbaCapacity,
  inboundShipments,
  inventoryRows,
} from '~~/server/utils/mock/inventory'
import { csvParam, mockDelay, parseQuery, sortRows } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<InventoryResponse> => {
  const q = parseQuery(event)
  await mockDelay()
  const status = csvParam(q.raw.status)
  const inScope = inventoryRows(q.client).filter(
    (r) => q.mps.includes(r.marketplace) && (!q.asins || q.asins.has(r.asin)),
  )
  const summary: Record<StockHealth, number> = {
    healthy: 0,
    low: 0,
    critical: 0,
    overstock: 0,
    out_of_stock: 0,
  }
  inScope.forEach((r) => summary[r.status]++)
  const rows = inScope.filter((r) => !status || status.includes(r.status))
  return {
    asOf: DATA_END,
    rows: q.sort
      ? sortRows(rows, q.sort, 'daysOfCover')
      : [...rows].sort((a, b) => (a.daysOfCover ?? 1e9) - (b.daysOfCover ?? 1e9)),
    summary,
    capacity: fbaCapacity(q.client, q.mps),
    shipments: inboundShipments(q.client, q.mps),
    accountHealth: accountHealth(q.mps),
  }
})
