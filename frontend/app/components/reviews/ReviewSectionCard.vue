<script setup lang="ts">
/**
 * One marketplace section of a review: KPI strip, AI-drafted narrative (editable),
 * top gainers / losers, risks, and the Draft → In review → Approved workflow.
 */
import type { ReviewSection, ReviewStatus } from '~/types/api'
import { MARKETPLACES } from '~/config/app'

const props = defineProps<{ section: ReviewSection; type: 'weekly' | 'monthly' }>()
const emit = defineEmits<{ updated: [section: ReviewSection]; comments: [] }>()

const toast = useToast()
const canEdit = useCan('reviews.edit')
const canApprove = useCan('reviews.approve')
const { updateSection } = useReviewActions(() => props.type)

const draft = ref(props.section.narrativeHtml)
watch(
  () => props.section.narrativeHtml,
  (v) => (draft.value = v),
)
const dirty = computed(() => draft.value !== props.section.narrativeHtml)
const locked = computed(() => props.section.status === 'approved')
const saving = ref<string | null>(null)

const mpName = computed(() => MARKETPLACES.find((m) => m.code === props.section.marketplace)?.name)
const openComments = computed(() => props.section.comments.filter((c) => !c.resolved).length)
const cur = computed(() => props.section.currency)

async function save(status?: ReviewStatus, message = 'Draft saved') {
  saving.value = status ?? 'save'
  try {
    const updated = await updateSection(props.section.marketplace, {
      narrativeHtml: draft.value,
      ...(status ? { status } : {}),
    })
    emit('updated', updated)
    toast.add({ title: message, icon: 'i-lucide-check', color: 'success', duration: 2500 })
  } catch (e) {
    toast.add({
      title: 'Could not save',
      description: friendlyError(e),
      color: 'error',
      icon: 'i-lucide-circle-x',
    })
  } finally {
    saving.value = null
  }
}

const kpis = computed(() => {
  const k = props.section.kpis
  return [
    {
      label: 'Sales',
      value: formatMoney(k.sales.value, cur.value, 0),
      change: k.sales.change,
      invert: false,
    },
    { label: 'Units', value: formatNumber(k.units.value), change: k.units.change, invert: false },
    { label: 'TACoS', value: formatPercent(k.tacos.value), change: k.tacos.change, invert: true },
    {
      label: 'Margin',
      value: formatPercent(k.margin.value),
      change: k.margin.change,
      invert: false,
    },
  ]
})
</script>

