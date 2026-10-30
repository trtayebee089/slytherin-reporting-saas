import type { ImportBatchDetail, ImportSource, ImportType } from '~~/app/types/api'
import { createBatch, publicBatch } from '~~/server/utils/mock/dataFeeder'
import { mockDelay } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<ImportBatchDetail> => {
  const parts = (await readMultipartFormData(event)) ?? []
  const field = (name: string) =>
    parts.find((p) => p.name === name && !p.filename)?.data.toString('utf8')
  const file = parts.find((p) => p.name === 'file' && p.filename)
  if (!file || !/\.(csv|xlsx)$/i.test(file.filename ?? '')) {
    throw createError({
      statusCode: 422,
      statusMessage: 'Only .csv and .xlsx files are supported.',
      data: {
        message: 'Only .csv and .xlsx files are supported.',
        errors: { file: ['Only .csv and .xlsx files are supported.'] },
      },
    })
  }
  await mockDelay(300, 600)
  setResponseStatus(event, 201)
  return publicBatch(
    createBatch({
      client: String(getQuery(event).client ?? 'wavesrx'),
      importType: (field('importType') ?? 'marketplace_daily_metrics') as ImportType,
      source: (field('source') ?? 'generic') as ImportSource,
      filename: file.filename!,
      bytes: file.data,
      market: field('market') || undefined,
      currency: field('currency') || undefined,
    }),
  )
})
