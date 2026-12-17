<template>
  <PageLayout :title="t('importPage.title')" :description="workspaceName" :breadcrumbs="breadcrumbs">
    <div class="settings-panel" data-testid="import-page">
      <p v-if="error" class="settings-alert settings-alert-error" role="alert" data-testid="import-error">{{ error }}</p>

      <section v-if="result" class="settings-section" aria-labelledby="import-result-heading" data-testid="import-result">
        <h2 id="import-result-heading" class="settings-section-title" tabindex="-1">{{ t('importPage.resultTitle') }}</h2>
        <p class="settings-alert" :class="result.errors.length > 0 ? 'settings-alert-warning' : 'settings-alert-success'" role="status">
          {{ resultSummary }}
        </p>
        <template v-if="result.errors.length > 0">
          <h3 class="import-errors-title">{{ t('importPage.errorsTitle') }}</h3>
          <ul class="import-errors" data-testid="import-result-errors">
            <li v-for="(message, index) in result.errors" :key="index">{{ message }}</li>
          </ul>
        </template>
        <div class="settings-actions">
          <button type="button" class="btn-primary" data-testid="import-done" @click="goToWorkspace">{{ t('importPage.backToNotes') }}</button>
          <button type="button" class="btn-secondary" data-testid="import-another" @click="reset">{{ t('importPage.importAnother') }}</button>
        </div>
      </section>

      <section v-else class="settings-section" aria-labelledby="import-form-heading">
        <h2 id="import-form-heading" class="settings-section-title">{{ t('sidebar.importWorkspaceArchive') }}</h2>
        <p class="settings-help">{{ t('importPage.description') }}</p>
        <form class="settings-form" data-testid="import-form" @submit.prevent="submit">
          <div class="settings-field">
            <label class="settings-label" for="import-file">{{ t('importPage.fileLabel') }}</label>
            <input
              id="import-file"
              ref="fileInputRef"
              data-testid="import-file-input"
              type="file"
              accept=".zip,application/zip"
              class="settings-input"
              aria-describedby="import-file-help"
              required
              :disabled="sending"
              @change="onFileSelected"
            />
            <p id="import-file-help" class="settings-help">{{ t('importPage.fileHelp') }}</p>
          </div>

          <div class="settings-field">
            <label class="settings-label" for="import-source">{{ t('sidebar.importSource') }}</label>
            <select id="import-source" v-model="source" class="settings-select" data-testid="import-source-select" :disabled="sending">
              <option value="generic">{{ t('sidebar.importSourceGeneric') }}</option>
              <option value="obsidian">{{ t('sidebar.importSourceObsidian') }}</option>
              <option value="notion">{{ t('sidebar.importSourceNotion') }}</option>
            </select>
          </div>

          <div class="settings-field">
            <label class="settings-check">
              <input v-model="overwrite" type="checkbox" data-testid="import-overwrite-checkbox" aria-describedby="import-overwrite-help" :disabled="sending" />
              <span>{{ t('sidebar.overwriteExisting') }}</span>
            </label>
            <p
              id="import-overwrite-help"
              class="settings-help"
              :class="{ 'settings-alert settings-alert-warning': overwrite }"
              data-testid="import-overwrite-help"
            >{{ overwrite ? t('importPage.overwriteWarning') : t('importPage.keepHelp') }}</p>
          </div>

          <div class="settings-actions">
            <button type="submit" class="btn-primary" data-testid="import-submit-btn" :disabled="!file" :aria-busy="sending">
              {{ sending ? t('importPage.sending') : t('sidebar.import') }}
            </button>
          </div>
          <p v-if="sending" class="settings-help" role="status" data-testid="import-sending">{{ t('importPage.sendingHelp') }}</p>
        </form>
      </section>
    </div>
  </PageLayout>
</template>

<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import PageLayout from '../../components/PageLayout.vue'
import type { Breadcrumb } from '../../components/ds/PageBreadcrumbs.vue'
import { useLeaveGuard } from '../../composables/useLeaveGuard'
import { useWorkspaceBridge } from '../../composables/workspaceBridge'
import { getWorkspaces, importWorkspaceArchive, type ImportResult, type ImportSource } from '../../services/api'
import { extractErrorMessage } from '../admin/adminContext'

/**
 * Import a ZIP into a workspace (#483), at /workspaces/:workspaceId/import.
 * Sending, failure and the result stay on the page; the modal it replaces
 * closed as soon as the upload started.
 */
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const bridge = useWorkspaceBridge()

const workspaceId = computed(() => Number(route.params.workspaceId))
const workspaceName = ref('')
const file = ref<File | null>(null)
const source = ref<ImportSource>('generic')
const overwrite = ref(false)
const sending = ref(false)
const error = ref<string | null>(null)
const result = ref<ImportResult | null>(null)
const fileInputRef = ref<HTMLInputElement | null>(null)

const breadcrumbs = computed<Breadcrumb[]>(() => [
  ...(workspaceName.value ? [{ label: workspaceName.value }] : []),
  { label: t('importPage.title') },
])

const resultSummary = computed(() => {
  if (!result.value) return ''
  const parts = [
    t('app.importedCount', { count: result.value.extracted_count }),
    t('app.skippedCount', { count: result.value.skipped_count }),
  ]
  if (result.value.errors.length > 0) parts.push(t('app.errorCount', { count: result.value.errors.length }))
  return t('app.importComplete', { parts: parts.join(', ') })
})

// Leaving while the upload runs would hide its result; the server still imports.
useLeaveGuard(() => sending.value, () => t('importPage.leaveSending'))

watch(workspaceId, async (id) => {
  reset()
  workspaceName.value = ''
  try {
    const workspaces = await getWorkspaces()
    if (id === workspaceId.value) workspaceName.value = workspaces.find(w => w.id === id)?.name ?? ''
  } catch {
    // The name is only a label; the import itself still works.
  }
}, { immediate: true })

function onFileSelected(event: Event): void {
  const target = event.target as HTMLInputElement
  file.value = target.files?.[0] ?? null
}

function reset(): void {
  file.value = null
  source.value = 'generic'
  overwrite.value = false
  error.value = null
  result.value = null
  if (fileInputRef.value) fileInputRef.value.value = ''
}

async function submit(): Promise<void> {
  if (!file.value || sending.value) return
  const id = workspaceId.value
  sending.value = true
  error.value = null
  try {
    result.value = await importWorkspaceArchive(id, file.value, overwrite.value, source.value)
    if (result.value.errors.length > 0) console.error('Import errors:', result.value.errors)
    if (bridge.activeWorkspaceId.value === id) await bridge.refreshNotes()
    await nextTick()
    document.getElementById('import-result-heading')?.focus()
  } catch (err) {
    console.error('Failed to import workspace archive:', err)
    error.value = t('app.failedImportArchive', { message: extractErrorMessage(err, (err as Error)?.message || t('app.unknownError')) })
  } finally {
    sending.value = false
  }
}

function goToWorkspace(): void {
  void router.push({ name: 'workspace' })
}
</script>

<style scoped src="../page-forms.css"></style>
<style scoped>
#import-result-heading:focus {
  outline: none; /* a11y-ok: the heading takes programmatic focus when the result shows (tabindex="-1"); it is not a keyboard stop */
}

.import-errors-title {
  margin: 0;
  font-size: var(--text-body);
  font-weight: 600;
}

.import-errors {
  margin: 0;
  padding-inline-start: var(--space-5);
  max-height: 240px;
  overflow-y: auto;
  font-family: var(--font-mono);
  font-size: var(--text-small);
  overflow-wrap: anywhere;
}
</style>
