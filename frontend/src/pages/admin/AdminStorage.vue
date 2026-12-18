<template>
  <div data-testid="admin-storage">
    <p v-if="!storageConfigLoaded" class="settings-help" role="status">{{ t('connectedApps.loading') }}</p>
    <VaultStoresPanel
      v-else-if="storageConfig.enabled && loaded"
      :tenants="tenants"
      :workspaces="workspaces"
      :drivers="storageConfig.drivers"
      :oauth-providers="storageConfig.oauth ?? []"
      @workspaces-changed="onWorkspacesChanged"
      @oauth-apps-changed="reloadStorageConfig?.()"
    />
    <p v-if="error" class="settings-alert settings-alert-error" role="alert" data-testid="admin-error">{{ error }}</p>
  </div>
</template>

<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import VaultStoresPanel from '../../components/VaultStoresPanel.vue'
import { api, getTenants } from '../../services/api'
import type { Tenant } from '../../services/types'
import { extractErrorMessage, useAdminContext } from './adminContext'

// Administration › Storage, /admin/storage (#482). The GitHub install return
// (`/?storage=github…`) is redirected here by the router, query kept.
// Leaving the page unmounts VaultStoresPanel, which stops its move polling.
const { t } = useI18n()
const { storageConfig, storageConfigLoaded, workspacesChanged, reloadStorageConfig } = useAdminContext()
const tenants = ref<Tenant[]>([])
const workspaces = ref<Array<{ id: number; name: string; tenant_id: number }>>([])
const loaded = ref(false)
const error = ref('')

async function fetchWorkspaces() {
  const response = await api.get<{ data: Array<{ id: number; name: string; tenant_id: number }> }>('/workspaces')
  workspaces.value = response.data.data || []
}

async function onWorkspacesChanged() {
  try {
    await fetchWorkspaces()
  } catch (e) {
    error.value = extractErrorMessage(e, t('adminPanel.failedLoadWorkspaces'))
  }
  workspacesChanged()
}

onMounted(async () => {
  try {
    const [tenantList] = await Promise.all([getTenants(), fetchWorkspaces()])
    tenants.value = tenantList
  } catch (e) {
    error.value = extractErrorMessage(e, t('adminPanel.failedLoadWorkspaces'))
  } finally {
    loaded.value = true
  }
})
</script>

<style scoped src="../page-forms.css"></style>
