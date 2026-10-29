import type {
  MarketplaceCode,
  ReviewDocument,
  ReviewSection,
  ReviewSectionUpdate,
} from '~/types/api'

/** GET /reviews/:type — weekly or monthly review document */
export function useReviews(type: MaybeRefOrGetter<'weekly' | 'monthly'>) {
  return useFilteredFetch<ReviewDocument>(() => `/reviews/${toValue(type)}`)
}

/** PATCH /reviews/:type/:marketplace — save narrative or change status */
export function useReviewActions(type: MaybeRefOrGetter<'weekly' | 'monthly'>) {
  const api = useApi()
  const filters = useFiltersStore()
  return {
    updateSection: (mp: MarketplaceCode, patch: ReviewSectionUpdate) =>
      api.patch<ReviewSection>(`/reviews/${toValue(type)}/${mp}`, patch, { ...filters.apiQuery }),
  }
}
