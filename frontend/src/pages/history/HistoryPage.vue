<template>
  <PageLayout :title="t('historyPanel.title')" :breadcrumbs="breadcrumbs" :description="noteTitle">
    <p v-if="error" class="settings-alert settings-alert-error" role="alert" data-testid="history-error">{{ error }}</p>

    <div class="history-layout" :class="{ 'show-detail': showDetail }" data-testid="history-page">
      <section class="history-list-pane" aria-labelledby="history-list-heading">
        <h2 id="history-list-heading" class="history-pane-title">{{ t('historyPanel.revisionsHeading') }}</h2>
        <p v-if="loading" class="data-empty" role="status">{{ t('historyPanel.loading') }}</p>
        <p v-else-if="revisions.length === 0" class="data-empty" data-testid="history-empty">{{ t('historyPanel.empty') }}</p>
        <ul v-else ref="listRef" class="revision-list">
          <li v-for="revision in revisions" :key="revision.id">
            <button
              type="button"
              class="revision-item"
              :class="{ active: selectedRevisionId === revision.id }"
              :aria-pressed="selectedRevisionId === revision.id"
              data-testid="revision-item"
              @click="selectRevision(revision.id)"
            >
              <span class="revision-date">{{ formatDate(revision.created_at) }}</span>
              <span class="revision-hash">{{ revision.content_hash.slice(0, 8) }}</span>
            </button>
          </li>
        </ul>
        <div v-if="revisions.length > 0" class="history-list-actions">
          <button type="button" class="btn-secondary" data-testid="history-open-compare" @click="openCompare">
            {{ t('historyPanel.compareTab') }}
          </button>
        </div>
      </section>

      <section class="history-detail-pane" aria-labelledby="history-detail-heading" data-testid="history-detail">
        <div class="history-detail-header">
          <button type="button" class="btn-secondary btn-small history-back-to-list" data-testid="history-back-to-list" @click="backToList">
            {{ t('historyPanel.backToList') }}
          </button>
          <h2 id="history-detail-heading" ref="detailHeadingRef" class="history-pane-title" tabindex="-1">
            {{ mode === 'content' ? selectedLabel : t('historyPanel.compareTab') }}
          </h2>
          <div class="history-mode" role="group" :aria-label="t('historyPanel.modeLabel')">
            <button
              type="button"
              class="history-mode-btn"
              :aria-pressed="mode === 'content'"
              data-testid="history-mode-content"
              @click="mode = 'content'"
            >{{ t('historyPanel.contentTab') }}</button>
            <button
              type="button"
              class="history-mode-btn"
              :aria-pressed="mode === 'compare'"
              :disabled="revisions.length === 0"
              data-testid="history-mode-compare"
              @click="mode = 'compare'"
            >{{ t('historyPanel.compareTab') }}</button>
          </div>
        </div>

        <template v-if="mode === 'content'">
          <p v-if="selectedRevisionId === null" class="data-empty">{{ t('historyPanel.selectToPreview') }}</p>
          <p v-else-if="previewLoading" class="data-empty" role="status">{{ t('historyPanel.loadingPreview') }}</p>
          <template v-else-if="previewContent !== null">
            <pre class="revision-content" data-testid="revision-preview" tabindex="0" :aria-label="selectedLabel">{{ previewContent }}</pre>
            <div class="settings-actions">
              <button
                type="button"
                class="btn-primary"
                data-testid="revision-restore-btn"
                :aria-busy="restoring"
                @click="restoreSelected"
              >
                {{ restoring ? t('historyPanel.restoring') : t('historyPanel.restore') }}
              </button>
            </div>
          </template>
        </template>

        <template v-else>
          <form class="revision-compare-controls" @submit.prevent="requestComparison">
            <div class="settings-field">
              <label class="settings-label" for="revision-compare-from">{{ t('historyPanel.compareFrom') }}</label>
              <select id="revision-compare-from" v-model="compareFromValue" class="settings-select" data-testid="revision-compare-from">
                <option v-for="revision in revisions" :key="revision.id" :value="String(revision.id)">
                  {{ formatDate(revision.created_at) }}
                </option>
              </select>
            </div>
            <div class="settings-field">
              <label class="settings-label" for="revision-compare-to">{{ t('historyPanel.compareTo') }}</label>
              <select id="revision-compare-to" v-model="compareToValue" class="settings-select" data-testid="revision-compare-to">
                <option value="current">{{ t('historyPanel.current') }}</option>
                <option v-for="revision in revisions" :key="revision.id" :value="String(revision.id)">
                  {{ formatDate(revision.created_at) }}
                </option>
              </select>
            </div>
            <button
              type="submit"
              class="btn-primary"
              data-testid="revision-compare-btn"
              :disabled="!compareFromValue"
              :aria-busy="comparisonLoading"
            >
              {{ t('historyPanel.compare') }}
            </button>
          </form>

          <p v-if="comparisonLoading" class="data-empty" role="status">{{ t('historyPanel.loadingComparison') }}</p>
          <div v-else-if="comparison" class="revision-diff" data-testid="revision-diff">
            <p v-if="!comparison.changed" class="data-empty">{{ t('historyPanel.noDifferences') }}</p>
            <div
              v-for="(line, index) in comparison.lines"
              :key="index + '-' + line.type"
              class="revision-diff-line"
              :class="'revision-diff-line-' + line.type"
              :data-diff-type="line.type"
            >
              <span class="revision-diff-line-number">{{ line.from_line ?? '·' }}</span>
              <span class="revision-diff-line-number">{{ line.to_line ?? '·' }}</span>
              <code><span v-if="line.type !== 'context'" class="visually-hidden">{{ diffLabel(line.type) }} </span>{{ line.text || ' ' }}</code>
            </div>
          </div>
        </template>
      </section>
    </div>
  </PageLayout>
