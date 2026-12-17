<template>
  <div data-testid="admin-workspaces">
    <p v-if="error" class="settings-alert settings-alert-error" role="alert" data-testid="admin-error">{{ error }}</p>

    <section class="settings-section" aria-labelledby="admin-ws-list-heading">
      <h2 id="admin-ws-list-heading" class="settings-section-title">{{ t('adminPanel.workspacesList') }}</h2>
      <p v-if="loaded && workspaces.length === 0" class="data-empty">{{ t('adminPanel.noWorkspaces') }}</p>
      <ul class="ws-list">
        <li v-for="ws in workspaces" :key="ws.id" class="ws-item" :data-testid="`admin-ws-${ws.id}`">
          <form v-if="editingWsId === ws.id" class="settings-form" @submit.prevent="saveEditWorkspace(ws.id)">
            <div class="settings-field">
              <label class="settings-label" :for="`admin-edit-ws-name-${ws.id}`">{{ t('adminPanel.workspaceName') }}</label>
              <input :id="`admin-edit-ws-name-${ws.id}`" v-model="wsEditDraft.name" class="settings-input" data-testid="admin-edit-workspace-name" required />
            </div>
            <div class="settings-field">
              <label class="settings-label" :for="`admin-edit-ws-slug-${ws.id}`">{{ t('adminPanel.slugLabel') }}</label>
              <input :id="`admin-edit-ws-slug-${ws.id}`" v-model="wsEditDraft.slug" class="settings-input" data-testid="admin-edit-workspace-slug" required />
            </div>
            <div class="settings-field">
              <label class="settings-label" :for="`admin-edit-ws-quota-${ws.id}`">{{ t('adminPanel.storageQuota') }}</label>
              <input :id="`admin-edit-ws-quota-${ws.id}`" v-model="wsEditDraft.storage_quota_mb" class="settings-input" type="number" min="0" step="1" data-testid="admin-edit-workspace-quota" />
              <p class="settings-help">{{ t('adminPanel.storageQuotaHelp') }}</p>
              <p class="settings-help">{{ t('adminPanel.vaultPathNote') }}</p>
            </div>
            <div class="settings-actions">
              <button class="btn-secondary" data-testid="admin-edit-workspace-cancel" type="button" @click="editingWsId = null">{{ t('adminPanel.cancel') }}</button>
              <button class="btn-primary" data-testid="admin-edit-workspace-save" type="submit" :disabled="loading">{{ t('adminPanel.save') }}</button>
            </div>
          </form>
          <template v-else>
            <div class="ws-text">
              <strong>{{ ws.name }}</strong> <span class="data-meta-inline">({{ ws.slug }})</span>
              <span v-if="ws.storage" class="data-meta" :data-testid="`admin-ws-storage-${ws.id}`">
                {{ t('adminPanel.storageUsed') }}: {{ formatBytes(ws.storage.used_bytes) }} /
                {{ ws.storage.limit_bytes === null ? t('adminPanel.storageUnlimited') : formatBytes(ws.storage.limit_bytes) }}
                <template v-if="ws.storage.percent !== null"> ({{ Math.round(ws.storage.percent) }}%)</template>
              </span>
            </div>
            <div class="data-actions-group">
              <button class="btn-secondary btn-small" data-testid="admin-edit-workspace-btn" @click="startEditWorkspace(ws)">{{ t('adminPanel.edit') }}</button>
              <button class="btn-danger btn-small" :data-testid="`admin-archive-workspace-${ws.id}`" :disabled="loading" @click="archiveWorkspace(ws.id)">{{ t('adminPanel.archive') }}</button>
            </div>
          </template>
        </li>
      </ul>
    </section>

    <section class="settings-section" aria-labelledby="admin-ws-create-heading">
      <h2 id="admin-ws-create-heading" class="settings-section-title">{{ t('adminPanel.createWorkspace') }}</h2>
      <form class="settings-form" data-testid="admin-new-workspace-form" @submit.prevent="createWorkspace">
        <div class="settings-field">
          <label class="settings-label" for="admin-new-ws-tenant">{{ t('adminPanel.tenantLabel') }}</label>
          <select id="admin-new-ws-tenant" v-model.number="newWs.tenant_id" class="settings-select" data-testid="admin-new-workspace-tenant" required>
            <option :value="null" disabled>{{ t('adminPanel.selectTenant') }}</option>
            <option v-for="tenant in tenants" :key="tenant.id" :value="tenant.id">{{ tenant.name }}</option>
          </select>
        </div>
        <div class="settings-field">
          <label class="settings-label" for="admin-new-ws-name">{{ t('adminPanel.workspaceName') }}</label>
          <input id="admin-new-ws-name" v-model="newWs.name" class="settings-input" data-testid="admin-new-workspace-name" required />
        </div>
        <div class="settings-field">
          <label class="settings-label" for="admin-new-ws-slug">{{ t('adminPanel.slugLabel') }}</label>
          <input id="admin-new-ws-slug" v-model="newWs.slug" class="settings-input" :placeholder="t('adminPanel.slugPlaceholder')" data-testid="admin-new-workspace-slug" required />
        </div>
        <div class="settings-field">
          <label class="settings-label" for="admin-new-ws-vault">{{ t('adminPanel.vaultPath') }}</label>
          <input id="admin-new-ws-vault" v-model="newWs.vault_path" class="settings-input" data-testid="admin-new-workspace-vault-path" required />
        </div>
        <div class="settings-actions">
          <button type="submit" class="btn-primary" data-testid="admin-new-workspace-submit" :disabled="loading">{{ t('adminPanel.createWorkspaceSubmit') }}</button>
        </div>
      </form>
    </section>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useLeaveGuard } from '../../composables/useLeaveGuard'
