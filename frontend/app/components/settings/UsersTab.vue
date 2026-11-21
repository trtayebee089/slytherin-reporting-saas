<script setup lang="ts">
import type { DropdownMenuItem } from '@nuxt/ui'
import type { Client, Role, TeamMember } from '~/types/api'
import { ROLE_LABELS } from '~/config/permissions'
import type { DataColumn } from '~/utils/table'

const props = defineProps<{ users: TeamMember[]; clients: Client[] }>()
const emit = defineEmits<{ changed: [] }>()

const toast = useToast()
const auth = useAuthStore()
const { inviteUser, setRole } = useSettingsActions()

const ROLES = (Object.keys(ROLE_LABELS) as Role[]).map((r) => ({ value: r, label: ROLE_LABELS[r] }))
const ROLE_HELP: Record<Role, string> = {
  admin: 'Everything, including users, clients and connections',
  team_lead: 'Everything except adding clients; can approve reviews',
  analyst: 'All analytics and drafting reviews; no user management',
  client_viewer: 'Read-only dashboards for their own brand; no profit or settings',
}

const local = ref<TeamMember[]>([])
watch(
  () => props.users,
  (u) => (local.value = u.map((x) => ({ ...x }))),
  { immediate: true },
)

const columns: DataColumn<TeamMember>[] = [
  { key: 'name', label: 'Person', format: 'text', width: 'min-w-64' },
  { key: 'role', label: 'Role', format: 'text', width: 'min-w-44' },
  { key: 'status', label: 'Status', format: 'text' },
  {
    key: 'clients',
    label: 'Clients',
    format: 'text',
    sortable: false,
    csv: (r) => r.clients.join(' '),
  },
  { key: 'lastActiveAt', label: 'Last active', format: 'text' },
  {
    key: 'id',
    label: 'Actions',
    format: 'text',
    align: 'right',
    sortable: false,
    hideable: false,
    exportable: false,
  },
]

const displayName = (u: TeamMember) =>
  u.name || (u.status === 'invited' ? 'Pending invite' : u.email.split('@')[0])

/* Row actions: password reset / resend invite, disable / enable, delete */
const { setUserStatus, sendUserReset, deleteUser } = useSettingsActions()
const busyId = ref<string | null>(null)

function rowActions(user: TeamMember): DropdownMenuItem[][] {
  const first: DropdownMenuItem[] = []
  if (user.status === 'invited') {
    first.push({
      label: 'Resend invitation',
      icon: 'i-lucide-mail',
      onSelect: () => sendReset(user),
    })
  } else if (user.status === 'active') {
    first.push({
      label: 'Send password reset',
      icon: 'i-lucide-key-round',
      onSelect: () => sendReset(user),
    })
  }
  first.push(
    user.status === 'disabled'
      ? { label: 'Enable account', icon: 'i-lucide-user-check', onSelect: () => toggleStatus(user) }
      : { label: 'Disable account', icon: 'i-lucide-user-x', onSelect: () => toggleStatus(user) },
  )
  return [
    first,
    [
      {
        label: 'Delete user',
        icon: 'i-lucide-trash-2',
        color: 'error',
        onSelect: () => (deleting.value = user),
      },
    ],
  ]
}

async function sendReset(user: TeamMember) {
  busyId.value = user.id
  try {
    const res = await sendUserReset(user.id)
    toast.add({
      title: res.kind === 'invite' ? 'Invitation sent again' : 'Password reset email sent',
      description:
        res.kind === 'invite'
          ? `${user.email} can set their password from the new link (valid 3 days).`
          : `${user.email} can choose a new password from the link (valid 60 minutes).`,
      icon: 'i-lucide-mail-check',
      color: 'success',
    })
  } catch (e) {
    toast.add({ title: 'Email not sent', description: friendlyError(e), color: 'error' })
  } finally {
    busyId.value = null
  }
}

