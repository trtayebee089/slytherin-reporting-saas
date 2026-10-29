import type { ProductNote } from '~~/app/types/api'

/** Notes added from the product page, kept in memory for the life of the dev server */
const store = new Map<string, ProductNote[]>()

export function notesFor(clientId: string, asin: string): ProductNote[] {
  return store.get(`${clientId}|${asin}`) ?? []
}

export function addNote(
  clientId: string,
  asin: string,
  body: string,
  author = 'Demo User',
): ProductNote {
  const key = `${clientId}|${asin}`
  const note: ProductNote = {
    id: `n_${Date.now().toString(36)}`,
    author,
    body,
    createdAt: new Date().toISOString(),
  }
  store.set(key, [note, ...(store.get(key) ?? [])])
  return note
}
