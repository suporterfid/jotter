<template>
  <PageLayout v-if="isAdmin" :title="t('adminPanel.title')" :sections="sections">
    <div data-testid="admin-panel">
      <RouterView />
    </div>
  </PageLayout>
</template>

<script setup lang="ts">
import { computed, onMounted, provide, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import PageLayout, { type PageSection } from '../../components/PageLayout.vue'
import { useSession } from '../../composables/session'
import { api } from '../../services/api'
import { ADMIN_CONTEXT_KEY, countPending, type AdminUserRow, type StorageConfig } from './adminContext'

/**
 * Administration (#482): one page per section under /admin. The server
 * authorizes every call; this only keeps non-administrators off the page.
 */
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { user, refreshWorkspaces } = useSession()

const isAdmin = computed(() => user.value?.is_admin === true)
const storageConfig = ref<StorageConfig>({ enabled: false, drivers: [] })
const storageConfigLoaded = ref(false)
const pendingCount = ref(0)

provide(ADMIN_CONTEXT_KEY, { storageConfig, storageConfigLoaded, pendingCount, workspacesChanged: refreshWorkspaces, reloadStorageConfig: () => loadStorageConfig() })

const sections = computed<PageSection[]>(() => [
  { name: 'admin-workspaces', label: t('adminPanel.workspaces') },
  { name: 'admin-members', label: t('adminPanel.members') },
  { name: 'admin-users', label: t('adminPanel.users'), badge: pendingCount.value },
  { name: 'admin-mcp-tokens', label: t('adminPanel.mcpTokens') },
  { name: 'admin-connected-apps', label: t('adminPanel.connectedApps') },
  ...(storageConfig.value.enabled ? [{ name: 'admin-storage', label: t('vaultStores.tab') }] : []),
])

// A signed-in person who is not an administrator goes back to the notes.
watch(user, (current) => {
  if (current && current.is_admin !== true) void router.replace({ name: 'workspace' })
}, { immediate: true })

// Storage exists only when the operator enabled a remote driver (#436).
watch([() => route.name, storageConfigLoaded], ([name, loaded]) => {
  if (name === 'admin-storage' && loaded && !storageConfig.value.enabled) void router.replace({ name: 'admin-workspaces' })
})

async function loadStorageConfig() {
  try {
    const response = await api.get<{ data: StorageConfig }>('/admin/vault-stores/config')
    storageConfig.value = response.data.data
  } catch {
    storageConfig.value = { enabled: false, drivers: [] }
  } finally {
    storageConfigLoaded.value = true
  }
}

async function loadPendingCount() {
  try {
    const response = await api.get<{ data: AdminUserRow[] }>('/admin/users')
    pendingCount.value = countPending(response.data.data || [])
  } catch {
    // The Users section shows its own error.
  }
}

onMounted(() => {
  if (!isAdmin.value) return
  void loadStorageConfig()
  // The Users section counts its own list; elsewhere fetch it once for the badge.
  if (route.name !== 'admin-users') void loadPendingCount()
})
</script>
