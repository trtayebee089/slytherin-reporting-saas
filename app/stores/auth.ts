import { defineStore } from 'pinia'
import type { AuthUser } from '~/types/api'
import type { Role } from '~/config/permissions'

export const useAuthStore = defineStore('auth', () => {
  const user = ref<AuthUser | null>(null)

  const isLoggedIn = computed(() => user.value !== null)
  const role = computed<Role | null>(() => user.value?.role ?? null)

  function setUser(next: AuthUser | null) {
    user.value = next
  }

  function setRole(next: Role) {
    if (user.value) user.value = { ...user.value, role: next }
  }

  function clear() {
    user.value = null
  }

  return { user, isLoggedIn, role, setUser, setRole, clear }
})
