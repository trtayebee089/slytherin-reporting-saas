<script setup lang="ts">
import { APP_CONFIG } from '~/config/app'

definePageMeta({ layout: 'auth' })
useHead({ title: 'Sign in' })

const route = useRoute()
const { login } = useAuth()

const form = reactive({ email: '', password: '', remember: true })
const showPassword = ref(false)
const pending = ref(false)
const error = ref('')

async function signIn() {
  if (pending.value) return
  pending.value = true
  error.value = ''
  try {
    await login({ ...form })
    await navigateTo(safeRedirect(route.query.redirect))
  } catch (e) {
    // The API explains failed sign-ins (wrong password, disabled account, too many attempts)
    const message = (e as { data?: { message?: unknown } }).data?.message
    error.value = typeof message === 'string' ? message : friendlyError(e)
  } finally {
    pending.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-8">
    <div class="flex flex-col gap-6">
      <AppLogo class="lg:hidden" />
      <div>
        <h1 class="text-2xl font-semibold tracking-tight text-highlighted">Sign in</h1>
        <p class="mt-1 text-sm text-muted">Welcome back to {{ APP_CONFIG.name }}.</p>
      </div>
    </div>

    <form class="flex flex-col gap-4" novalidate @submit.prevent="signIn()">
      <UAlert
        v-if="error"
        color="error"
        variant="subtle"
        icon="i-lucide-circle-alert"
        :title="error"
        role="alert"
      />
      <UFormField label="Email" name="email">
        <UInput
          v-model="form.email"
          type="email"
          autocomplete="email"
          placeholder="you@company.com"
          size="lg"
          class="w-full"
        />
      </UFormField>

      <UFormField label="Password" name="password">
        <UInput
          v-model="form.password"
          :type="showPassword ? 'text' : 'password'"
          autocomplete="current-password"
          placeholder="••••••••"
          size="lg"
          class="w-full"
          :ui="{ trailing: 'pe-1' }"
        >
          <template #trailing>
            <UButton
              color="neutral"
              variant="link"
              size="sm"
              :icon="showPassword ? 'i-lucide-eye-off' : 'i-lucide-eye'"
              :aria-label="showPassword ? 'Hide password' : 'Show password'"
              :aria-pressed="showPassword"
              @click="showPassword = !showPassword"
            />
          </template>
        </UInput>
      </UFormField>

      <div class="flex items-center justify-between">
        <UCheckbox v-model="form.remember" label="Remember me" />
        <ULink to="/forgot-password" class="text-sm text-muted hover:text-default">
          Forgot password?
        </ULink>
      </div>

      <UButton
        type="submit"
        size="lg"
        block
        :loading="pending"
        label="Sign in"
      />
    </form>
  </div>
</template>