async function toggleStatus(user: TeamMember) {
  const next = user.status === 'disabled' ? 'active' : 'disabled'
  busyId.value = user.id
  try {
    const updated = await setUserStatus(user.id, next)
    user.status = updated.status
    toast.add({
      title:
        next === 'disabled'
          ? `${displayName(user)} is disabled and signed out`
          : `${displayName(user)} can sign in again`,
      icon: 'i-lucide-check',
      color: 'success',
      duration: 2500,
    })
  } catch (e) {
    toast.add({ title: 'Status not changed', description: friendlyError(e), color: 'error' })
  } finally {
    busyId.value = null
  }
}

const deleting = ref<TeamMember | null>(null)
const deleteBusy = ref(false)
async function confirmDelete() {
  const user = deleting.value
  if (!user) return
  deleteBusy.value = true
  try {
    await deleteUser(user.id)
    local.value = local.value.filter((u) => u.id !== user.id)
    deleting.value = null
    toast.add({
      title: `${user.email} was deleted`,
      icon: 'i-lucide-check',
      color: 'success',
      duration: 2500,
    })
    emit('changed')
  } catch (e) {
    toast.add({ title: 'User not deleted', description: friendlyError(e), color: 'error' })
  } finally {
    deleteBusy.value = false
  }
}

/** Team leads cannot manage admins; nobody manages themselves here */
const canManage = (u: TeamMember) =>
  u.id !== auth.user?.id && (auth.user?.role === 'admin' || u.role !== 'admin')

async function changeRole(user: TeamMember, role: Role) {
  const before = user.role
  user.role = role
  try {
    await setRole(user.id, role)
    toast.add({
      title: `${user.name || user.email} is now ${ROLE_LABELS[role]}`,
      icon: 'i-lucide-check',
      color: 'success',
      duration: 2500,
    })
  } catch (e) {
    user.role = before
    toast.add({ title: 'Role not changed', description: friendlyError(e), color: 'error' })
  }
}

/* Invite */
const inviteOpen = ref(false)
const invite = reactive({ email: '', role: 'analyst' as Role, clients: [] as string[] })
const inviting = ref(false)
const validEmail = computed(() => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(invite.email))
const clientItems = computed(() => props.clients.map((c) => ({ value: c.id, label: c.name })))

function openInvite() {
  Object.assign(invite, {
    email: '',
    role: 'analyst',
    clients: props.clients[0] ? [props.clients[0].id] : [],
  })
  inviteOpen.value = true
}

async function sendInvite() {
  if (!validEmail.value) return
  inviting.value = true
  try {
    const member = await inviteUser({ ...invite })
    local.value = [...local.value, member]
    inviteOpen.value = false
    toast.add({
      title: `Invitation sent to ${member.email}`,
      description: 'They get an email with a link to set their password.',
      icon: 'i-lucide-mail-check',
      color: 'success',
    })
    emit('changed')
  } catch (e) {
    toast.add({ title: 'Invite failed', description: friendlyError(e), color: 'error' })
  } finally {
    inviting.value = false
  }
}

const clientName = (id: string) => props.clients.find((c) => c.id === id)?.name ?? id
</script>

