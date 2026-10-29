import { ROLE_PERMISSIONS, type Permission } from '~/config/permissions'
import { permissionForPath } from '~/config/navigation'

/** Imperative checks: `const { can } = usePermissions(); can('profit.view')` */
export function usePermissions() {
  const auth = useAuthStore()

  function can(permission: Permission): boolean {
    const role = auth.role
    return !!role && ROLE_PERMISSIONS[role].includes(permission)
  }

  function canVisit(path: string): boolean {
    const permission = permissionForPath(path)
    return !permission || can(permission)
  }

  return { can, canVisit }
}

/** Reactive check for templates: `const canSeeProfit = useCan('profit.view')` */
export function useCan(permission: MaybeRefOrGetter<Permission>) {
  const { can } = usePermissions()
  return computed(() => can(toValue(permission)))
}
