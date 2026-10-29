import type { SearchTermsResponse } from '~~/app/types/api'
import { buildAdTable } from '~~/server/utils/mock/advertising'
import { mockDelay, parseQuery } from '~~/server/utils/mock/query'

export default defineEventHandler(async (event): Promise<SearchTermsResponse> => {
  const q = parseQuery(event)
  await mockDelay()
  return buildAdTable(q, 'search-terms') as SearchTermsResponse
})
