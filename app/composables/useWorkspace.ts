import type {
  TeamMembersResponse,
  MarketplaceCode,
  MarketplaceNote,
  TaskUpdateRequest,
  WorkspaceResponse,
  WorkspaceTask,
} from '~/types/api'

/** GET /workspace — kanban tasks, activity feed, marketplace notes */
export function useWorkspace() {
  const filters = useFiltersStore()
  return useApiFetch<WorkspaceResponse>('/workspace', () => ({
    client: filters.client,
    marketplace: filters.marketplace,
  }))
}

export function useWorkspaceActions() {
  const api = useApi()
  const filters = useFiltersStore()
  const client = () => ({ client: filters.client })
  return {
    updateTask: (id: string, patch: TaskUpdateRequest) =>
      api.patch<WorkspaceTask>(`/workspace/tasks/${id}`, patch, client()),
    saveNote: (mp: MarketplaceCode, body: string) =>
      api.put<MarketplaceNote>(`/workspace/notes/${mp}`, { body }, client()),
  }
}

/** GET /team/members — assignees for alerts and tasks */
export function useTeamMembers() {
  return useApiFetch<TeamMembersResponse>('/team/members', {}, { default: () => [] })
}
