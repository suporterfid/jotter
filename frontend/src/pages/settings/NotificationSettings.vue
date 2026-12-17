<template>
  <section class="settings-section" data-testid="settings-notifications" aria-labelledby="notification-preferences-heading">
    <h2 id="notification-preferences-heading" class="settings-section-title">{{ t('notificationPreferences.heading') }}</h2>
    <p class="settings-help">{{ t('notificationPreferences.description') }}</p>
    <p v-if="errorMessage" class="settings-alert settings-alert-error" role="alert">{{ errorMessage }}</p>
    <p v-if="loading" class="settings-help" role="status">{{ t('notificationPreferences.loading') }}</p>
    <div v-else class="notification-preferences-list">
      <div v-for="preference in preferences" :key="preference.type" class="notification-preference-row" data-testid="notification-preference-row">
        <div class="notification-preference-text">
          <label class="settings-label" :for="`notification-preference-${preference.type}`">{{ t(`notificationPreferences.types.${preference.type}`) }}</label>
          <small v-if="preference.explicit" class="settings-help">{{ t('notificationPreferences.customized') }}</small>
        </div>
        <select
          :id="`notification-preference-${preference.type}`"
          class="settings-select"
          :data-testid="`notification-preference-${preference.type}`"
          :value="preference.mode"
          :disabled="savingType === preference.type"
          @change="handleModeChange(preference.type, ($event.target as HTMLSelectElement).value as NotificationEmailMode)"
        >
          <option value="immediate">{{ t('notificationPreferences.modes.immediate') }}</option>
          <option value="digest">{{ t('notificationPreferences.modes.digest') }}</option>
          <option value="off">{{ t('notificationPreferences.modes.off') }}</option>
        </select>
      </div>
    </div>
  </section>
</template>

<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { replaceQueryWithout } from '../../router'
import { getNotificationPreferences, updateNotificationPreference } from '../../services/api'
import type { NotificationEmailMode, NotificationPreference, NotificationType } from '../../services/types'
import { confirmAction } from '../../composables/confirm'

// E-mail delivery per notification type, /settings/notifications (#481).
// The e-mail footer links here (`/?notification-preferences=1&unsubscribe=<type>`,
// redirected by the router); `unsubscribe` asks once, then leaves the URL.
const NOTIFICATION_TYPES: NotificationType[] = ['mention', 'note_commented', 'comment_reply', 'note_edited', 'note_moved', 'note_deleted', 'vault_sync']

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const preferences = ref<NotificationPreference[]>([])
const loading = ref(false)
const savingType = ref<NotificationType | null>(null)
const errorMessage = ref<string | null>(null)

onMounted(loadPreferences)

async function loadPreferences(): Promise<void> {
  loading.value = true
  errorMessage.value = null
  try {
    preferences.value = await getNotificationPreferences()
  } catch {
    errorMessage.value = t('notificationPreferences.loadError')
    return
  } finally {
    loading.value = false
  }
  await handleUnsubscribeRequest()
}

async function handleModeChange(type: NotificationType, mode: NotificationEmailMode): Promise<void> {
  savingType.value = type
  errorMessage.value = null
  try {
    const updated = await updateNotificationPreference(type, mode)
    const index = preferences.value.findIndex((preference) => preference.type === type)
    if (index !== -1) preferences.value[index] = updated
  } catch {
    errorMessage.value = t('notificationPreferences.saveError')
  } finally {
    savingType.value = null
  }
}

async function handleUnsubscribeRequest(): Promise<void> {
  const raw = route.query.unsubscribe
  if (raw === undefined) return
  // Drop the parameter first, so a reload or Back does not ask again.
  await replaceQueryWithout(router, ['unsubscribe'])
  const type = typeof raw === 'string' && NOTIFICATION_TYPES.includes(raw as NotificationType) ? raw as NotificationType : null
  const preference = type ? preferences.value.find((item) => item.type === type) : undefined
  if (!type || !preference || preference.mode === 'off') return
  if (!(await confirmAction(t('notificationPreferences.confirmUnsubscribe', { type: t(`notificationPreferences.types.${type}`) })))) return
  await handleModeChange(type, 'off')
}
</script>

<style scoped src="../page-forms.css"></style>
<style scoped>
.notification-preferences-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.notification-preference-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-2) var(--space-4);
  padding: var(--space-3);
  border: var(--border-width-default) solid var(--color-border-default);
  border-radius: var(--radius-md);
}

.notification-preference-text {
  display: flex;
  flex-direction: column;
  min-width: 0;
}

.notification-preference-row .settings-select {
  width: auto;
  min-width: 10rem;
  flex: 0 1 12rem;
}

@media (max-width: 768px) {
  .notification-preference-row .settings-select {
    flex: 1 1 100%;
  }
}
</style>
