<script setup lang="ts">
import type { MarketplaceFilter, UserProfile } from '~/types/api'
import { ROLE_LABELS } from '~/config/permissions'

const props = defineProps<{ profile: UserProfile }>()
const emit = defineEmits<{ saved: [] }>()

const toast = useToast()
const auth = useAuthStore()
const { saveProfile } = useSettingsActions()

const form = reactive({ ...props.profile })
watch(
  () => props.profile,
  (p) => Object.assign(form, p),
)
const dirty = computed(() =>
  (['name', 'timezone', 'defaultMarketplace'] as const).some((k) => form[k] !== props.profile[k]),
)
const saving = ref(false)

const TIMEZONES = [
  'Asia/Dhaka',
  'Asia/Kolkata',
  'Europe/London',
  'America/New_York',
  'America/Los_Angeles',
  'America/Toronto',
  'Australia/Sydney',
  'UTC',
]
const MARKETPLACES: Array<{ value: MarketplaceFilter; label: string }> = [
  { value: 'ALL', label: 'All marketplaces' },
  { value: 'US', label: 'United States' },
  { value: 'UK', label: 'United Kingdom' },
  { value: 'CA', label: 'Canada' },
  { value: 'AU', label: 'Australia' },
]

const initials = computed(() =>
  (form.name.trim() || form.email)
    .split(/[ @]/)
    .map((w) => w[0])
    .join('')
    .slice(0, 2)
    .toUpperCase(),
)

async function save() {
  saving.value = true
  try {
    await saveProfile({
      name: form.name,
      timezone: form.timezone,
      defaultMarketplace: form.defaultMarketplace,
    })
    if (auth.user) {
      auth.setUser({
        ...auth.user,
        name: form.name,
        preferences: { timezone: form.timezone, defaultMarketplace: form.defaultMarketplace },
      })
    }
    useFiltersStore().setDefaultMarketplace(form.defaultMarketplace)
    toast.add({ title: 'Profile saved', icon: 'i-lucide-check', color: 'success', duration: 2000 })
    emit('saved')
  } catch (e) {
    toast.add({ title: 'Profile not saved', description: friendlyError(e), color: 'error' })
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <SectionCard title="Profile" description="How you appear to the team, and your defaults">
    <form class="flex flex-col gap-5 max-w-xl" @submit.prevent="save">
      <div class="flex items-center gap-4">
        <UAvatar :text="initials" size="xl" color="primary" :alt="form.name" />
        <div>
          <p class="text-sm font-medium text-highlighted">{{ form.name }}</p>
          <UBadge
            v-if="auth.user"
            :label="ROLE_LABELS[auth.user.role]"
            variant="subtle"
            size="sm"
          />
        </div>
      </div>
      <UFormField label="Full name" required>
        <UInput v-model="form.name" class="w-full" autocomplete="name" />
      </UFormField>
      <UFormField label="Email" description="Change it under Sign-in & security below.">
        <UInput :model-value="form.email" disabled class="w-full" />
      </UFormField>
      <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <UFormField label="Timezone" description="Dates and times are shown in this zone.">
          <USelect v-model="form.timezone" :items="TIMEZONES" class="w-full" />
        </UFormField>
        <UFormField label="Default marketplace" description="Used when you open the dashboard.">
          <USelect
            v-model="form.defaultMarketplace"
            :items="MARKETPLACES"
            value-key="value"
            class="w-full"
          />
        </UFormField>
      </div>
      <div>
        <UButton
          type="submit"
          label="Save profile"
          :loading="saving"
          :disabled="!dirty || !form.name.trim()"
        />
      </div>
    </form>
  </SectionCard>
</template>