<template>
  <article
    :id="`section-${section.marketplace}`"
    class="card flex flex-col"
    data-present-section
    :aria-labelledby="`h-${section.marketplace}`"
  >
    <header class="flex flex-wrap items-center justify-between gap-3 px-5 pt-5">
      <div class="flex items-center gap-3 min-w-0">
        <MarketplaceFlag :code="section.marketplace" size="md" />
        <div class="min-w-0">
          <h2 :id="`h-${section.marketplace}`" class="text-base font-semibold text-highlighted">
            {{ section.marketplace }} · {{ mpName }}
          </h2>
          <p class="text-xs text-muted">
            Last edited by {{ section.updatedBy }} · {{ formatRelative(section.updatedAt) }}
            <template v-if="section.approvedBy"> · approved by {{ section.approvedBy }}</template>
          </p>
        </div>
      </div>
      <div class="flex items-center gap-2">
        <StatusChip :status="section.status" />
        <UButton
          size="xs"
          color="neutral"
          variant="ghost"
          icon="i-lucide-message-square"
          :label="openComments ? String(openComments) : undefined"
          :aria-label="`Comments for ${section.marketplace} (${openComments} open)`"
          @click="emit('comments')"
        />
      </div>
    </header>

    <!-- KPI strip -->
    <dl
      class="mx-5 mt-4 grid grid-cols-2 sm:grid-cols-4 gap-px overflow-hidden rounded-lg bg-(--ui-border) ring ring-default"
    >
      <div v-for="k in kpis" :key="k.label" class="bg-default px-3 py-2.5">
        <dt class="text-xs text-muted">{{ k.label }}</dt>
        <dd class="flex items-center gap-2">
          <span class="text-base font-semibold text-highlighted num">{{ k.value }}</span>
          <DeltaBadge :change="k.change" :invert="k.invert" size="xs" variant="text" />
        </dd>
      </div>
    </dl>

    <!-- Narrative -->
    <div class="px-5 mt-5">
      <div class="mb-2 flex items-center justify-between gap-2">
        <h3 class="flex items-center gap-1.5 text-sm font-semibold text-highlighted">
          Narrative
          <UBadge
            v-if="section.updatedBy === 'AI draft'"
            label="AI draft"
            icon="i-lucide-sparkles"
            size="sm"
            variant="subtle"
            color="primary"
          />
        </h3>
        <span v-if="locked" class="flex items-center gap-1 text-xs text-muted">
          <UIcon name="i-lucide-lock" class="size-3.5" /> Locked after approval
        </span>
        <span v-else-if="dirty" class="text-xs text-(--metric-warning)">Unsaved changes</span>
      </div>
      <ClientOnly>
        <RichTextEditor
          v-model="draft"
          :readonly="locked || !canEdit"
          :label="`${section.marketplace} narrative`"
        />
        <template #fallback>
          <SkeletonCard variant="text" :rows="4" />
        </template>
      </ClientOnly>
    </div>

    <!-- Movers + risks -->
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6 px-5 mt-5">
      <ReviewMovers title="Top gainers" :movers="section.gainers" :currency="cur" />
      <ReviewMovers title="Top losers" :movers="section.losers" :currency="cur" />
      <div>
        <h3 class="text-sm font-semibold text-highlighted mb-2">Risks</h3>
        <p v-if="!section.risks.length" class="text-sm text-muted">No open risks.</p>
        <ul v-else class="flex flex-col gap-2">
          <li v-for="(r, i) in section.risks" :key="i" class="flex gap-2 text-sm">
            <SeverityDot :severity="r.severity" class="mt-1.5" />
            <span class="text-default">{{ r.text }}</span>
          </li>
        </ul>
      </div>
    </div>

    <!-- Workflow -->
    <footer
      v-if="canEdit"
      class="mt-5 flex flex-wrap items-center justify-end gap-2 border-t border-default px-5 py-3"
    >
      <template v-if="section.status === 'draft'">
        <UButton
          color="neutral"
          variant="outline"
          size="sm"
          label="Save draft"
          :disabled="!dirty"
          :loading="saving === 'save'"
          @click="save()"
        />
        <UButton
          size="sm"
          icon="i-lucide-send"
          label="Submit for review"
          :loading="saving === 'in_review'"
          @click="save('in_review', 'Submitted for review')"
        />
      </template>
      <template v-else-if="section.status === 'in_review'">
        <UButton
          color="neutral"
          variant="ghost"
          size="sm"
          label="Back to draft"
          :loading="saving === 'draft'"
          @click="save('draft', 'Moved back to draft')"
        />
        <UButton
          color="neutral"
          variant="outline"
          size="sm"
          label="Save changes"
          :disabled="!dirty"
          :loading="saving === 'save'"
          @click="save()"
        />
        <UTooltip
          :text="canApprove ? '' : 'Only team leads and admins can approve'"
          :disabled="canApprove"
        >
          <UButton
            size="sm"
            color="success"
            icon="i-lucide-lock"
            label="Approve and lock"
            :disabled="!canApprove"
            :loading="saving === 'approved'"
            @click="save('approved', `${section.marketplace} section approved`)"
          />
        </UTooltip>
      </template>
      <template v-else>
        <UButton
          v-if="canApprove"
          color="neutral"
          variant="outline"
          size="sm"
          icon="i-lucide-lock-open"
          label="Unlock for edits"
          :loading="saving === 'in_review'"
          @click="save('in_review', 'Section unlocked')"
        />
      </template>
    </footer>
    <div v-else class="h-5" />
  </article>
</template>
