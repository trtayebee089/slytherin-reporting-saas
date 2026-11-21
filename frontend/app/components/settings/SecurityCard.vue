<script setup lang="ts">
/** Sign-in email and password for the signed-in user. Both need the current password. */
const props = defineProps<{ email: string }>()
const emit = defineEmits<{ emailChanged: [email: string] }>()

const toast = useToast()
const auth = useAuthStore()
const { changeEmail, changePassword } = useSettingsActions()

/** Laravel 422 → first message for a field */
function fieldError(e: unknown, field: string): string | undefined {
  const errors = (e as { data?: { errors?: Record<string, string[]> } })?.data?.errors
  return errors?.[field]?.[0]
}

/* Email */
const emailForm = reactive({ email: props.email, currentPassword: '' })
watch(
  () => props.email,
  (v) => (emailForm.email = v),
)
const emailErrors = reactive<Record<string, string | undefined>>({})
const emailSaving = ref(false)
const validEmail = computed(() => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(emailForm.email.trim()))
const emailDirty = computed(
  () => emailForm.email.trim().toLowerCase() !== props.email.toLowerCase(),
)

async function saveEmail() {
  emailSaving.value = true
  Object.assign(emailErrors, { email: undefined, currentPassword: undefined })
  try {
    const profile = await changeEmail(emailForm.email.trim(), emailForm.currentPassword)
    emailForm.currentPassword = ''
    if (auth.user) auth.setUser({ ...auth.user, email: profile.email })
    emit('emailChanged', profile.email)
    toast.add({
      title: 'Sign-in email changed',
      description: `Use ${profile.email} next time you sign in.`,
      icon: 'i-lucide-check',
      color: 'success',
    })
  } catch (e) {
    emailErrors.email = fieldError(e, 'email')
    emailErrors.currentPassword = fieldError(e, 'currentPassword')
    if (!emailErrors.email && !emailErrors.currentPassword) {
      toast.add({ title: 'Email not changed', description: friendlyError(e), color: 'error' })
    }
  } finally {
    emailSaving.value = false
  }
}

/* Password */
const pw = reactive({ current: '', next: '', confirm: '' })
const pwErrors = reactive<Record<string, string | undefined>>({})
const pwSaving = ref(false)
const show = ref(false)
/** Mirrors the server rule: any password of 8+ characters */
const weakReason = computed(() =>
  pw.next && pw.next.length < 8 ? 'Use at least 8 characters' : undefined,
)
const mismatch = computed(() => pw.confirm.length > 0 && pw.confirm !== pw.next)
const pwReady = computed(
  () =>
    pw.current && pw.next && !weakReason.value && pw.next === pw.confirm && pw.next !== pw.current,
)

async function savePassword() {
  pwSaving.value = true
  Object.assign(pwErrors, { currentPassword: undefined, password: undefined })
  try {
    await changePassword(pw.current, pw.next)
    Object.assign(pw, { current: '', next: '', confirm: '' })
    toast.add({
      title: 'Password changed',
      description: 'Other devices were signed out. You stay signed in here.',
      icon: 'i-lucide-shield-check',
      color: 'success',
    })
  } catch (e) {
    pwErrors.currentPassword = fieldError(e, 'currentPassword')
    pwErrors.password = fieldError(e, 'password')
    if (!pwErrors.currentPassword && !pwErrors.password) {
      toast.add({ title: 'Password not changed', description: friendlyError(e), color: 'error' })
    }
  } finally {
    pwSaving.value = false
  }
}
</script>

<template>
  <SectionCard title="Sign-in & security" description="Your sign-in email and password">
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-8">
      <form class="flex flex-col gap-4" @submit.prevent="saveEmail">
        <h3 class="text-sm font-semibold text-highlighted">Sign-in email</h3>
        <UFormField
          label="Email"
          :error="
            emailErrors.email ??
            (emailForm.email && !validEmail ? 'Enter a valid email address' : undefined)
          "
        >
          <UInput v-model="emailForm.email" type="email" autocomplete="email" class="w-full" />
        </UFormField>
        <UFormField
          v-if="emailDirty"
          label="Current password"
          description="Confirm it's you before changing your email."
          :error="emailErrors.currentPassword"
        >
          <UInput
            v-model="emailForm.currentPassword"
            type="password"
            autocomplete="current-password"
            class="w-full"
          />
        </UFormField>
        <div>
          <UButton
            type="submit"
            label="Change email"
            color="neutral"
            variant="outline"
            :loading="emailSaving"
            :disabled="!emailDirty || !validEmail || !emailForm.currentPassword"
          />
        </div>
      </form>

      <form class="flex flex-col gap-4" @submit.prevent="savePassword">
        <h3 class="text-sm font-semibold text-highlighted">Password</h3>
        <UFormField label="Current password" :error="pwErrors.currentPassword">
          <UInput
            v-model="pw.current"
            :type="show ? 'text' : 'password'"
            autocomplete="current-password"
            class="w-full"
          />
        </UFormField>
        <UFormField
          label="New password"
          description="At least 8 characters."
          :error="pwErrors.password ?? weakReason"
        >
          <UInput
            v-model="pw.next"
            :type="show ? 'text' : 'password'"
            autocomplete="new-password"
            class="w-full"
          >
            <template #trailing>
              <UButton
                color="neutral"
                variant="link"
                size="sm"
                :icon="show ? 'i-lucide-eye-off' : 'i-lucide-eye'"
                :aria-label="show ? 'Hide passwords' : 'Show passwords'"
                @click="show = !show"
              />
            </template>
          </UInput>
        </UFormField>
        <UFormField
          label="Confirm new password"
          :error="mismatch ? 'The passwords do not match' : undefined"
        >
          <UInput
            v-model="pw.confirm"
            :type="show ? 'text' : 'password'"
            autocomplete="new-password"
            class="w-full"
          />
        </UFormField>
        <div>
          <UButton
            type="submit"
            label="Change password"
            icon="i-lucide-key-round"
            :loading="pwSaving"
            :disabled="!pwReady"
          />
        </div>
      </form>
    </div>
  </SectionCard>
</template>
