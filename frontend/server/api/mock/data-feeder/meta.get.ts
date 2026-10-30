import type { DataFeederMeta } from '~~/app/types/api'
import { META } from '~~/server/utils/mock/dataFeeder'

export default defineEventHandler((): DataFeederMeta => META)