</template>

<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import PageLayout from '../../components/PageLayout.vue'
import type { Breadcrumb } from '../../components/ds/PageBreadcrumbs.vue'
import { useWorkspaceBridge } from '../../composables/workspaceBridge'
import { compareNoteRevisions, getNote, getNoteRevision, getNoteRevisions, restoreNoteRevision } from '../../services/api'
import type { NoteRevisionComparison, NoteRevisionDiffLineType, NoteRevisionMeta } from '../../services/types'
import { extractErrorMessage } from '../admin/adminContext'
import { confirmAction } from '../../composables/confirm'

/**
 * Version history of one note (#483), at
 * /workspaces/:workspaceId/notes/:noteId/history. From 1024 px the revision
 * list sits beside one detail area that switches between Content and Compare;
 * below that the list opens the detail, which has a way back to the list.
 */
const { t, locale } = useI18n()
const route = useRoute()
const bridge = useWorkspaceBridge()

const workspaceId = computed(() => Number(route.params.workspaceId))
const noteId = computed(() => Number(route.params.noteId))

const noteTitle = ref('')
const revisions = ref<NoteRevisionMeta[]>([])
const loading = ref(false)
const error = ref<string | null>(null)
const selectedRevisionId = ref<number | null>(null)
const previewContent = ref<string | null>(null)
const previewLoading = ref(false)
const comparison = ref<NoteRevisionComparison | null>(null)
const comparisonLoading = ref(false)
const restoring = ref(false)
const mode = ref<'content' | 'compare'>('content')
/** Below 1024 px only: whether the detail replaces the list. */
const showDetail = ref(false)
const compareFromValue = ref('')
const compareToValue = ref<string>('current')
const detailHeadingRef = ref<HTMLHeadingElement | null>(null)
const listRef = ref<HTMLUListElement | null>(null)

/** Narrow layout only: the pane that was clicked is hidden, so move focus with it. */
function isNarrow(): boolean {
  return typeof window !== 'undefined' && typeof window.matchMedia === 'function' && window.matchMedia('(max-width: 1023px)').matches
}

function openDetail(): void {
  showDetail.value = true
  if (isNarrow()) void nextTick(() => detailHeadingRef.value?.focus())
}

function backToList(): void {
  showDetail.value = false
  void nextTick(() => {
    const active = listRef.value?.querySelector<HTMLButtonElement>('.revision-item.active')
    ;(active ?? listRef.value?.querySelector<HTMLButtonElement>('.revision-item'))?.focus()
  })
}

const breadcrumbs = computed<Breadcrumb[]>(() => [
  ...(noteTitle.value ? [{ label: noteTitle.value }] : []),
  { label: t('historyPanel.title') },
])

