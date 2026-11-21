import type { Permission } from './permissions'

export interface NavItem {
  label: string
  icon: string
  to: string
  permission: Permission
  /** Key of a live counter shown as a badge (e.g. unread alerts) */
  badge?: 'alerts'
  /** Sub-pages shown under a collapsible parent (the parent itself is not a page) */
  children?: NavItem[]
}

export interface NavGroup {
  label: string
  items: NavItem[]
}

export const NAVIGATION: NavGroup[] = [
  {
    label: 'Reviews',
    items: [
      {
        label: 'Overview',
        icon: 'i-lucide-layout-dashboard',
        to: '/overview',
        permission: 'overview.view',
      },
      {
        label: 'Weekly Review',
        icon: 'i-lucide-calendar-range',
        to: '/reviews/weekly',
        permission: 'reviews.view',
      },
      {
        label: 'Monthly Review',
        icon: 'i-lucide-calendar-days',
        to: '/reviews/monthly',
        permission: 'reviews.view',
      },
    ],
  },
  {
    label: 'Performance',
    items: [
      { label: 'Sales', icon: 'i-lucide-trending-up', to: '/sales', permission: 'sales.view' },
      {
        label: 'Advertising',
        icon: 'i-lucide-megaphone',
        to: '/advertising',
        permission: 'advertising.view',
      },
      { label: 'Products', icon: 'i-lucide-package', to: '/products', permission: 'products.view' },
      {
        label: 'New Launches',
        icon: 'i-lucide-rocket',
        to: '/launches',
        permission: 'launches.view',
      },
      {
        label: 'Target Planner',
        icon: 'i-lucide-target',
        to: '/targets',
        permission: 'targets.view',
      },
    ],
  },
  {
    label: 'Operations',
    items: [
      {
        label: 'Inventory & Operations',
        icon: 'i-lucide-warehouse',
        to: '/operations',
        permission: 'operations.view',
      },
      {
        label: 'Forecasting',
        icon: 'i-lucide-chart-spline',
        to: '/forecast',
        permission: 'forecast.view',
      },
    ],
  },
  {
    label: 'Money',
    items: [
      { label: 'Profit', icon: 'i-lucide-wallet', to: '/profit', permission: 'profit.view' },
      {
        label: 'Money Back',
        icon: 'i-lucide-hand-coins',
        to: '/money-back',
        permission: 'profit.view',
        children: [
          {
            label: 'Returns',
            icon: 'i-lucide-undo-2',
            to: '/money-back/returns',
            permission: 'profit.view',
          },
          {
            label: 'Lost & Damaged',
            icon: 'i-lucide-package-x',
            to: '/money-back/lost-damaged',
            permission: 'profit.view',
          },
        ],
      },
    ],
  },
  {
    label: 'Insights',
    items: [
      {
        label: 'Alerts',
        icon: 'i-lucide-bell',
        to: '/alerts',
        permission: 'alerts.view',
        badge: 'alerts',
      },
      { label: 'Ask the Data', icon: 'i-lucide-sparkles', to: '/ask', permission: 'ask.view' },
    ],
  },
  {
    label: 'Team',
    items: [
      {
        label: 'Team Workspace',
        icon: 'i-lucide-kanban',
        to: '/workspace',
        permission: 'workspace.view',
      },
    ],
  },
  {
    label: 'Data',
    items: [
      {
        label: 'Data Feeder',
        icon: 'i-lucide-database-zap',
        to: '/data-feeder',
        permission: 'feeder.view',
      },
    ],
  },
  {
    label: 'Admin',
    items: [
      {
        label: 'Settings',
        icon: 'i-lucide-settings',
        to: '/settings',
        permission: 'settings.view',
      },
    ],
  },
]

/** Permission needed to open a route, taken from the nav item that owns it. */
export function permissionForPath(path: string): Permission | undefined {
  for (const group of NAVIGATION) {
    for (const item of group.items) {
      for (const child of item.children ?? []) {
        if (path === child.to || path.startsWith(`${child.to}/`)) return child.permission
      }
      if (path === item.to || path.startsWith(`${item.to}/`)) return item.permission
    }
  }
  return undefined
}
