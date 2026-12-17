<template>
  <div data-testid="admin-mcp-tab">
    <p v-if="error" class="settings-alert settings-alert-error" role="alert" data-testid="admin-error">{{ error }}</p>

    <section v-if="issuedToken" class="settings-section issued-token" data-testid="admin-mcp-issued" aria-labelledby="admin-mcp-issued-heading">
      <h2 id="admin-mcp-issued-heading" class="settings-section-title">{{ t('adminPanel.mcpIssuedTitle') }}</h2>
      <p class="settings-alert settings-alert-success">{{ t('adminPanel.mcpTokenOnce') }}</p>
      <code class="token-value" data-testid="admin-mcp-token-value">{{ issuedToken.token }}</code>
      <McpClientSnippets :token="issuedToken.token" :host="issuedToken.host" :server-name="issuedToken.serverName" />
      <div class="settings-actions">
        <button type="button" class="btn-secondary" data-testid="admin-mcp-issued-done" @click="issuedToken = null">{{ t('adminPanel.mcpTokenSaved') }}</button>
      </div>
    </section>

    <section class="settings-section" aria-labelledby="admin-mcp-list-heading">
      <h2 id="admin-mcp-list-heading" class="settings-section-title">{{ t('adminPanel.mcpTokensList') }}</h2>
      <p v-if="loaded && machineTokens.length === 0" class="data-empty">{{ t('adminPanel.noTokens') }}</p>
      <table v-else class="data-table" data-testid="admin-mcp-tokens-table">
        <thead>
          <tr>
            <th scope="col">{{ t('adminPanel.nameColumn') }}</th>
            <th scope="col">{{ t('adminPanel.mcpReachColumn') }}</th>
            <th scope="col">{{ t('adminPanel.mcpUsageColumn') }}</th>
            <th scope="col" class="data-actions"><span class="visually-hidden">{{ t('adminPanel.actionsColumn') }}</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="tk in machineTokens" :key="tk.id" :data-testid="`admin-mcp-token-${tk.id}`">
            <td :data-label="t('adminPanel.nameColumn')">
              <strong>{{ tk.name }}</strong> <em v-if="tk.revoked_at">{{ t('adminPanel.mcpRevokedTag') }}</em>
              <span class="data-meta">{{ tk.user_email }} · {{ tk.tenant_slug }}</span>
            </td>
            <td :data-label="t('adminPanel.mcpReachColumn')" :data-testid="`admin-mcp-token-scope-${tk.id}`">
              {{ (tk.scopes || []).join(' ') }}
              · {{ tk.workspace_ids === null ? t('adminPanel.mcpReachMemberships') : workspaceSlugs(tk.workspace_ids) }}
              <template v-if="tk.client_slug"> · {{ tk.client_slug }}</template>
            </td>
            <td :data-label="t('adminPanel.mcpUsageColumn')">
              <span class="data-meta">{{ t('adminPanel.mcpLastUsed') }}: {{ tk.last_used_at ? formatDate(tk.last_used_at) : t('adminPanel.mcpNever') }}</span>
              <span class="data-meta">{{ t('adminPanel.mcpExpires') }}: {{ tk.expires_at ? formatDate(tk.expires_at) : t('adminPanel.mcpNever') }}</span>
            </td>
            <td class="data-actions">
              <button v-if="!tk.revoked_at" class="btn-warning btn-small" :disabled="loading" :data-testid="`admin-mcp-revoke-${tk.id}`" @click="revokeMcpToken(tk)">{{ t('adminPanel.mcpRevoke') }}</button>
            </td>
          </tr>
        </tbody>
      </table>
    </section>

    <section class="settings-section" aria-labelledby="admin-mcp-create-heading">
      <h2 id="admin-mcp-create-heading" class="settings-section-title">{{ t('adminPanel.mcpCreateToken') }}</h2>
      <p class="settings-help">{{ t('adminPanel.mcpTokenHelp') }}</p>
      <form class="settings-form" data-testid="admin-mcp-form" @submit.prevent="createMcpToken">
        <div class="settings-field">
          <label class="settings-label" for="admin-mcp-tenant">{{ t('adminPanel.tenantLabel') }}</label>
          <select id="admin-mcp-tenant" v-model.number="newToken.tenant_id" class="settings-select" data-testid="admin-mcp-tenant" required>
            <option :value="null" disabled>{{ t('adminPanel.selectTenant') }}</option>
            <option v-for="tn in tenants" :key="tn.id" :value="tn.id">{{ tn.name }} ({{ tn.slug }})</option>
          </select>
        </div>
        <div class="settings-field">
          <label class="settings-label" for="admin-mcp-user">{{ t('adminPanel.mcpUserLabel') }}</label>
          <select id="admin-mcp-user" v-model.number="newToken.user_id" class="settings-select" data-testid="admin-mcp-user" required>
            <option :value="null" disabled>{{ t('adminPanel.mcpSelectUser') }}</option>
            <option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }} ({{ u.email }})</option>
          </select>
        </div>
        <div class="settings-field">
          <label class="settings-label" for="admin-mcp-name">{{ t('adminPanel.mcpTokenNameLabel') }}</label>
          <input id="admin-mcp-name" v-model="newToken.name" class="settings-input" :placeholder="t('adminPanel.mcpTokenName')" data-testid="admin-mcp-name" required />
        </div>

        <fieldset class="settings-fieldset" data-testid="admin-mcp-workspaces">
          <legend>{{ t('adminPanel.mcpWorkspaces') }}</legend>
          <p class="settings-help">{{ t('adminPanel.mcpWorkspacesHelp') }}</p>
          <label v-for="ws in tokenTenantWorkspaces" :key="ws.id" class="settings-check">
            <input v-model="newToken.workspace_ids" type="checkbox" :value="ws.id" :data-testid="`admin-mcp-ws-${ws.id}`" />
            {{ ws.name }} ({{ ws.slug }})
          </label>
        </fieldset>

        <fieldset class="settings-fieldset" data-testid="admin-mcp-scopes">
          <legend>{{ t('adminPanel.mcpScopes') }}</legend>
          <label v-for="scope in TOKEN_SCOPES" :key="scope" class="settings-check">
            <input v-model="newToken.scopes" type="checkbox" :value="scope" :data-testid="`admin-mcp-scope-${scope}`" />
            <span><code>{{ scope }}</code> — {{ t(`adminPanel.mcpScopeHelp.${scope.replace(':', '_')}`) }}</span>
          </label>
        </fieldset>

        <fieldset v-if="newToken.scopes.includes('mcp:write')" class="settings-fieldset" data-testid="admin-mcp-write-paths">
          <legend>{{ t('adminPanel.mcpWritePaths') }}</legend>
          <p class="settings-help">{{ t('adminPanel.mcpWritePathsHelp') }}</p>
          <div v-for="(path, index) in newToken.write_paths" :key="index" class="write-path">
            <input v-model="path.glob" class="settings-input" :data-testid="`admin-mcp-glob-${index}`" :aria-label="t('adminPanel.mcpWritePathGlob')" />
            <label v-for="op in WRITE_OPS" :key="op" class="settings-check">
              <input v-model="path.ops" type="checkbox" :value="op" /> {{ op }}
            </label>
            <button type="button" class="btn-warning btn-small" @click="newToken.write_paths.splice(index, 1)">{{ t('adminPanel.mcpRemove') }}</button>
          </div>
          <div class="settings-actions">
            <button type="button" class="btn-secondary btn-small" @click="newToken.write_paths.push({ glob: '', ops: ['create'] })">{{ t('adminPanel.mcpAddWritePath') }}</button>
          </div>
          <div class="settings-field">
            <label class="settings-label" for="admin-mcp-client">{{ t('adminPanel.mcpClientSlugLabel') }}</label>
            <input id="admin-mcp-client" v-model="newToken.client_slug" class="settings-input" :placeholder="t('adminPanel.mcpClientSlug')" data-testid="admin-mcp-client" />
          </div>
        </fieldset>

        <div class="settings-field">
          <label class="settings-label" for="admin-mcp-expires">{{ t('adminPanel.mcpExpires') }}</label>
          <select id="admin-mcp-expires" v-model="newToken.expires" class="settings-select" data-testid="admin-mcp-expires">
            <option v-for="option in EXPIRY_OPTIONS" :key="option" :value="option">{{ t(`adminPanel.mcpExpiry.${option}`) }}</option>
          </select>
        </div>

        <div class="settings-actions">
          <button type="submit" class="btn-primary" data-testid="admin-mcp-submit" :disabled="loading">{{ t('adminPanel.mcpCreateTokenSubmit') }}</button>
        </div>
      </form>
    </section>
  </div>
