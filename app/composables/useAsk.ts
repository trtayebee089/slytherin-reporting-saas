import type { AskResponse, AskSuggestionsResponse } from '~/types/api'

export interface AskTurn {
  id: string
  question: string
  pending: boolean
  error: string | null
  response: AskResponse | null
}

/** Ask the Data: POST /ask per question, conversation kept in memory for the session */
export function useAsk() {
  const api = useApi()
  const filters = useFiltersStore()
  const turns = useState<AskTurn[]>('ask-turns', () => [])
  const suggestions = useApiFetch<AskSuggestionsResponse>(
    '/ask/suggestions',
    {},
    { default: () => [] },
  )

  async function ask(question: string) {
    const turn: AskTurn = {
      id: crypto.randomUUID(),
      question,
      pending: true,
      error: null,
      response: null,
    }
    turns.value = [...turns.value, turn]
    const update = (patch: Partial<AskTurn>) => {
      turns.value = turns.value.map((t) => (t.id === turn.id ? { ...t, ...patch } : t))
    }
    try {
      const response = await api.post<AskResponse>(
        '/ask',
        { ...filters.apiQuery, question },
        { ...filters.apiQuery },
      )
      update({ pending: false, response })
    } catch (e) {
      update({ pending: false, error: e instanceof Error ? e.message : 'Something went wrong' })
    }
  }

  return { turns, ask, suggestions, clear: () => (turns.value = []) }
}
