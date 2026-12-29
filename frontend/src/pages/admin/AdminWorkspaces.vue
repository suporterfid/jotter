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
              <button class="btn-danger btn-small" :data-testid="`admin-delete-workspace-${ws.id}`" :disabled="loading" @click="openDelete(ws)">{{ t('adminPanel.deleteWorkspace') }}</button>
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

    <BaseDialog
      v-if="deleting"
      :title="t('adminPanel.deleteWorkspaceTitle', { name: deleting.ws.name })"
      size="medium"
      alert
      :dismissible="false"
      testid="admin-delete-workspace-dialog"
      @close="closeDelete"
    >
      <p v-if="deleting.error" class="settings-alert settings-alert-error" role="alert" data-testid="admin-delete-workspace-error">{{ deleting.error }}</p>
      <template v-if="deleting.plan">
        <p data-testid="admin-delete-workspace-summary">{{ t('adminPanel.deleteWorkspaceSummary', { notes: deleting.plan.notes }) }}</p>
        <template v-if="deleting.plan.store">
          <p class="settings-help" data-testid="admin-delete-workspace-store">{{ t('adminPanel.deleteWorkspaceStore', { name: deleting.plan.store.name, driver: deleting.plan.store.driver }) }}</p>
          <label class="settings-check">
            <input v-model="deleting.withStore" type="checkbox" data-testid="admin-delete-workspace-with-store" @change="loadPlan" />
            {{ t('adminPanel.deleteWorkspaceWithStore') }}
          </label>
          <p v-if="deleting.withStore && deleting.plan.store.reason" class="settings-help" data-testid="admin-delete-workspace-store-reason">{{ deleting.plan.store.reason }}</p>
        </template>
        <p v-if="deleting.plan.refused" class="settings-alert settings-alert-error" data-testid="admin-delete-workspace-refused">{{ deleting.plan.refused }}</p>
        <div v-else class="settings-field">
          <label class="settings-label" for="admin-delete-workspace-confirm">{{ t('adminPanel.deleteWorkspaceTypeSlug', { slug: deleting.ws.slug }) }}</label>
          <input id="admin-delete-workspace-confirm" v-model="deleting.confirm" class="settings-input" autocomplete="off" data-testid="admin-delete-workspace-confirm" />
        </div>
      </template>
      <template #actions>
        <button type="button" class="btn-secondary" data-testid="admin-delete-workspace-cancel" @click="closeDelete">{{ t('adminPanel.cancel') }}</button>
        <button
          type="button"
          class="btn-danger"
          data-testid="admin-delete-workspace-submit"
          :disabled="loading || !deleting.plan || !!deleting.plan.refused || deleting.confirm !== deleting.ws.slug"
          @click="confirmDelete"
        >{{ t('adminPanel.deleteWorkspace') }}</button>
      </template>
    </BaseDialog>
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
import BaseDialog from '../../components/BaseDialog.vue'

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

// Deleting a workspace (#564): the server plan says what goes and whether it is
// refused; the admin types the slug back. The files in the store are kept.
interface DeletionPlan {
  workspace: string
  notes: number
  store: { id: number; driver: string; name: string; deleted: boolean; reason: string | null } | null
  refused: string | null
}
const deleting = ref<{ ws: WorkspaceRow; plan: DeletionPlan | null; withStore: boolean; confirm: string; error: string } | null>(null)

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

function openDelete(ws: WorkspaceRow) {
  deleting.value = { ws, plan: null, withStore: true, confirm: '', error: '' }
  void loadPlan()
}

function closeDelete() {
  deleting.value = null
}

async function loadPlan() {
  const current = deleting.value
  if (!current) return
  current.error = ''
  try {
    const response = await api.get<{ data: DeletionPlan }>(`/admin/workspaces/${current.ws.id}/deletion`, { params: { with_store: current.withStore ? 1 : 0 } })
    if (deleting.value === current) current.plan = response.data.data
  } catch (e) {
    current.error = extractErrorMessage(e, t('adminPanel.failedDeleteWorkspace'))
  }
}

async function confirmDelete() {
  const current = deleting.value
  if (!current?.plan || current.confirm !== current.ws.slug) return
  loading.value = true
  current.error = ''
  try {
    await api.delete(`/admin/workspaces/${current.ws.id}`, { data: { confirm_slug: current.confirm, with_store: current.withStore && !!current.plan.store } })
    deleting.value = null
    await fetchWorkspaces()
    workspacesChanged()
  } catch (e) {
    current.error = extractErrorMessage(e, t('adminPanel.failedDeleteWorkspace'))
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
