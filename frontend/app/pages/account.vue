<script setup lang="ts">
/** The signed-in user's own settings. Open to every role (client viewers cannot open Settings). */
useHead({ title: 'My profile' })

const { data, pending, error, refresh } = useAccount()
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="My profile" subtitle="Your details, sign-in, password and notifications" />

    <div v-if="error && !data" class="card">
      <ErrorState :message="friendlyError(error)" :retrying="pending" @retry="refresh()" />
    </div>
    <SkeletonCard v-else-if="!data" variant="list" :rows="5" />

    <template v-else>
      <ProfileTab :profile="data.profile" @saved="refresh()" />
      <SecurityCard :email="data.profile.email" @email-changed="refresh()" />
      <NotificationsTab :prefs="data.notifications" />
    </template>
  </div>
</template>
