<script setup lang="ts">
definePageMeta({ layout: 'auth' })
useHead({ title: 'Choose a password' })

// Reached from password-reset and invitation emails: /reset-password?token=…&email=…
const route = useRoute()
const api = useApi()
const token = computed(() => String(route.query.token ?? ''))
const email = computed(() => String(route.query.email ?? ''))

const form = reactive({ password: '', confirm: '' })
const pending = ref(false)
const done = ref(false)
const error = ref('')

async function submit() {
  if (pending.value) return
  if (form.password !== form.confirm) {
    error.value = 'The passwords do not match.'
    return
  }
  pending.value = true
  error.value = ''
  try {
    await api.post('/auth/reset-password', {
      token: token.value,
      email: email.value,
      password: form.password,
      password_confirmation: form.confirm,
    })
    done.value = true
  } catch (e) {
    const message = (e as { data?: { message?: unknown } }).data?.message
    error.value = typeof message === 'string' ? message : friendlyError(e)
  } finally {
    pending.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-8">
    <div>
      <h1 class="text-2xl font-semibold tracking-tight text-highlighted">Choose a password</h1>
      <p class="mt-1 text-sm text-muted">
        For <span class="font-medium text-default">{{ email || 'your account' }}</span
        >. At least 10 characters, with letters and numbers.
      </p>
    </div>

    <template v-if="done">
      <UAlert
        color="success"
        variant="subtle"
        icon="i-lucide-check"
        title="Password saved"
        description="You can sign in with your new password."
      />
      <UButton to="/login" size="lg" block label="Go to sign in" />
    </template>

    <UAlert
      v-else-if="!token || !email"
      color="warning"
      variant="subtle"
      title="This link is incomplete"
      description="Open the link from your email again, or request a new one."
    />

    <form v-else class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <UAlert v-if="error" color="error" variant="subtle" :title="error" role="alert" />
      <UFormField label="New password" name="password">
        <UInput
          v-model="form.password"
          type="password"
          autocomplete="new-password"
          size="lg"
          class="w-full"
        />
      </UFormField>
      <UFormField label="Repeat password" name="confirm">
        <UInput
          v-model="form.confirm"
          type="password"
          autocomplete="new-password"
          size="lg"
          class="w-full"
        />
      </UFormField>
      <UButton type="submit" size="lg" block :loading="pending" label="Save password" />
    </form>

    <ULink to="/forgot-password" class="text-sm text-muted hover:text-default">
      Request a new link
    </ULink>
  </div>
</template>
