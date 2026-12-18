<template>
  <section v-if="apps.length" class="oauth-apps" data-testid="oauth-apps-panel">
    <h4>{{ t('vaultStores.oauthApps.title') }}</h4>
    <p class="admin-note">{{ t('vaultStores.oauthApps.help') }}</p>
    <div v-if="error" class="admin-error-banner" role="alert">{{ error }}</div>
    <p v-if="notice" class="admin-note" role="status" data-testid="oauth-apps-notice">{{ notice }}</p>
    <div v-for="app in apps" :key="app.provider" class="oauth-app" :data-testid="`oauth-app-${app.provider}`">
      <p class="admin-note">
        <strong>{{ app.label }}</strong>
        · <span :data-testid="`oauth-app-source-${app.provider}`">{{ t(`vaultStores.oauthApps.source.${app.source ?? 'none'}`) }}</span>
        <template v-if="app.client_id"> · <code>{{ app.client_id }}</code></template>
      </p>
      <dl class="oauth-app-urls">
        <dt>{{ t('vaultStores.oauthApps.redirectUri') }}</dt>
        <dd><code :data-testid="`oauth-app-redirect-${app.provider}`">{{ app.redirect_uri }}</code></dd>
        <dt>{{ t('vaultStores.oauthApps.webhookUrl') }}</dt>
        <dd><code>{{ app.webhook_url }}</code></dd>
      </dl>
      <p v-if="app.provider === 'dropbox'" class="admin-note">{{ t('vaultStores.oauthApps.dropboxHint') }}</p>
      <form v-if="app.source !== 'env'" class="admin-form" :data-testid="`oauth-app-form-${app.provider}`" @submit.prevent="save(app)">
        <label class="store-field">
          <span>{{ t('vaultStores.oauthApps.clientId') }}</span>
          <input v-model.trim="forms[app.provider].client_id" autocomplete="off" required :data-testid="`oauth-app-client-id-${app.provider}`" />
        </label>
        <label class="store-field">
          <span>{{ t('vaultStores.oauthApps.clientSecret') }}</span>
          <input v-model="forms[app.provider].client_secret" type="password" autocomplete="new-password" required :data-testid="`oauth-app-client-secret-${app.provider}`" />
        </label>
        <p class="admin-note">{{ t('vaultStores.credentialsWriteOnly') }}</p>
        <div class="store-actions">
          <button type="submit" class="primary-btn" :disabled="loading" :data-testid="`oauth-app-save-${app.provider}`">{{ t('vaultStores.oauthApps.save') }}</button>
          <button v-if="app.source === 'database'" type="button" class="warning-btn" :disabled="loading" :data-testid="`oauth-app-forget-${app.provider}`" @click="forget(app)">
            {{ t('vaultStores.oauthApps.forget') }}
          </button>
        </div>
      </form>
    </div>
  </section>
</template>

<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api } from '../services/api'
import { confirmAction } from '../composables/confirm'

// Administration → Storage, instance administrators only (#526, decision O1):
// the operator's OAuth app per provider. Secrets are write-only; .env wins.
interface OAuthAppRow {
  provider: string
  label: string
  source: 'env' | 'database' | null
  client_id: string | null
  webhook_secret_set: boolean
  registered_at: string | null
  redirect_uri: string
  webhook_url: string
}

const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const apps = ref<OAuthAppRow[]>([])
const forms = reactive<Record<string, { client_id: string; client_secret: string }>>({})
const loading = ref(false)
const error = ref('')
const notice = ref('')

function message(e: unknown): string {
  const response = (e as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } }).response
  const firstError = response?.data?.errors ? Object.values(response.data.errors)[0]?.[0] : undefined
  return firstError || response?.data?.message || t('adminPanel.requestFailed')
}

async function fetchApps() {
  try {
    const response = await api.get<{ data: OAuthAppRow[] }>('/admin/oauth-vault-apps')
    apps.value = Array.isArray(response.data.data) ? response.data.data : []
    for (const app of apps.value) {
      forms[app.provider] ??= { client_id: app.client_id ?? '', client_secret: '' }
    }
  } catch {
    // Not an instance administrator, or no OAuth driver on: nothing to show.
    apps.value = []
  }
}

async function save(app: OAuthAppRow) {
  loading.value = true
  error.value = ''
  notice.value = ''
  try {
    await api.put(`/admin/oauth-vault-apps/${app.provider}`, forms[app.provider])
    forms[app.provider].client_secret = ''
    notice.value = t('vaultStores.oauthApps.saved')
    await fetchApps()
    emit('changed')
  } catch (e: unknown) {
    error.value = message(e)
  } finally {
    loading.value = false
  }
}

async function forget(app: OAuthAppRow) {
  if (!(await confirmAction(t('vaultStores.oauthApps.forgetConfirm', { provider: app.label }), { danger: true }))) return
  loading.value = true
  error.value = ''
  notice.value = ''
  try {
    await api.delete(`/admin/oauth-vault-apps/${app.provider}`)
    await fetchApps()
    emit('changed')
  } catch (e: unknown) {
    error.value = message(e)
  } finally {
    loading.value = false
  }
}

onMounted(fetchApps)
</script>

<style scoped>
.oauth-apps {
  border: 1px solid var(--color-border);
  border-radius: var(--radius-sm);
  padding: var(--space-3);
  margin: var(--space-3) 0;
}
.oauth-apps h4 {
  margin: 0 0 var(--space-2);
}
.oauth-app + .oauth-app {
  border-top: 1px solid var(--color-border);
  margin-top: var(--space-3);
  padding-top: var(--space-3);
}
.oauth-app-urls {
  display: grid;
  grid-template-columns: max-content 1fr;
  gap: var(--space-1) var(--space-2);
  margin: 0 0 var(--space-2);
  font-size: var(--font-size-sm, 0.875rem);
}
.oauth-app-urls dd {
  margin: 0;
  overflow-wrap: anywhere;
}
.store-field {
  display: flex;
  flex-direction: column;
  gap: var(--space-1);
  font-size: 0.875rem;
}
.store-field > span {
  color: var(--color-text-muted);
}
.store-actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
  margin-top: var(--space-1);
}
.oauth-apps input {
  background: var(--color-canvas);
  border: 1px solid var(--color-border);
  color: var(--color-text);
}
</style>
