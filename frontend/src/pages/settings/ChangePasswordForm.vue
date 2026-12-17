<template>
  <form class="settings-form" data-testid="change-password-form" @submit.prevent="submit">
    <p v-if="error" class="settings-alert settings-alert-error" data-testid="change-password-error" role="alert">{{ error }}</p>
    <p v-if="success" class="settings-alert settings-alert-success" data-testid="change-password-success" role="status">{{ t('changePassword.success') }}</p>

    <div class="settings-field">
      <label class="settings-label" for="change-password-current">{{ t('changePassword.currentLabel') }}</label>
      <input
        id="change-password-current"
        v-model="currentPassword"
        type="password"
        class="settings-input"
        autocomplete="current-password"
        data-testid="change-password-current"
        required
        @input="success = false"
      />
    </div>
    <div class="settings-field">
      <label class="settings-label" for="change-password-new">{{ t('changePassword.newLabel') }}</label>
      <input
        id="change-password-new"
        v-model="newPassword"
        type="password"
        class="settings-input"
        autocomplete="new-password"
        data-testid="change-password-new"
        required
        @input="success = false"
      />
    </div>
    <div class="settings-field">
      <label class="settings-label" for="change-password-confirm">{{ t('changePassword.confirmLabel') }}</label>
      <input
        id="change-password-confirm"
        v-model="confirmPassword"
        type="password"
        class="settings-input"
        autocomplete="new-password"
        data-testid="change-password-confirm"
        required
        @input="success = false"
      />
    </div>
    <div class="settings-actions">
      <button
        type="submit"
        class="btn-primary"
        data-testid="change-password-submit"
        :disabled="loading"
      >{{ loading ? t('changePassword.saving') : t('changePassword.submit') }}</button>
    </div>
  </form>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { changePassword } from '../../services/api'

// Change password, on /settings/security (#481). The confirmation stays on
// the page; it no longer closes itself.
const { t } = useI18n()

const currentPassword = ref('')
const newPassword = ref('')
const confirmPassword = ref('')
const error = ref('')
const success = ref(false)
const loading = ref(false)

/** True while any field holds text, so the page can ask before leaving. */
const dirty = computed(() => !!(currentPassword.value || newPassword.value || confirmPassword.value))
defineExpose({ dirty })

async function submit() {
  error.value = ''
  success.value = false

  if (newPassword.value !== confirmPassword.value) {
    error.value = t('changePassword.mismatchError')
    return
  }

  loading.value = true
  try {
    await changePassword(currentPassword.value, newPassword.value)
    success.value = true
    currentPassword.value = ''
    newPassword.value = ''
    confirmPassword.value = ''
  } catch (e: unknown) {
    const axiosError = e as { response?: { data?: { message?: string } } }
    error.value = axiosError.response?.data?.message || t('changePassword.genericError')
  } finally {
    loading.value = false
  }
}
</script>

<style scoped src="../page-forms.css"></style>