</template>

<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import McpClientSnippets from '../../components/McpClientSnippets.vue'
import { useLeaveGuard } from '../../composables/useLeaveGuard'
import { api, getTenants } from '../../services/api'
import type { Tenant } from '../../services/types'
import { extractErrorMessage, formatDate, type AdminUserRow } from './adminContext'
import { confirmAction } from '../../composables/confirm'

// Administration › MCP tokens, /admin/mcp-tokens (#482). A freshly issued
// token is shown once: leaving the page while it is on screen asks first.
interface MachineTokenRow {
  id: number
  name: string
  tenant_slug: string | null
  user_email: string | null
  scopes?: string[]
  workspace_ids?: number[] | null
  client_slug?: string | null
  created_at: string | null
  expires_at?: string | null
  last_used_at?: string | null
  revoked_at: string | null
}
interface WritePathDraft { glob: string; ops: string[] }
interface TokenDraft {
  tenant_id: number | null
  user_id: number | null
  name: string
  workspace_ids: number[]
  scopes: string[]
  write_paths: WritePathDraft[]
  client_slug: string
  expires: string
}

const TOKEN_SCOPES = ['mcp:read', 'mcp:write', 'api:read', 'api:write'] as const
const WRITE_OPS = ['create', 'append', 'update'] as const
const EXPIRY_OPTIONS = ['never', '30d', '90d', '180d', '1y'] as const