<template>
  <SectionCard title="Users & roles" :description="`${local.length} people with access`" flush>
    <template #actions>
      <UButton size="sm" icon="i-lucide-user-plus" label="Invite user" @click="openInvite" />
    </template>
    <DataTable :rows="local" :columns="columns" row-key="id" export-name="users" :page-size="25">
      <template #cell-name="{ row }">
        <span class="flex items-center gap-3 min-w-0">
          <UAvatar
            :text="
              (row.name || row.email)
                .split(/[ @]/)
                .map((w) => w[0])
                .join('')
                .slice(0, 2)
                .toUpperCase()
            "
            size="sm"
          />
          <span class="flex flex-col min-w-0">
            <span class="font-medium text-highlighted truncate"
              >{{ displayName(row) }}
              <span v-if="row.id === auth.user?.id" class="text-xs font-normal text-muted"
                >(you)</span
              ></span
            >
            <span class="text-xs text-muted truncate">{{ row.email }}</span>
          </span>
        </span>
      </template>
      <template #cell-role="{ row }">
        <USelect
          :model-value="row.role"
          :items="ROLES"
          value-key="value"
          size="xs"
          class="w-40"
          :disabled="row.id === auth.user?.id"
          :aria-label="`Role for ${row.name || row.email}`"
          @update:model-value="(r: Role) => changeRole(row, r)"
        />
      </template>
      <template #cell-status="{ row }">
        <StatusChip :status="row.status" size="xs" />
      </template>
      <template #cell-clients="{ row }">
        <span class="flex flex-wrap gap-1">
          <UBadge
            v-for="c in row.clients"
            :key="c"
            :label="clientName(c)"
            variant="outline"
            color="neutral"
            size="sm"
          />
        </span>
      </template>
      <template #cell-lastActiveAt="{ row }">
        <span class="text-muted">{{
          row.lastActiveAt ? formatRelative(row.lastActiveAt) : '—'
        }}</span>
      </template>
      <template #cell-id="{ row }">
        <UButton
          v-if="row.id === auth.user?.id"
          to="/account"
          size="xs"
          color="neutral"
          variant="ghost"
          icon="i-lucide-user-cog"
          label="My profile"
        />
        <UDropdownMenu
          v-else-if="canManage(row)"
          :items="rowActions(row)"
          :content="{ align: 'end' }"
        >
          <UButton
            size="xs"
            color="neutral"
            variant="ghost"
            icon="i-lucide-ellipsis"
            :loading="busyId === row.id"
            :aria-label="`Actions for ${row.email}`"
          />
        </UDropdownMenu>
      </template>
    </DataTable>

    <UModal
      :open="!!deleting"
      title="Delete this user?"
      :description="deleting ? `${deleting.email} loses access immediately.` : ''"
      @update:open="(v: boolean) => !v && (deleting = null)"
    >
      <template #body>
        <p class="text-sm text-muted">
          This can't be undone. Comments, reviews and imports they made stay, under their name. To
          block access but keep the account, disable it instead.
        </p>
      </template>
      <template #footer>
        <div class="flex w-full justify-end gap-2">
          <UButton color="neutral" variant="ghost" label="Cancel" @click="deleting = null" />
          <UButton
            color="error"
            icon="i-lucide-trash-2"
            label="Delete user"
            :loading="deleteBusy"
            @click="confirmDelete"
          />
        </div>
      </template>
    </UModal>

    <UModal
      v-model:open="inviteOpen"
      title="Invite a user"
      description="They’ll get an email to set up their account."
    >
      <template #body>
        <form id="invite-form" class="flex flex-col gap-4" @submit.prevent="sendInvite">
          <UFormField
            label="Email"
            required
            :error="invite.email && !validEmail ? 'Enter a valid email address' : undefined"
          >
            <UInput
              v-model="invite.email"
              type="email"
              placeholder="name@company.com"
              class="w-full"
              autofocus
            />
          </UFormField>
          <UFormField label="Role" :description="ROLE_HELP[invite.role]">
            <USelect v-model="invite.role" :items="ROLES" value-key="value" class="w-full" />
          </UFormField>
          <UFormField label="Client access">
            <USelectMenu
              v-model="invite.clients"
              :items="clientItems"
              value-key="value"
              multiple
              placeholder="Choose clients"
              class="w-full"
            />
          </UFormField>
        </form>
      </template>
      <template #footer>
        <div class="flex w-full justify-end gap-2">
          <UButton color="neutral" variant="ghost" label="Cancel" @click="inviteOpen = false" />
          <UButton
            type="submit"
            form="invite-form"
            icon="i-lucide-send"
            label="Send invite"
            :loading="inviting"
            :disabled="!validEmail || !invite.clients.length"
          />
        </div>
      </template>
    </UModal>
  </SectionCard>
</template>
