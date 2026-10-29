import type { AuthUser } from '~~/app/types/api'
import { getProfile } from './content'

/** The demo user; name and preferences come from the (editable) profile in Settings */
export function mockUser(): AuthUser {
  const profile = getProfile()
  return {
    id: 'u_1',
    name: profile.name,
    email: profile.email,
    role: 'admin',
    avatarUrl: profile.avatarUrl,
    clients: ['wavesrx', 'northwind', 'kestrel'],
    preferences: { timezone: profile.timezone, defaultMarketplace: profile.defaultMarketplace },
  }
}
