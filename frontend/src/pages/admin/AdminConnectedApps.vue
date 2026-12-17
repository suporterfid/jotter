<template>
  <div data-testid="admin-apps-tab">
    <p v-if="error" class="settings-alert settings-alert-error" role="alert" data-testid="admin-error">{{ error }}</p>
    <section class="settings-section" aria-labelledby="admin-apps-heading">
      <h2 id="admin-apps-heading" class="settings-section-title">{{ t('adminPanel.connectedApps') }}</h2>
      <p class="settings-help">{{ t('adminPanel.connectedAppsHelp') }}</p>
      <p v-if="grantsLoading && oauthGrants.length === 0" class="settings-help" role="status">{{ t('connectedApps.loading') }}</p>
      <p v-else-if="oauthGrants.length === 0" class="data-empty" data-testid="admin-apps-empty">{{ t('connectedApps.empty') }}</p>
      <table v-else class="data-table" data-testid="admin-apps-table">
        <thead>
          <tr>
            <th scope="col">{{ t('adminPanel.appColumn') }}</th>
            <th scope="col">{{ t('adminPanel.mcpReachColumn') }}</th>
            <th scope="col">{{ t('adminPanel.mcpUsageColumn') }}</th>
            <th scope="col" class="data-actions"><span class="visually-hidden">{{ t('adminPanel.actionsColumn') }}</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="grant in oauthGrants" :key="grant.id" :data-testid="`admin-app-${grant.id}`">
            <td :data-label="t('adminPanel.appColumn')">
              <strong>{{ grant.client_name || t('connectedApps.unnamed') }}</strong>
              <span class="data-meta">{{ grant.user_email || t('adminPanel.connectedAppsUnknownUser') }}</span>
            </td>
            <td :data-label="t('adminPanel.mcpReachColumn')" :data-testid="`admin-app-detail-${grant.id}`">
              {{ grant.redirect_hosts.join(', ') }}
              · {{ grant.workspaces.join(', ') }} · {{ grant.scopes.join(' ') }}
              <template v-if="grant.client_slug"> · {{ grant.client_slug }}</template>
            </td>
            <td :data-label="t('adminPanel.mcpUsageColumn')">
              <span class="data-meta">{{ t('connectedApps.lastUsed') }}: {{ grant.last_used_at ? formatDate(grant.last_used_at) : t('connectedApps.never') }}</span>
              <span class="data-meta">{{ t('connectedApps.expires') }}: {{ grant.expires_at ? formatDate(grant.expires_at) : t('connectedApps.never') }}</span>
            </td>
            <td class="data-actions">
              <button class="btn-warning btn-small" :disabled="loading" :data-testid="`admin-app-revoke-${grant.id}`" @click="revokeOAuthGrant(grant)">
                {{ t('connectedApps.revoke') }}
              </button>
            </td>
          </tr>
        </tbody>
      </table>
    </section>
  </div>
</template>

<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api } from '../../services/api'
import { extractErrorMessage, formatDate } from './adminContext'
import { confirmAction } from '../../composables/confirm'

// Administration › Connected apps, /admin/connected-apps (#482): every
// person's OAuth connections (Claude web, ChatGPT…). Each person also sees
// their own under Settings › Connected apps.
interface OAuthGrantRow {
  id: number
  client_name: string | null
  redirect_hosts: string[]
  user_email: string | null
  workspaces: string[]
  scopes: string[]
  client_slug: string | null
  expires_at: string | null
  last_used_at: string | null
}

const { t } = useI18n()
const error = ref('')
const loading = ref(false)
const oauthGrants = ref<OAuthGrantRow[]>([])
const grantsLoading = ref(false)

async function fetchOAuthGrants() {
  grantsLoading.value = true
  try {
    const response = await api.get<{ data: OAuthGrantRow[] }>('/admin/oauth-grants')
    oauthGrants.value = response.data.data
  } catch (e) {
    error.value = extractErrorMessage(e, t('connectedApps.failed'))
  } finally {
    grantsLoading.value = false
  }
}

async function revokeOAuthGrant(grant: OAuthGrantRow) {
  const name = grant.client_name || t('connectedApps.unnamed')
  if (!(await confirmAction(t('adminPanel.connectedAppsRevokeConfirm', { name, email: grant.user_email ?? '?' }), { confirmLabel: t('dialog.revoke'), danger: true }))) return
  loading.value = true
  try {
    await api.delete(`/admin/oauth-grants/${grant.id}`)
    await fetchOAuthGrants()
  } catch (e) {
    error.value = extractErrorMessage(e, t('connectedApps.failed'))
  } finally {
    loading.value = false
  }
}

onMounted(fetchOAuthGrants)
</script>

<style scoped src="../page-forms.css"></style>
