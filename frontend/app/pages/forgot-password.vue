<script setup lang="ts">
definePageMeta({ layout: 'auth' })
useHead({ title: 'Reset password' })

const api = useApi()
const email = ref('')
const pending = ref(false)
const sent = ref(false)
const error = ref('')

async function submit() {
  if (pending.value) return
  pending.value = true
  error.value = ''
  try {
    // POST /auth/forgot-password always succeeds, whether or not the account exists
    await api.post('/auth/forgot-password', { email: email.value })
    sent.value = true
  } catch (e) {
    error.value = friendlyError(e)
  } finally {
    pending.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-8">
    <div>
      <h1 class="text-2xl font-semibold tracking-tight text-highlighted">Reset your password</h1>
      <p class="mt-1 text-sm text-muted">We will email you a link to choose a new password.</p>
    </div>

    <UAlert
      v-if="sent"
      color="success"
      variant="subtle"
      icon="i-lucide-mail-check"
      title="Check your inbox"
      description="If that address belongs to an account, a reset link is on its way."
    />

    <form v-else class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <UAlert v-if="error" color="error" variant="subtle" :title="error" role="alert" />
      <UFormField label="Email" name="email">
        <UInput
          v-model="email"
          type="email"
          autocomplete="email"
          placeholder="you@company.com"
          size="lg"
          class="w-full"
        />
      </UFormField>
      <UButton type="submit" size="lg" block :loading="pending" label="Send reset link" />
    </form>

    <ULink to="/login" class="text-sm text-muted hover:text-default">← Back to sign in</ULink>
  </div>
</template>
