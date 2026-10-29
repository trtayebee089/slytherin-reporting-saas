// Mock of the Laravel endpoint: accepts any token (there are no real accounts in mock mode)
export default defineEventHandler(() => ({ ok: true }))
