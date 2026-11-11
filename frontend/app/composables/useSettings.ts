import type {
  Client,
  CreateClientRequest,
  DataConnection,
  InviteUserRequest,
  MonthlyGoal,
  NotificationPrefs,
  Role,
  SettingsResponse,
  TeamMember,
  UpdateClientRequest,
  UpdateProfileRequest,
  UserProfile,
} from '~/types/api'

/** GET /settings — profile, users, clients, connections, goals, notifications */
export function useSettings() {
  const filters = useFiltersStore()
  return useApiFetch<SettingsResponse>('/settings', () => ({ client: filters.client }))
}

export function useSettingsActions() {
  const api = useApi()
  const filters = useFiltersStore()
  return {
    saveProfile: (patch: UpdateProfileRequest) => api.put<UserProfile>('/settings/profile', patch),
    inviteUser: (req: InviteUserRequest) => api.post<TeamMember>('/settings/users/invite', req),
    setRole: (id: string, role: Role) => api.patch<TeamMember>(`/settings/users/${id}`, { role }),
    createClient: (req: CreateClientRequest) => api.post<Client>('/settings/clients', req),
    updateClient: (id: string, req: UpdateClientRequest) =>
      api.patch<Client>(`/settings/clients/${id}`, req),
    /** Permanent: `confirm` must be the client's name */
    deleteClient: (id: string, confirm: string) =>
      api.delete<{ ok: true }>(`/settings/clients/${id}`, { confirm }),
    reconnect: (id: DataConnection['id']) =>
      api.post<DataConnection>(`/settings/connections/${id}/reconnect`),
    saveGoals: (goals: MonthlyGoal[]) =>
      api.put<MonthlyGoal[]>('/settings/goals', goals, { client: filters.client }),
    saveNotifications: (prefs: NotificationPrefs) =>
      api.put<NotificationPrefs>('/settings/notifications', prefs),
  }
}
