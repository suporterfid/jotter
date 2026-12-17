<template>
  <div data-testid="admin-users">
    <p v-if="error" class="settings-alert settings-alert-error" role="alert" data-testid="admin-error">{{ error }}</p>
    <p v-if="notice" class="settings-alert settings-alert-success" role="status" data-testid="admin-notice">{{ notice }}</p>

    <section v-if="pendingSignups.length" class="settings-section" aria-labelledby="admin-pending-heading">
      <h2 id="admin-pending-heading" class="settings-section-title">{{ t('adminPanel.pendingSignups') }}</h2>
      <p class="settings-help">{{ t('adminPanel.pendingSignupsHelp') }}</p>
      <table class="data-table" data-testid="admin-pending-signups">
        <thead>
          <tr>
            <th scope="col">{{ t('adminPanel.nameColumn') }}</th>
            <th scope="col">{{ t('adminPanel.requestedColumn') }}</th>
            <th scope="col" class="data-actions"><span class="visually-hidden">{{ t('adminPanel.actionsColumn') }}</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="u in pendingSignups" :key="u.id" :data-testid="`admin-pending-${u.id}`">
            <td :data-label="t('adminPanel.nameColumn')"><strong>{{ u.name }}</strong><span class="data-meta">{{ u.email }}</span></td>
            <td :data-label="t('adminPanel.requestedColumn')">{{ u.signup_requested_at ? formatDate(u.signup_requested_at) : '—' }}</td>
            <td class="data-actions">
              <span class="data-actions-group">
                <button class="btn-success btn-small" :disabled="loading" :data-testid="`admin-approve-${u.id}`" @click="decideSignup(u, 'approve')">{{ t('adminPanel.approve') }}</button>
                <button class="btn-danger btn-small" :disabled="loading" :data-testid="`admin-reject-${u.id}`" @click="decideSignup(u, 'reject')">{{ t('adminPanel.reject') }}</button>
              </span>
            </td>
          </tr>
        </tbody>
      </table>
    </section>

    <section v-if="deletionRequests.length" class="settings-section" aria-labelledby="admin-deletion-heading">
      <h2 id="admin-deletion-heading" class="settings-section-title">{{ t('adminPanel.deletionRequests') }}</h2>
      <p class="settings-help">{{ t('adminPanel.deletionRequestsHelp') }}</p>
      <table class="data-table" data-testid="admin-deletion-requests">
        <thead>
          <tr>
            <th scope="col">{{ t('adminPanel.nameColumn') }}</th>
            <th scope="col">{{ t('adminPanel.requestedColumn') }}</th>
            <th scope="col" class="data-actions"><span class="visually-hidden">{{ t('adminPanel.actionsColumn') }}</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="u in deletionRequests" :key="u.id" :data-testid="`admin-deletion-request-${u.id}`">
            <td :data-label="t('adminPanel.nameColumn')"><strong>{{ u.name }}</strong><span class="data-meta">{{ u.email }}</span></td>
            <td :data-label="t('adminPanel.requestedColumn')">{{ u.deletion_requested_at ? formatDate(u.deletion_requested_at) : '—' }}</td>
            <td class="data-actions">
              <button class="btn-danger btn-small" :disabled="loading" :data-testid="`admin-delete-requested-${u.id}`" @click="deleteUser(u)">{{ t('adminPanel.deleteUser') }}</button>
            </td>
          </tr>
        </tbody>
      </table>
    </section>

    <section class="settings-section" aria-labelledby="admin-users-heading">
      <h2 id="admin-users-heading" class="settings-section-title">{{ t('adminPanel.usersList') }}</h2>
      <p v-if="loaded && accounts.length === 0" class="data-empty">{{ t('adminPanel.noUsers') }}</p>
      <table v-else class="data-table" data-testid="admin-users-table">
        <thead>
          <tr>
            <th scope="col">{{ t('adminPanel.nameColumn') }}</th>
            <th scope="col">{{ t('adminPanel.statusColumn') }}</th>
            <th scope="col" class="data-actions"><span class="visually-hidden">{{ t('adminPanel.actionsColumn') }}</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="u in accounts" :key="u.id" :data-testid="`admin-user-${u.id}`">
            <td :data-label="t('adminPanel.nameColumn')"><strong>{{ u.name }}</strong><span class="data-meta">{{ u.email }}</span></td>
            <td :data-label="t('adminPanel.statusColumn')">
              {{ u.is_active === false ? t('adminPanel.deactivatedTag') : t('adminPanel.activeTag') }}<template v-if="u.is_admin"> · {{ t('adminPanel.adminTag') }}</template>
            </td>
            <td class="data-actions">
              <form
                v-if="resettingId === u.id"
                class="reset-form"
                :data-testid="`admin-reset-password-form-${u.id}`"
                @submit.prevent="submitReset(u)"
              >
                <label class="settings-label" :for="`admin-reset-password-${u.id}`">{{ t('adminPanel.newPasswordFor', { email: u.email }) }}</label>
                <input
                  :id="`admin-reset-password-${u.id}`"
                  ref="resetInput"
                  v-model="resetPasswordValue"
                  type="password"
                  class="settings-input"
                  autocomplete="new-password"
                  data-testid="admin-reset-password-input"
                  required
                />
                <span class="data-actions-group">
                  <button type="button" class="btn-secondary btn-small" data-testid="admin-reset-password-cancel" @click="cancelReset">{{ t('adminPanel.cancel') }}</button>
                  <button type="submit" class="btn-primary btn-small" :disabled="loading || !resetPasswordValue" data-testid="admin-reset-password-submit">{{ t('adminPanel.resetPasswordSubmit') }}</button>
                </span>
              </form>
              <span v-else class="data-actions-group">
                <button class="btn-secondary btn-small" data-testid="admin-reset-password-btn" :disabled="loading" @click="startReset(u)">{{ t('adminPanel.resetPassword') }}</button>
                <button v-if="u.is_active !== false" class="btn-warning btn-small" :disabled="loading" :data-testid="`admin-deactivate-${u.id}`" @click="toggleDeactivate(u, true)">{{ t('adminPanel.deactivate') }}</button>
                <button v-else class="btn-success btn-small" :disabled="loading" :data-testid="`admin-reactivate-${u.id}`" @click="toggleDeactivate(u, false)">{{ t('adminPanel.reactivate') }}</button>
                <button class="btn-danger btn-small" :disabled="loading" :data-testid="`admin-delete-user-${u.id}`" @click="deleteUser(u)">{{ t('adminPanel.deleteUser') }}</button>
              </span>
            </td>
          </tr>
        </tbody>
      </table>
    </section>

    <section class="settings-section" aria-labelledby="admin-create-user-heading">
      <h2 id="admin-create-user-heading" class="settings-section-title">{{ t('adminPanel.createLocalUser') }}</h2>
      <form class="settings-form" data-testid="admin-create-user-form" @submit.prevent="createUser">
        <div class="settings-field">
          <label class="settings-label" for="admin-new-user-name">{{ t('adminPanel.fullName') }}</label>
          <input id="admin-new-user-name" v-model="newUser.name" class="settings-input" autocomplete="off" data-testid="admin-new-user-name" required />
        </div>
        <div class="settings-field">
          <label class="settings-label" for="admin-new-user-email">{{ t('adminPanel.email') }}</label>
          <input id="admin-new-user-email" v-model="newUser.email" type="email" class="settings-input" autocomplete="off" data-testid="admin-new-user-email" required />
        </div>
        <div class="settings-field">
          <label class="settings-label" for="admin-new-user-password">{{ t('adminPanel.password') }}</label>
          <input id="admin-new-user-password" v-model="newUser.password" type="password" class="settings-input" autocomplete="new-password" data-testid="admin-new-user-password" required />
        </div>
        <label class="settings-check">
          <input v-model="newUser.is_admin" type="checkbox" data-testid="admin-new-user-admin" /> {{ t('adminPanel.isAdmin') }}
        </label>
        <div class="settings-actions">
          <button type="submit" class="btn-primary" :disabled="loading" data-testid="admin-new-user-submit">{{ t('adminPanel.createUser') }}</button>
        </div>
      </form>
    </section>
  </div>
