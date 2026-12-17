<template>
  <div data-testid="settings-profile">
    <section class="settings-section" aria-labelledby="profile-name-heading">
      <h2 id="profile-name-heading" class="settings-section-title">{{ t('profile.heading') }}</h2>

      <p v-if="error" class="settings-alert settings-alert-error" data-testid="profile-error" role="alert">{{ error }}</p>
      <p v-if="success" class="settings-alert settings-alert-success" data-testid="profile-success" role="status">{{ t('profile.success') }}</p>

      <form class="settings-form" @submit.prevent="submit">
        <div class="settings-field">
          <label class="settings-label" for="profile-name">{{ t('profile.nameLabel') }}</label>
          <input
            id="profile-name"
            v-model="name"
            type="text"
            class="settings-input"
            maxlength="191"
            autocomplete="name"
            data-testid="profile-name"
            required
            @input="success = false"
          />
          <p class="settings-help">{{ t('profile.emailHelp', { email }) }}</p>
        </div>
        <div class="settings-actions">
          <button type="submit" class="btn-primary" data-testid="profile-submit" :disabled="loading || !name.trim() || !dirty">
            {{ loading ? t('profile.saving') : t('profile.submit') }}
          </button>
        </div>
      </form>
    </section>

    <!-- The panel draws its own separator and heading. -->
    <div class="settings-panel">
      <MyDataPanel :deletion-requested-at="user?.deletion_requested_at" @deletion-changed="updateUser({ deletion_requested_at: $event })" />
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import MyDataPanel from '../../components/MyDataPanel.vue'
import { useLeaveGuard } from '../../composables/useLeaveGuard'
import { useSession } from '../../composables/session'
import { updateProfile } from '../../services/api'

// The person corrects their own name (#390, LGPD right to correction) and
// sees "Your data" (export, deletion request). /settings/profile, #481.
const { t } = useI18n()
const { user, updateUser } = useSession()

const savedName = computed(() => user.value?.name ?? '')
const email = computed(() => user.value?.email ?? '')
const name = ref(savedName.value)
const error = ref('')
const success = ref(false)
const loading = ref(false)
const dirty = computed(() => name.value.trim() !== savedName.value)

// The session can arrive after the page (deep link while /auth/me loads).
watch(savedName, (next, previous) => {
  if (name.value === previous) name.value = next
})

useLeaveGuard(() => dirty.value && !loading.value, () => t('settings.leaveUnsaved'))

async function submit() {
  error.value = ''
  success.value = false
  loading.value = true
  try {
    const saved = await updateProfile(name.value.trim())
    name.value = saved
    updateUser({ name: saved })
    success.value = true
  } catch (e: unknown) {
    const data = (e as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } })?.response?.data
    error.value = (data?.errors ? Object.values(data.errors)[0]?.[0] : undefined) || data?.message || t('profile.genericError')
  } finally {
    loading.value = false
  }
}
</script>

<style scoped src="../page-forms.css"></style>
