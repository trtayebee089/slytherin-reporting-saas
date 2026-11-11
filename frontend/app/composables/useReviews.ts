import type {
  Comment,
  MarketplaceCode,
  ReviewDocument,
  ReviewSection,
  ReviewSectionUpdate,
} from '~/types/api'

/** GET /reviews/:type — weekly or monthly review document */
export function useReviews(type: MaybeRefOrGetter<'weekly' | 'monthly'>) {
  return useFilteredFetch<ReviewDocument>(() => `/reviews/${toValue(type)}`)
}

/** Writes on a review. Each resolves after the API saved the change. */
export function useReviewActions(type: MaybeRefOrGetter<'weekly' | 'monthly'>) {
  const api = useApi()
  const filters = useFiltersStore()
  const base = () => `/reviews/${toValue(type)}`
  const query = () => ({ ...filters.apiQuery })
  return {
    /** PATCH /reviews/:type/:marketplace — save narrative or change status */
    updateSection: (mp: MarketplaceCode, patch: ReviewSectionUpdate) =>
      api.patch<ReviewSection>(`${base()}/${mp}`, patch, query()),
    /** POST /reviews/:type/:marketplace/comments — new thread, or a reply with parentId; returns the thread */
    addComment: (mp: MarketplaceCode, body: string, parentId?: string) =>
      api.post<Comment>(`${base()}/${mp}/comments`, { body, parentId }, query()),
    /** PATCH /reviews/:type/:marketplace/comments/:id */
    resolveComment: (mp: MarketplaceCode, id: string, resolved: boolean) =>
      api.patch<Comment>(`${base()}/${mp}/comments/${id}`, { resolved }, query()),
    /** POST /reviews/:type/versions/:id/restore — returns the updated section */
    restoreVersion: (id: string) =>
      api.post<ReviewSection>(`${base()}/versions/${id}/restore`, {}, query()),
    /** POST /reviews/:type/send */
    send: (req: { recipients: string[]; subject: string; message: string }) =>
      api.post<{ ok: true; sentTo: string[]; notApproved: MarketplaceCode[] }>(
        `${base()}/send`,
        req,
        query(),
      ),
  }
}
