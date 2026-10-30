import { csvCell, findBatch } from '~~/server/utils/mock/dataFeeder'

export default defineEventHandler((event) => {
  const b = findBatch(String(getQuery(event).client), getRouterParam(event, 'id') ?? '')
  if (!b) throw createError({ statusCode: 404, statusMessage: 'Import not found' })
  const bad = b.outcomes.filter((o) => ['invalid', 'duplicate', 'conflict'].includes(o.status))
  const columns = [...new Set(bad.flatMap((o) => Object.keys(o.sourceValues)))]
  const lines = [
    ['Row', 'Status', 'Problems', ...columns].map(csvCell).join(','),
    ...bad.map((o) =>
      [o.rowNumber, o.status, o.errors.join('; '), ...columns.map((c) => o.sourceValues[c] ?? '')]
        .map(csvCell)
        .join(','),
    ),
  ]
  setHeader(event, 'Content-Type', 'text/csv; charset=utf-8')
  setHeader(event, 'Content-Disposition', `attachment; filename="import-${b.id}-errors.csv"`)
  return '\uFEFF' + lines.join('\r\n')
})