function emptyTokenDraft(tenantId: number | null = null, userId: number | null = null): TokenDraft {
  return { tenant_id: tenantId, user_id: userId, name: '', workspace_ids: [], scopes: ['mcp:read'], write_paths: [], client_slug: '', expires: 'never' }
}

const { t } = useI18n()
const error = ref('')
const loading = ref(false)
const loaded = ref(false)
const tenants = ref<Tenant[]>([])
const users = ref<AdminUserRow[]>([])
const workspaces = ref<Array<{ id: number; tenant_id: number; name: string; slug: string }>>([])
const machineTokens = ref<MachineTokenRow[]>([])
const newToken = ref<TokenDraft>(emptyTokenDraft())
const issuedToken = ref<{ token: string; host: string; serverName: string } | null>(null)

useLeaveGuard(() => issuedToken.value !== null, () => t('adminPanel.leaveIssuedToken'))

const tokenTenantWorkspaces = computed(() => workspaces.value.filter(ws => ws.tenant_id === newToken.value.tenant_id))

// Turning on mcp:write pre-fills the brain defaults: a per-client inbox and an
// append-only daily journal (docs/superpowers/plans/2026-11-03-jotter-brain-multiagent.md).
watch(
  () => newToken.value.scopes.includes('mcp:write'),
  (canWrite) => {
    if (canWrite && newToken.value.write_paths.length === 0) {
      newToken.value.write_paths = [
        { glob: 'inbox/{client}/**', ops: ['create', 'append', 'update'] },
        { glob: 'diario/**', ops: ['append'] },
      ]
    }
    if (!canWrite) newToken.value.write_paths = []
  },
)

