<template>
  <PageLayout :title="t('settings.title')" :sections="sections">
    <RouterView />
  </PageLayout>
</template>

<script setup lang="ts">
import { computed, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import PageLayout, { type PageSection } from '../../components/PageLayout.vue'
import { useSession } from '../../composables/session'

/**
 * Settings (#481): profile, security, connected apps and notification
 * preferences, one route each under /settings. Profile and Security only
 * exist for local accounts; a sign-in provider owns them otherwise.
 */
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { authProvider } = useSession()

// Unknown provider (config still loading) keeps every section, so a deep link
// to /settings/security is not bounced before /auth/config answers.
const hasLocalAuth = computed(() => authProvider.value === null || authProvider.value === 'local')

const sections = computed<PageSection[]>(() => [
  ...(hasLocalAuth.value
    ? [
        { name: 'settings-profile', label: t('settings.sections.profile') },
        { name: 'settings-security', label: t('settings.sections.security') },
      ]
    : []),
  { name: 'settings-connected-apps', label: t('settings.sections.connectedApps') },
  { name: 'settings-notifications', label: t('settings.sections.notifications') },
])

watch([() => route.meta.localAuth, hasLocalAuth], ([localOnly, local]) => {
  if (localOnly && !local) void router.replace({ name: 'settings-notifications' })
}, { immediate: true })
</script>
