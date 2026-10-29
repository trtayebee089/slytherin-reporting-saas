import type { AskSuggestionsResponse } from '~~/app/types/api'
import { ASK_SUGGESTIONS } from '~~/server/utils/mock/content'

export default defineEventHandler((): AskSuggestionsResponse => ASK_SUGGESTIONS)
