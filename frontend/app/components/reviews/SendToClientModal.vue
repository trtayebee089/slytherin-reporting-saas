<script setup lang="ts">
/**
 * "Send to client": preview, then POST /reviews/:type/send. Recipients must be users with access
 * to this client (the API rejects anyone else); mail goes through the server's configured mailer.
 */
import type { ReviewDocument } from '~/types/api'

const open = defineModel<boolean>('open', { default: false })
const props = defineProps<{ doc: ReviewDocument }>()

const toast = useToast()
const recipients = ref<string[]>([])
const subject = ref('')
const message = ref('')
const sending = ref(false)

watch(open, (o) => {
  if (!o) return
  recipients.value = [...props.doc.recipients]
  subject.value = `${props.doc.title} · ${formatPeriod(props.doc.period.current.from, props.doc.period.current.to)}`
  message.value = 'Hi team, here is this period’s review. Happy to walk through it on Thursday.'
})

const notApproved = computed(() => props.doc.sections.filter((s) => s.status !== 'approved'))

const { send: sendReview } = useReviewActions(() => props.doc.type)
const sendError = ref('')
async function send() {
  sending.value = true
  sendError.value = ''
  try {
    const res = await sendReview({
      recipients: recipients.value,
      subject: subject.value,
      message: message.value,
    })
    open.value = false
    toast.add({
      title: 'Review sent',
      description: `To ${res.sentTo.join(', ')}`,
      icon: 'i-lucide-mail-check',
      color: 'success',
    })
  } catch (e) {
    const { message: msg, fields } = apiError(e)
    sendError.value = fields.recipients || fields.subject || msg
  } finally {
    sending.value = false
  }
}
</script>

<template>
  <UModal
    v-model:open="open"
    title="Send to client"
    description="Preview the email before it goes out."
    :ui="{ content: 'sm:max-w-3xl' }"
  >
    <template #body>
      <div class="flex flex-col gap-4">
        <UAlert
          v-if="notApproved.length"
          color="warning"
          variant="subtle"
          icon="i-lucide-triangle-alert"
          :title="`${notApproved.length} section${notApproved.length > 1 ? 's are' : ' is'} not approved yet`"
          :description="`${notApproved.map((s) => s.marketplace).join(', ')} will be sent as they are now.`"
        />
        <UAlert
          v-if="sendError"
          color="error"
          variant="subtle"
          icon="i-lucide-circle-alert"
          :title="sendError"
        />
        <UFormField label="To" description="People with access to this client in the dashboard">
          <UInputTags v-model="recipients" placeholder="Add email…" class="w-full" />
        </UFormField>
        <UFormField label="Subject">
          <UInput v-model="subject" class="w-full" />
        </UFormField>
        <UFormField label="Message">
          <UTextarea v-model="message" :rows="2" autoresize class="w-full" />
        </UFormField>

        <div class="rounded-lg ring ring-default bg-muted/40 p-4 max-h-80 overflow-y-auto">
          <p class="text-xs uppercase tracking-wider text-dimmed mb-3">Preview</p>
          <p class="text-sm text-default mb-4 whitespace-pre-line">{{ message }}</p>
          <ClientOnly>
            <section v-for="s in doc.sections" :key="s.marketplace" class="mb-5 last:mb-0">
              <h3 class="flex items-center gap-2 text-sm font-semibold text-highlighted mb-1.5">
                <MarketplaceFlag :code="s.marketplace" />{{ s.marketplace }}
                <StatusChip v-if="s.status !== 'approved'" :status="s.status" size="xs" />
              </h3>
              <!-- eslint-disable vue/no-v-html -- narrative passes through the allow-list sanitizer -->
              <div
                class="text-sm text-default leading-relaxed [&_p]:mb-2 [&_strong]:font-semibold"
                v-html="sanitizeHtml(s.narrativeHtml)"
              />
              <!-- eslint-enable vue/no-v-html -->
            </section>
          </ClientOnly>
        </div>
      </div>
    </template>
    <template #footer>
      <div class="flex w-full items-center justify-between gap-2">
        <span class="text-xs text-muted"
          >{{ recipients.length }} recipient{{ recipients.length === 1 ? '' : 's' }}</span
        >
        <div class="flex gap-2">
          <UButton color="neutral" variant="ghost" label="Cancel" @click="open = false" />
          <UButton
            icon="i-lucide-send"
            label="Send"
            :loading="sending"
            :disabled="!recipients.length"
            @click="send"
          />
        </div>
      </div>
    </template>
  </UModal>
</template>