const selectedLabel = computed(() => {
  const revision = revisions.value.find(r => r.id === selectedRevisionId.value)
  return revision ? t('historyPanel.revisionOf', { date: formatDate(revision.created_at) }) : t('historyPanel.contentTab')
})

let loadToken = 0
async function load(): Promise<void> {
  const token = ++loadToken
  loading.value = true
  error.value = null
  revisions.value = []
  selectedRevisionId.value = null
  previewContent.value = null
  comparison.value = null
  showDetail.value = false
  mode.value = 'content'
  try {
    // Edits the editor flushed on its way here must land first, so that
    // "Current content" in Compare is what the person last typed.
    await bridge.waitForPendingSaves()
    const [note, list] = await Promise.all([
      getNote(workspaceId.value, noteId.value),
      getNoteRevisions(workspaceId.value, noteId.value),
    ])
    if (token !== loadToken) return
    noteTitle.value = note.title
    revisions.value = list
    compareFromValue.value = list[0] ? String(list[0].id) : ''
  } catch (err) {
    if (token !== loadToken) return
    error.value = t('historyPanel.loadFailed', { message: extractErrorMessage(err, t('app.unknownError')) })
  } finally {
    if (token === loadToken) loading.value = false
  }
}

watch([workspaceId, noteId], () => { void load() }, { immediate: true })

async function selectRevision(revisionId: number): Promise<void> {
  selectedRevisionId.value = revisionId
  compareFromValue.value = String(revisionId)
  mode.value = 'content'
  openDetail()
  previewContent.value = null
  previewLoading.value = true
  error.value = null
  try {
    const revision = await getNoteRevision(workspaceId.value, noteId.value, revisionId)
    if (selectedRevisionId.value === revisionId) previewContent.value = revision.content
  } catch (err) {
    error.value = t('historyPanel.previewFailed', { message: extractErrorMessage(err, t('app.unknownError')) })
  } finally {
    if (selectedRevisionId.value === revisionId) previewLoading.value = false
  }
}

function openCompare(): void {
  mode.value = 'compare'
  openDetail()
}

async function requestComparison(): Promise<void> {
  // Not disabled while loading: a disabled button would drop keyboard focus.
  if (comparisonLoading.value) return
  const fromRevisionId = Number(compareFromValue.value)
  if (!Number.isInteger(fromRevisionId) || fromRevisionId < 1) return
  const toRevisionId = compareToValue.value === 'current' ? 'current' : Number(compareToValue.value)
  comparisonLoading.value = true
  error.value = null
  try {
    comparison.value = await compareNoteRevisions(workspaceId.value, noteId.value, fromRevisionId, toRevisionId)
  } catch (err) {
    comparison.value = null
    error.value = t('historyPanel.compareFailed', { message: extractErrorMessage(err, t('app.unknownError')) })
  } finally {
    comparisonLoading.value = false
  }
}

async function restoreSelected(): Promise<void> {
  const revisionId = selectedRevisionId.value
  if (revisionId === null || restoring.value) return
  if (!(await confirmAction(t('historyPanel.restoreConfirm'), { confirmLabel: t('dialog.restore') }))) return
  restoring.value = true
  error.value = null
  try {
    await restoreNoteRevision(workspaceId.value, noteId.value, revisionId)
    await bridge.revisionRestored(workspaceId.value, noteId.value)
  } catch (err) {
    error.value = t('historyPanel.restoreFailed', { message: extractErrorMessage(err, t('app.unknownError')) })
  } finally {
    restoring.value = false
  }
}

function diffLabel(type: NoteRevisionDiffLineType): string {
  if (type === 'added') return t('historyPanel.lineAdded')
  if (type === 'removed') return t('historyPanel.lineRemoved')
  return ''
}

function formatDate(iso: string | null): string {
  if (!iso) return t('historyPanel.current')
  try {
    return new Intl.DateTimeFormat(locale.value, {
      year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit'
    }).format(new Date(iso))
  } catch {
    return iso
  }
}
</script>

<style scoped src="../page-forms.css"></style>
<style scoped>
.history-layout {
  display: grid;
  grid-template-columns: 240px minmax(0, 1fr);
  gap: var(--space-6);
  align-items: start;
}

.history-list-pane {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
  min-width: 0;
}

.history-detail-pane {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
  min-width: 0;
}

