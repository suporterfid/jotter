<template>
  <div data-testid="settings-security">
    <section class="settings-section" aria-labelledby="change-password-heading">
      <h2 id="change-password-heading" class="settings-section-title">{{ t('changePassword.heading') }}</h2>
      <ChangePasswordForm ref="passwordForm" />
    </section>

    <!-- The panel draws its own separator and heading. -->
    <div class="settings-panel">
      <TwoFactorPanel
        ref="twoFactorPanel"
        :status="user?.two_factor"
        @changed="updateUser({ two_factor: $event })"
      />
    </div>
  </div>
</template>

<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import TwoFactorPanel from '../../components/TwoFactorPanel.vue'
import { useLeaveGuard } from '../../composables/useLeaveGuard'
import { useSession } from '../../composables/session'
import ChangePasswordForm from './ChangePasswordForm.vue'

// Change password and two-step verification, /settings/security (#481).
// Leaving with recovery codes on screen loses them for good, so it asks first.
const { t } = useI18n()
const { user, updateUser } = useSession()
const passwordForm = ref<InstanceType<typeof ChangePasswordForm> | null>(null)
const twoFactorPanel = ref<InstanceType<typeof TwoFactorPanel> | null>(null)

useLeaveGuard(
  () => !!twoFactorPanel.value?.codesOnScreen || !!passwordForm.value?.dirty,
  () => (twoFactorPanel.value?.codesOnScreen ? t('settings.leaveRecoveryCodes') : t('settings.leaveUnsaved')),
)
</script>

<style scoped src="../page-forms.css"></style>