function workspaceSlugs(ids: number[] | null | undefined): string {
  return (ids || []).map(id => workspaces.value.find(ws => ws.id === id)?.slug ?? `#${id}`).join(', ')
}

async function fetchMachineTokens() {
  try {
    const response = await api.get<{ data: MachineTokenRow[] }>('/admin/machine-tokens')
    machineTokens.value = response.data.data
  } catch (e) {
    error.value = extractErrorMessage(e, t('adminPanel.requestFailed'))
  } finally {
    loaded.value = true
  }
}

async function fetchReferenceData() {
  const [tenantList, userList, workspaceList] = await Promise.allSettled([
    getTenants(),
    api.get<{ data: AdminUserRow[] }>('/admin/users'),
    api.get<{ data: Array<{ id: number; tenant_id: number; name: string; slug: string }> }>('/workspaces'),
  ])
  if (tenantList.status === 'fulfilled') tenants.value = tenantList.value
  if (userList.status === 'fulfilled') users.value = (userList.value.data.data || []).filter(u => u.signup_status !== 'pending')
  if (workspaceList.status === 'fulfilled') workspaces.value = workspaceList.value.data.data || []
  const failed = [tenantList, userList, workspaceList].find(result => result.status === 'rejected')
  if (failed && failed.status === 'rejected') error.value = extractErrorMessage(failed.reason, t('adminPanel.requestFailed'))
}

async function createMcpToken() {
  if (!newToken.value.tenant_id || !newToken.value.user_id) return
  loading.value = true
  error.value = ''
  try {
    const draft = newToken.value
    const payload = {
      tenant_id: draft.tenant_id,
      user_id: draft.user_id,
      name: draft.name,
      scopes: draft.scopes,
      workspace_ids: draft.workspace_ids.length > 0 ? draft.workspace_ids : null,
      write_paths: draft.scopes.includes('mcp:write') ? draft.write_paths : [],
      client_slug: draft.client_slug.trim() || null,
      expires: draft.expires,
    }
    const response = await api.post<{ data: { token: string; mcp_url: string; tenant_slug: string | null } }>('/admin/machine-tokens', payload)
    const data = response.data.data
    const host = data.mcp_url ? data.mcp_url.replace(/\/api\/mcp$/, '') : ''
    issuedToken.value = { token: data.token, host, serverName: data.tenant_slug ? `jotter-${data.tenant_slug}` : 'jotter' }
    newToken.value = emptyTokenDraft(draft.tenant_id, draft.user_id)
    await fetchMachineTokens()
    // The token is above the list: bring it into view.
    await nextTick()
    document.querySelector('[data-testid="admin-mcp-issued"]')?.scrollIntoView?.({ block: 'start' })
  } catch (e) {
    error.value = extractErrorMessage(e, t('adminPanel.requestFailed'))
  } finally {
    loading.value = false
  }
}

async function revokeMcpToken(token: MachineTokenRow) {
  if (!(await confirmAction(t('adminPanel.mcpRevokeConfirm', { name: token.name }), { confirmLabel: t('dialog.revoke'), danger: true }))) return
  loading.value = true
  error.value = ''
  try {
    await api.delete(`/admin/machine-tokens/${token.id}`)
    await fetchMachineTokens()
  } catch (e) {
    error.value = extractErrorMessage(e, t('adminPanel.requestFailed'))
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  void fetchMachineTokens()
  void fetchReferenceData()
})
</script>

<style scoped src="../page-forms.css"></style>
<style scoped>
.token-value {
  display: block;
  padding: var(--space-2) var(--space-3);
  border: var(--border-width-default) solid var(--color-border-default);
  border-radius: var(--radius-md);
  background: var(--color-bg-surface);
  font-family: var(--font-code);
  overflow-wrap: anywhere;
  user-select: all;
}

.write-path {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-2);
}

.write-path .settings-input {
  flex: 1 1 12rem;
  width: auto;
}
</style>
