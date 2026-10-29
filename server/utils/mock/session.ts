import type { AuthUser } from '~~/app/types/api'

export const MOCK_USER: AuthUser = {
  id: 'u_1',
  name: 'Demo User',
  email: 'demo@company.com',
  role: 'admin',
  avatarUrl: null,
  clients: ['wavesrx', 'northwind', 'kestrel'],
}