import { api, getTenants } from '../../services/api'
import { formatBytes } from '../../services/formatBytes'
import type { Tenant } from '../../services/types'
import { extractErrorMessage, useAdminContext } from './adminContext'
import { confirmAction } from '../../composables/confirm'

// Administration › Workspaces, /admin/workspaces (#482).
interface WorkspaceRow {
  id: number
  tenant_id: number
  name: string
  slug: string
  storage?: { used_bytes: number; limit_bytes: number | null; percent: number | null; quota_mb?: number | null } | null
}

const { t } = useI18n()
const { workspacesChanged } = useAdminContext()
const error = ref('')
const loading = ref(false)
const loaded = ref(false)
const tenants = ref<Tenant[]>([])
const workspaces = ref<WorkspaceRow[]>([])
const newWs = ref<{ tenant_id: number | null; name: string; slug: string; vault_path: string }>({ tenant_id: null, name: '', slug: '', vault_path: '' })
const editingWsId = ref<number | null>(null)
const wsEditDraft = ref<{ name: string; slug: string; storage_quota_mb: number | string | null }>({ name: '', slug: '', storage_quota_mb: null })

const creating = computed(() => !!(newWs.value.name || newWs.value.slug || newWs.value.vault_path))
useLeaveGuard(() => !loading.value && (creating.value || editingWsId.value !== null), () => t('settings.leaveUnsaved'))

async function fetchTenants() {
  try {
    tenants.value = await getTenants()
    if (tenants.value.length === 1) newWs.value.tenant_id = tenants.value[0].id
  } catch (e) {
    error.value = extractErrorMessage(e, t('adminPanel.failedLoadTenants'))
  }
}

async function fetchWorkspaces() {
  try {
    const response = await api.get<{ data: WorkspaceRow[] }>('/workspaces')
    workspaces.value = response.data.data || []
  } catch (e) {
    error.value = extractErrorMessage(e, t('adminPanel.failedLoadWorkspaces'))
  } finally {
    loaded.value = true
  }
}

async function createWorkspace() {
  error.value = ''
  if (!newWs.value.tenant_id) {
    error.value = t('adminPanel.selectTenantError')
    return
  }
  loading.value = true
  try {
    await api.post('/admin/workspaces', newWs.value)
    newWs.value = { tenant_id: newWs.value.tenant_id, name: '', slug: '', vault_path: '' }
    await fetchWorkspaces()
    workspacesChanged()
  } catch (e) {
    error.value = extractErrorMessage(e, t('adminPanel.workspaceCreationFailed'))
  } finally {
    loading.value = false
  }
}

function startEditWorkspace(ws: WorkspaceRow) {
  editingWsId.value = ws.id
  wsEditDraft.value = { name: ws.name, slug: ws.slug, storage_quota_mb: ws.storage?.quota_mb ?? null }
}

async function saveEditWorkspace(id: number) {
  error.value = ''
  loading.value = true
  try {
    const quota = wsEditDraft.value.storage_quota_mb
    await api.put(`/admin/workspaces/${id}`, {
      name: wsEditDraft.value.name,
      slug: wsEditDraft.value.slug,
      // Empty field = instance default (null); 0 = unlimited.
      storage_quota_mb: quota === '' || quota === null ? null : Number(quota),
    })
    editingWsId.value = null
    await fetchWorkspaces()
    workspacesChanged()
  } catch (e) {
    error.value = extractErrorMessage(e, t('adminPanel.failedUpdateWorkspace'))
  } finally {
    loading.value = false
  }
}

async function archiveWorkspace(id: number) {
  if (!(await confirmAction(t('adminPanel.confirmArchive'), { danger: true }))) return
  loading.value = true
  try {
    await api.post(`/admin/workspaces/${id}/archive`)
    await fetchWorkspaces()
    workspacesChanged()
  } catch (e) {
    error.value = extractErrorMessage(e, t('adminPanel.failedArchiveWorkspace'))
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  void fetchTenants()
  void fetchWorkspaces()
})
</script>

<style scoped src="../page-forms.css"></style>
<style scoped>
.ws-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.ws-item {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-2) var(--space-4);
  padding: var(--space-3);
  border: var(--border-width-default) solid var(--color-border-default);
  border-radius: var(--radius-md);
}

.ws-item > form {
  flex: 1 1 100%;
}

.ws-text {
  min-width: 0;
  overflow-wrap: anywhere;
}

.data-meta-inline {
  color: var(--color-text-secondary);
}
</style>
