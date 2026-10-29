// Mock of the Laravel endpoint: never reveals whether the account exists
export default defineEventHandler(() => ({
  ok: true,
  message: 'If that address belongs to an account, a reset link is on its way.',
}))