</template>

<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useLeaveGuard } from '../../composables/useLeaveGuard'
import { adminResetPassword, api } from '../../services/api'
import { countPending, extractErrorMessage, formatDate, useAdminContext, type AdminUserRow } from './adminContext'
import { confirmAction } from '../../composables/confirm'

// Administration › Users, /admin/users (#482). The password reset is an
// inline password field in the user's row, not a browser prompt.
const { t } = useI18n()
const { pendingCount } = useAdminContext()
const error = ref('')
const notice = ref('')
const loading = ref(false)
const loaded = ref(false)
const users = ref<AdminUserRow[]>([])
const newUser = ref({ name: '', email: '', password: '', is_admin: false })
const resettingId = ref<number | null>(null)
const resetPasswordValue = ref('')
const resetInput = ref<HTMLInputElement[] | HTMLInputElement | null>(null)

// Self sign-up requests waiting for a decision (#390).
const pendingSignups = computed(() => users.value.filter(u => u.signup_status === 'pending'))
// LGPD: people who asked for their account to be deleted (Settings › Profile › Your data).
const deletionRequests = computed(() => users.value.filter(u => !!u.deletion_requested_at))
const accounts = computed(() => users.value.filter(u => u.signup_status !== 'pending'))

const creating = computed(() => !!(newUser.value.name || newUser.value.email || newUser.value.password))
useLeaveGuard(() => !loading.value && (creating.value || !!resetPasswordValue.value), () => t('settings.leaveUnsaved'))

