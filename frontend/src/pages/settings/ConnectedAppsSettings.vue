<template>
  <section class="settings-section" data-testid="settings-connected-apps" aria-labelledby="connected-apps-heading">
    <h2 id="connected-apps-heading" class="settings-section-title">{{ t('connectedApps.heading') }}</h2>
    <p class="settings-help">{{ t('connectedApps.help') }}</p>

    <p v-if="error" class="settings-alert settings-alert-error" role="alert">{{ error }}</p>
    <p v-if="loading && grants.length === 0" class="settings-help" role="status">{{ t('connectedApps.loading') }}</p>
    <p v-else-if="grants.length === 0" class="settings-help" data-testid="connected-apps-empty">{{ t('connectedApps.empty') }}</p>

    <ul v-if="grants.length > 0" class="grant-list">
      <li v-for="grant in grants" :key="grant.id" class="grant-item" :data-testid="`connected-app-${grant.id}`">
        <div class="grant-text">
          <strong>{{ grant.client_name || t('connectedApps.unnamed') }}</strong>
          <span class="grant-meta">{{ grant.redirect_hosts.join(', ') }}</span>
          <span class="grant-meta">
            {{ grant.workspaces.join(', ') }} · {{ grant.scopes.join(' ') }}
            · {{ t('connectedApps.lastUsed') }}: {{ grant.last_used_at ? formatDate(grant.last_used_at) : t('connectedApps.never') }}
            · {{ t('connectedApps.expires') }}: {{ grant.expires_at ? formatDate(grant.expires_at) : t('connectedApps.never') }}
          </span>
        </div>
        <button type="button" class="btn-danger" :disabled="loading" :data-testid="`connected-app-revoke-${grant.id}`" @click="revoke(grant)">
          {{ t('connectedApps.revoke') }}
        </button>
      </li>
    </ul>
  </section>
</template>

<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api } from '../../services/api'
import { confirmAction } from '../../composables/confirm'

// OAuth apps the person connected (#428), /settings/connected-apps (#481).
interface ConnectedApp {
  id: number
  client_name: string | null
  redirect_hosts: string[]
  workspaces: string[]
  scopes: string[]
  last_used_at: string | null
  expires_at: string | null
}

const { t } = useI18n()
const grants = ref<ConnectedApp[]>([])
const loading = ref(false)
const error = ref('')

function formatDate(iso: string): string {
  return new Date(iso).toLocaleString()
}

async function load() {
  loading.value = true
  error.value = ''
  try {
    const response = await api.get<{ data: ConnectedApp[] }>('/user/oauth-grants')
    grants.value = response.data.data
  } catch {
    error.value = t('connectedApps.failed')
  } finally {
    loading.value = false
  }
}

async function revoke(grant: ConnectedApp) {
  if (!(await confirmAction(t('connectedApps.revokeConfirm', { name: grant.client_name || t('connectedApps.unnamed') }), { confirmLabel: t('dialog.revoke'), danger: true }))) return
  loading.value = true
  try {
    await api.delete(`/user/oauth-grants/${grant.id}`)
    grants.value = grants.value.filter((item) => item.id !== grant.id)
  } catch {
    error.value = t('connectedApps.failed')
  } finally {
    loading.value = false
  }
}

onMounted(load)
</script>

<style scoped src="../page-forms.css"></style>
<style scoped>
.grant-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
}

.grant-item {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: flex-start;
  gap: var(--space-3);
  padding: var(--space-3);
  border: var(--border-width-default) solid var(--color-border-default);
  border-radius: var(--radius-md);
}

.grant-text {
  display: flex;
  flex-direction: column;
  gap: var(--space-1);
  min-width: 0;
  flex: 1 1 16rem;
  overflow-wrap: anywhere;
}

.grant-meta {
  color: var(--color-text-secondary);
  font-size: var(--text-caption);
}
</style>
