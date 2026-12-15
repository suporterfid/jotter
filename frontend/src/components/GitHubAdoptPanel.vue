<template>
  <section class="github-adopt" data-testid="github-adopt">
    <h4>{{ t('vaultStores.adopt.title') }}</h4>
    <p class="admin-note">{{ t('vaultStores.adopt.help') }}</p>

    <label class="store-field">
      <span>{{ t('vaultStores.fields.connection') }}</span>
      <select v-model="installationId" data-testid="github-adopt-installation" @change="loadRepositories">
        <option v-for="installation in installations" :key="installation.installation_id" :value="installation.installation_id">
          {{ t('vaultStores.github.installation', { account: installation.account_login ?? installation.installation_id }) }}
        </option>
      </select>
    </label>

    <p v-if="loadingRepositories" class="admin-note">{{ t('vaultStores.adopt.loading') }}</p>
    <p v-else-if="candidates.length === 0" class="admin-note" data-testid="github-adopt-none">{{ t('vaultStores.adopt.none') }}</p>
    <form v-else class="admin-form" data-testid="github-adopt-form" @submit.prevent="adopt">
      <div v-for="row in candidates" :key="row.full_name" class="adopt-row" :data-testid="`github-adopt-row-${row.full_name}`">
        <label class="adopt-pick">
          <input v-model="row.selected" type="checkbox" :data-testid="`github-adopt-pick-${row.full_name}`" />
          <span>{{ row.full_name }}</span>
        </label>
        <template v-if="row.selected">
          <input v-model="row.slug" :aria-label="t('vaultStores.adopt.slug')" :placeholder="t('vaultStores.adopt.slug')" :data-testid="`github-adopt-slug-${row.full_name}`" required />
          <input v-model="row.name" :aria-label="t('vaultStores.adopt.name')" :placeholder="t('vaultStores.adopt.name')" :data-testid="`github-adopt-name-${row.full_name}`" required />
          <input v-model="row.branch" :aria-label="t('vaultStores.fields.branch')" :placeholder="t('vaultStores.fields.branch')" :data-testid="`github-adopt-branch-${row.full_name}`" required />
        </template>
      </div>
      <label class="github-controller">
        <input v-model="controllerConfirmed" type="checkbox" required data-testid="github-adopt-controller" />
        {{ t('vaultStores.github.controller') }}
      </label>
      <small class="admin-note">{{ t('vaultStores.github.controllerHelp') }}</small>
      <button type="submit" class="primary-btn" :disabled="busy || selected.length === 0" data-testid="github-adopt-submit">
        {{ t('vaultStores.adopt.submit', selected.length) }}
      </button>
    </form>

    <div v-if="error" class="admin-error-banner" role="alert">{{ error }}</div>
    <ul v-if="results.length > 0" class="adopt-results" role="status" data-testid="github-adopt-results">
      <li v-for="result in results" :key="result.full_name" :class="`adopt-${result.status}`" :data-testid="`github-adopt-result-${result.full_name}`">
        <strong>{{ result.full_name }}</strong>:
        {{ t(`vaultStores.adopt.status.${result.status}`, { slug: result.slug ?? '' }) }}
        <template v-if="result.reason"> ({{ reasonText(result.reason) }})</template>
      </li>
    </ul>
  </section>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { api } from '../services/api'

interface Installation {
  installation_id: number
  account_login: string | null
}

interface Repository {
  owner: string
  repo: string
  full_name: string
  private: boolean
  default_branch: string
}

interface Candidate {
  full_name: string
  selected: boolean
  slug: string
  name: string
  branch: string
}

interface AdoptResult {
  full_name: string
  status: 'created' | 'skipped' | 'failed'
  reason: string | null
  vault_store_id: number | null
  workspace_id: number | null
  slug: string | null
}

const props = defineProps<{ tenantId: number; installations: Installation[]; usedRepositories: string[] }>()
const emit = defineEmits<{ adopted: [results: AdoptResult[]] }>()
const { t, te } = useI18n()

const installationId = ref<number | null>(props.installations[0]?.installation_id ?? null)
const candidates = ref<Candidate[]>([])
const controllerConfirmed = ref(false)
const loadingRepositories = ref(false)
const busy = ref(false)
const error = ref('')
const results = ref<AdoptResult[]>([])

const selected = computed(() => candidates.value.filter((row) => row.selected))

/** Same default as the server: the repository name without a trailing "-brain". */
function defaultSlug(repo: string): string {
  const base = repo.replace(/-brain$/i, '') || repo
  return base.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '')
}

function reasonText(reason: string): string {
  const key = `vaultStores.adopt.reasons.${reason}`
  return te(key) ? t(key) : reason
}

function errorMessage(e: unknown): string {
  const response = (e as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } }).response
  const firstError = response?.data?.errors ? Object.values(response.data.errors)[0]?.[0] : undefined
  return firstError || response?.data?.message || t('adminPanel.requestFailed')
}

async function loadRepositories() {
  candidates.value = []
  if (!installationId.value) return
  loadingRepositories.value = true
  error.value = ''
  try {
    const response = await api.get<{ data: { repositories: Repository[] } }>(`/admin/tenants/${props.tenantId}/github/installations/${installationId.value}/repositories`)
    const used = new Set(props.usedRepositories.map((name) => name.toLowerCase()))
    candidates.value = response.data.data.repositories
      .filter((repository) => repository.private && !used.has(repository.full_name.toLowerCase()))
      .map((repository) => ({
        full_name: repository.full_name,
        selected: false,
        slug: defaultSlug(repository.repo),
        name: repository.repo,
        branch: repository.default_branch || 'main',
      }))
  } catch (e: unknown) {
    error.value = errorMessage(e)
  } finally {
    loadingRepositories.value = false
  }
}

async function adopt() {
  if (!installationId.value || selected.value.length === 0) return
  busy.value = true
  error.value = ''
  try {
    const response = await api.post<{ data: AdoptResult[] }>(`/admin/tenants/${props.tenantId}/github/installations/${installationId.value}/adopt`, {
      controller_confirmed: controllerConfirmed.value,
      repositories: selected.value.map((row) => ({ full_name: row.full_name, slug: row.slug, name: row.name, branch: row.branch })),
    })
    results.value = response.data.data
    controllerConfirmed.value = false
    emit('adopted', results.value)
  } catch (e: unknown) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

watch(() => props.usedRepositories, () => { void loadRepositories() })
void loadRepositories()
</script>

<style scoped>
.github-adopt {
  margin: 1rem 0;
}

.adopt-row {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
  align-items: center;
  margin-bottom: 0.5rem;
}

.adopt-row input:not([type='checkbox']) {
  flex: 1 1 8rem;
  min-width: 0;
}

.adopt-pick {
  display: flex;
  gap: 0.4rem;
  align-items: center;
  flex: 1 1 100%;
}

.adopt-results {
  padding-left: 1.2rem;
}

.adopt-failed {
  color: var(--color-danger, #b42318);
}
</style>
