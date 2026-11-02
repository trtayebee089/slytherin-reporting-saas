<script setup lang="ts">
const route = useRoute()
const filters = useFiltersStore()
const canManage = useCan('feeder.products')
const editOpen = ref(false)

const asin = computed(() => String(route.params.asin).toUpperCase())
const { data, pending, error, refresh } = useProductDetail(asin)

// Ignore the previous product's payload while the next one loads
const detail = computed(() => (data.value?.product.asin === asin.value ? data.value : null))
const notFound = computed(
  () => (error.value as { statusCode?: number } | undefined)?.statusCode === 404,
)

useHead({ title: () => detail.value?.product.title ?? asin.value })

const backTo = computed(() => ({ path: '/products', query: filters.urlQuery }))
</script>

<template>
  <div class="flex flex-col gap-6">
    <div class="flex items-center justify-between gap-2">
      <UButton
        :to="backTo"
        color="neutral"
        variant="link"
        size="sm"
        icon="i-lucide-arrow-left"
        label="All products"
        class="px-0"
      />
      <UButton
        v-if="canManage && detail"
        color="neutral"
        variant="outline"
        size="sm"
        icon="i-lucide-pencil"
        label="Edit product"
        @click="editOpen = true"
      />
    </div>
    <ProductFormModal v-if="canManage" v-model:open="editOpen" :asin="asin" @saved="refresh()" />

    <div v-if="notFound" class="card">
      <EmptyState
        icon="i-lucide-package-x"
        :title="`No product with ASIN ${asin}`"
        description="It may belong to another client or have been removed from the catalog."
      >
        <UButton
          :to="backTo"
          color="neutral"
          variant="outline"
          size="sm"
          label="Back to products"
        />
      </EmptyState>
    </div>

    <div v-else-if="error && !detail" class="card">
      <ErrorState :message="friendlyError(error)" :retrying="pending" @retry="refresh()" />
    </div>

    <template v-else-if="!detail">
      <SkeletonCard variant="list" :rows="2" />
      <div class="grid grid-cols-2 lg:grid-cols-3 2xl:grid-cols-6 gap-4">
        <SkeletonCard v-for="i in 6" :key="i" variant="kpi" />
      </div>
    </template>

    <ProductDetailView v-else :detail="detail" />
  </div>
</template>
