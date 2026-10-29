import type { Role } from '~/types/api'

export type { Role }

/**
 * Role → permission map. `useCan('profit.view')` reads from here.
 */

export const ROLE_LABELS: Record<Role, string> = {
  admin: 'Admin',
  team_lead: 'Team lead',
  analyst: 'Analyst',
  client_viewer: 'Client viewer',
}

export const PERMISSIONS = [
  'overview.view',
  'reviews.view',
  'reviews.edit',
  'reviews.approve',
  'sales.view',
  'advertising.view',
  'products.view',
  'launches.view',
  'operations.view',
  'forecast.view',
  'profit.view',
  'alerts.view',
  'alerts.manage',
  'ask.view',
  'workspace.view',
  'settings.view',
  'settings.users',
  'settings.clients',
  'settings.connections',
  'settings.goals',
] as const

export type Permission = (typeof PERMISSIONS)[number]

const ALL: readonly Permission[] = PERMISSIONS

export const ROLE_PERMISSIONS: Record<Role, readonly Permission[]> = {
  admin: ALL,
  team_lead: ALL.filter((p) => p !== 'settings.clients'),
  analyst: ALL.filter(
    (p) => !['settings.users', 'settings.clients', 'settings.goals', 'reviews.approve'].includes(p),
  ),
  client_viewer: [
    'overview.view',
    'reviews.view',
    'sales.view',
    'advertising.view',
    'products.view',
    'launches.view',
    'operations.view',
    'forecast.view',
    'alerts.view',
    'ask.view',
  ],
}
