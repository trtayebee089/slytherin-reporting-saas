<script setup lang="ts">
import type { Permission } from '~/config/permissions'

useHead({ title: 'Settings' })

const route = useRoute()
const router = useRouter()
const { can } = usePermissions()
const { data, pending, error, refresh } = useSettings()

const ALL_TABS: Array<{ value: string; label: string; icon: string; permission?: Permission }> = [
  { value: 'profile', label: 'Profile', icon: 'i-lucide-user' },
  { value: 'users', label: 'Users & roles', icon: 'i-lucide-users', permission: 'settings.users' },
  {
    value: 'clients',
    label: 'Clients',
    icon: 'i-lucide-building-2',
    permission: 'settings.clients',
  },
  {
    value: 'connections',
    label: 'Data connections',
    icon: 'i-lucide-plug',
    permission: 'settings.connections',
  },
  { value: 'goals', label: 'Goals', icon: 'i-lucide-target' },
  { value: 'notifications', label: 'Notifications', icon: 'i-lucide-bell' },
]
const tabs = computed(() => ALL_TABS.filter((t) => !t.permission || can(t.permission)))

// Tab lives in the URL (?tab=goals) so links from other pages land on the right tab
const tab = computed({
  get: () => {
    const q = typeof route.query.tab === 'string' ? route.query.tab : ''
    return tabs.value.some((t) => t.value === q) ? q : 'profile'
  },
  set: (v: string) =>
    router.replace({ query: { ...route.query, tab: v === 'profile' ? undefined : v } }),
})

const connectionIssues = computed(
  () => data.value?.connections.filter((c) => c.status === 'error').length ?? 0,
)
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader
      title="Settings"
      subtitle="Your profile, the team, clients, data connections, goals and notifications"
    />

    <UTabs
      v-model="tab"
      :items="
        tabs.map((t) => ({
          ...t,
          badge:
            t.value === 'connections' && connectionIssues
              ? { label: String(connectionIssues), color: 'error', variant: 'subtle' }
              : undefined,
        }))
      "
      :content="false"
      variant="link"
      class="-mt-2 overflow-x-auto overflow-y-hidden"
    />

    <div v-if="error && !data" class="card">
      <ErrorState :message="friendlyError(error)" :retrying="pending" @retry="refresh()" />
    </div>
    <SkeletonCard v-else-if="!data" variant="list" :rows="5" />

    <template v-else>
      <template v-if="tab === 'profile'">
        <ProfileTab :profile="data.profile" @saved="refresh()" />
        <SecurityCard :email="data.profile.email" @email-changed="refresh()" />
      </template>
      <UsersTab
        v-else-if="tab === 'users'"
        :users="data.users"
        :clients="data.clients"
        @changed="refresh()"
      />
      <ClientsTab v-else-if="tab === 'clients'" :clients="data.clients" @changed="refresh()" />
      <ConnectionsTab
        v-else-if="tab === 'connections'"
        :connections="data.connections"
        @changed="refresh()"
      />
      <GoalsTab v-else-if="tab === 'goals'" :goals="data.goals" @saved="refresh()" />
      <NotificationsTab v-else-if="tab === 'notifications'" :prefs="data.notifications" />
    </template>
  </div>
</template>