.history-pane-title {
  margin: 0;
  font-size: var(--text-section);
  line-height: var(--leading-section);
  font-weight: 600;
}

.history-detail-header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-2) var(--space-4);
}

.history-back-to-list {
  display: none;
}

.revision-list {
  list-style: none;
  margin: 0;
  padding: 0;
  border: var(--border-width-default) solid var(--color-border-default);
  border-radius: var(--radius-md);
  overflow: hidden;
}

.revision-list li + li {
  border-top: var(--border-width-default) solid var(--color-border-default);
}

.revision-item {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: var(--space-1);
  width: 100%;
  min-height: 44px;
  padding: var(--space-3) var(--space-4);
  border: none;
  border-inline-start: var(--border-width-emphasis) solid transparent;
  background: var(--color-bg-surface);
  color: var(--color-text-primary);
  font: inherit;
  text-align: start;
  cursor: pointer;
}

.revision-item:hover {
  background: var(--color-bg-hover);
}

.revision-item.active {
  background: var(--color-bg-selected);
  border-inline-start-color: var(--color-action-primary);
}

.history-pane-title:focus {
  outline: none; /* a11y-ok: the heading takes programmatic focus when the narrow layout opens the detail (tabindex="-1"); it is not a keyboard stop */
}

.revision-item:focus-visible,
.history-mode-btn:focus-visible,
.revision-content:focus-visible {
  outline: 2px solid var(--color-focus-ring);
  outline-offset: -2px;
}

.revision-date {
  font-size: var(--text-small);
}

.revision-hash {
  font-size: var(--text-caption);
  color: var(--color-text-secondary);
  font-family: var(--font-mono);
}

.history-list-actions {
  display: none;
}

.history-mode {
  display: inline-flex;
  border: var(--border-width-default) solid var(--color-border-default);
  border-radius: var(--radius-md);
  overflow: hidden;
}

.history-mode-btn {
  min-height: 36px;
  padding: 0 var(--space-4);
  border: none;
  background: var(--color-bg-surface);
  color: var(--color-text-primary);
  font: inherit;
  cursor: pointer;
}

.history-mode-btn + .history-mode-btn {
  border-inline-start: var(--border-width-default) solid var(--color-border-default);
}

.history-mode-btn[aria-pressed='true'] {
  background: var(--color-action-primary);
  color: var(--color-action-primary-content);
}

.history-mode-btn:disabled {
  color: var(--color-text-disabled);
  cursor: not-allowed;
}

.revision-content {
  margin: 0;
  max-height: 60vh;
  overflow: auto;
  white-space: pre-wrap;
  word-break: break-word;
  font-family: var(--font-mono);
  font-size: var(--text-small);
  background: var(--color-bg-surface);
  border: var(--border-width-default) solid var(--color-border-default);
  border-radius: var(--radius-md);
  padding: var(--space-4);
}

.revision-compare-controls {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  gap: var(--space-3);
}

.revision-compare-controls .settings-field {
  flex: 1 1 180px;
  min-width: 0;
}

.revision-diff {
  border: var(--border-width-default) solid var(--color-border-default);
  border-radius: var(--radius-md);
  overflow: hidden;
}

.revision-diff-line {
  display: grid;
  grid-template-columns: 2.5rem 2.5rem minmax(0, 1fr);
  gap: var(--space-2);
  padding: var(--space-1) var(--space-2);
  font-family: var(--font-mono);
  font-size: var(--text-caption);
  white-space: pre-wrap;
  word-break: break-word;
}

.revision-diff-line-added {
  background: var(--color-success-bg);
}

.revision-diff-line-removed {
  background: var(--color-danger-bg);
}

.revision-diff-line-number {
  color: var(--color-text-secondary);
  text-align: end;
  user-select: none;
}

/* Below 1024 px: one pane at a time. The list opens the detail. */
@media (max-width: 1023px) {
  .history-layout {
    grid-template-columns: minmax(0, 1fr);
  }

  .history-layout.show-detail .history-list-pane,
  .history-layout:not(.show-detail) .history-detail-pane {
    display: none;
  }

  .history-back-to-list {
    display: inline-flex;
  }

  .history-list-actions {
    display: flex;
  }

  .history-detail-header {
    flex-direction: column;
    align-items: flex-start;
  }
}
</style>
