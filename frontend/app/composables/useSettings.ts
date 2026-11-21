import type {
  AccountResponse,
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

/** GET /account — the signed-in user's own profile and notification preferences (every role) */
export function useAccount() {
  return useApiFetch<AccountResponse>('/account')
}

export function useSettingsActions() {
  const api = useApi()
  const filters = useFiltersStore()
  return {
    saveProfile: (patch: UpdateProfileRequest) => api.put<UserProfile>('/settings/profile', patch),
    inviteUser: (req: InviteUserRequest) => api.post<TeamMember>('/settings/users/invite', req),
    setRole: (id: string, role: Role) => api.patch<TeamMember>(`/settings/users/${id}`, { role }),
    setUserStatus: (id: string, status: 'active' | 'disabled') =>
      api.patch<TeamMember>(`/settings/users/${id}`, { status }),
    /** Active users get a password-reset email, invited users their invitation again */
    sendUserReset: (id: string) =>
      api.post<{ ok: true; kind: 'reset' | 'invite' }>(`/settings/users/${id}/send-reset`),
    /** Permanent */
    deleteUser: (id: string) => api.delete<{ ok: true }>(`/settings/users/${id}`),
    changeEmail: (email: string, currentPassword: string) =>
      api.put<UserProfile>('/account/email', { email, currentPassword }),
    changePassword: (currentPassword: string, password: string) =>
      api.put<{ ok: true }>('/account/password', {
        currentPassword,
        password,
        password_confirmation: password,
      }),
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