async function fetchUsers() {
  try {
    const response = await api.get<{ data: AdminUserRow[] }>('/admin/users')
    users.value = response.data.data || []
    pendingCount.value = countPending(users.value)
  } catch (e) {
    error.value = extractErrorMessage(e, t('adminPanel.failedLoadUsers'))
  } finally {
    loaded.value = true
  }
}

async function run(action: () => Promise<unknown>, fallback: string): Promise<boolean> {
  loading.value = true
  error.value = ''
  notice.value = ''
  try {
    await action()
    return true
  } catch (e) {
    error.value = extractErrorMessage(e, fallback)
    return false
  } finally {
    loading.value = false
  }
}

async function decideSignup(u: AdminUserRow, decision: 'approve' | 'reject') {
  if (decision === 'reject' && !(await confirmAction(t('adminPanel.rejectConfirm', { name: u.name, email: u.email }), { danger: true }))) return
  if (await run(() => api.post(`/admin/users/${u.id}/${decision}`), t('adminPanel.failedUpdateUser'))) await fetchUsers()
}

// Account deletion (#390, LGPD): memberships, tokens and grants go; comments
// and history stay in the workspace without the person's name.
async function deleteUser(u: AdminUserRow) {
  if (!(await confirmAction(t('adminPanel.deleteUserConfirm', { name: u.name, email: u.email }), { confirmLabel: t('dialog.delete'), danger: true }))) return
  if (await run(() => api.delete(`/admin/users/${u.id}`), t('adminPanel.failedUpdateUser'))) await fetchUsers()
}

async function toggleDeactivate(u: AdminUserRow, deactivate: boolean) {
  const endpoint = deactivate ? `/admin/users/${u.id}/deactivate` : `/admin/users/${u.id}/reactivate`
  if (await run(() => api.post(endpoint), t('adminPanel.failedUpdateUser'))) await fetchUsers()
}

async function createUser() {
  if (await run(() => api.post('/admin/users', newUser.value), t('adminPanel.failedCreateUser'))) {
    newUser.value = { name: '', email: '', password: '', is_admin: false }
    await fetchUsers()
  }
}

async function startReset(u: AdminUserRow) {
  resettingId.value = u.id
  resetPasswordValue.value = ''
  await nextTick()
  const input = Array.isArray(resetInput.value) ? resetInput.value[0] : resetInput.value
  input?.focus()
}

function cancelReset() {
  resettingId.value = null
  resetPasswordValue.value = ''
}

async function submitReset(u: AdminUserRow) {
  const password = resetPasswordValue.value
  if (!password) return
  if (await run(() => adminResetPassword(u.id, password), t('adminPanel.failedResetPassword'))) {
    cancelReset()
    notice.value = t('adminPanel.resetPasswordDone', { email: u.email })
  }
}

onMounted(fetchUsers)
</script>

<style scoped src="../page-forms.css"></style>
<style scoped>
.reset-form {
  display: flex;
  flex-direction: column;
  align-items: stretch;
  gap: var(--space-2);
  text-align: left;
  min-width: min(18rem, 100%);
}
</style>
