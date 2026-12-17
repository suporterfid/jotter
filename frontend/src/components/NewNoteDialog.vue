<template>
  <BaseDialog :title="t('sidebar.createNewNote')" testid="new-note-dialog" @close="$emit('close')">
    <form :id="formId" class="new-note-form" @submit.prevent="submit">
      <div class="new-note-field">
        <label class="new-note-label" :for="pathId">{{ t('sidebar.newNotePathLabel') }}</label>
        <input
          :id="pathId"
          v-model="path"
          data-testid="create-note-input"
          type="text"
          class="new-note-input"
          placeholder="inbox/my-note.md"
          autocomplete="off"
          spellcheck="false"
          :aria-describedby="`${pathId}-help`"
          required
          autofocus
        />
        <p :id="`${pathId}-help`" class="new-note-help">{{ t('sidebar.newNotePathHelp') }}</p>
      </div>
      <div v-if="templates.length > 0" class="new-note-field">
        <label :for="templateId" class="new-note-label">{{ t('sidebar.startFromTemplate') }}</label>
        <select
          :id="templateId"
          v-model="templatePath"
          data-testid="create-note-template-select"
          class="new-note-input"
        >
          <option value="">{{ t('sidebar.blankNote') }}</option>
          <option v-for="tpl in templates" :key="tpl.id" :value="tpl.path">
            {{ tpl.title || tpl.path }}
          </option>
        </select>
      </div>
    </form>
    <template #actions>
      <button type="button" class="btn-secondary" @click="$emit('close')">{{ t('sidebar.cancel') }}</button>
      <button type="submit" :form="formId" class="btn-primary" data-testid="create-note-submit" :disabled="!path.trim()">{{ t('sidebar.create') }}</button>
    </template>
  </BaseDialog>
</template>

<script setup lang="ts">
import { ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import BaseDialog from './BaseDialog.vue'
import type { NoteMeta } from '../services/types'

/** New note: a vault path and, optionally, a template (dialog, #484). */
defineProps<{ templates: NoteMeta[] }>()

const emit = defineEmits<{
  (e: 'create', path: string, templatePath: string | null): void
  (e: 'close'): void
}>()

const { t } = useI18n()
const formId = `new-note-form-${useId()}`
const pathId = `new-note-path-${useId()}`
const templateId = `new-note-template-${useId()}`
const path = ref('')
const templatePath = ref('')

function submit() {
  const value = path.value.trim()
  if (!value) return
  emit('create', value.endsWith('.md') ? value : `${value}.md`, templatePath.value || null)
}
</script>

<style scoped>
.new-note-form {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
}

.new-note-field {
  display: flex;
  flex-direction: column;
  gap: var(--space-1);
}

.new-note-label {
  font-weight: 600;
  font-size: var(--text-small);
}

.new-note-input {
  width: 100%;
  min-height: 44px;
  background: var(--color-bg-canvas);
  border: var(--border-width-default) solid var(--color-border-default);
  border-radius: var(--radius-md);
  padding: var(--space-2) var(--space-3);
  color: var(--color-text-primary);
  font: inherit;
}

.new-note-help {
  margin: 0;
  font-size: var(--text-small);
  color: var(--color-text-secondary);
}

.new-note-input:focus-visible,
.btn-primary:focus-visible,
.btn-secondary:focus-visible {
  outline: 2px solid var(--color-focus-ring);
  outline-offset: 2px;
}

.btn-secondary,
.btn-primary {
  min-height: 44px;
  padding: 0 var(--space-4);
  border-radius: var(--radius-md);
  font: inherit;
  cursor: pointer;
}

.btn-secondary {
  border: var(--border-width-default) solid var(--color-border-default);
  background: var(--color-bg-surface);
  color: var(--color-text-primary);
}

.btn-primary {
  border: none;
  background: var(--color-action-primary);
  color: var(--color-action-primary-content);
}

.btn-primary:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}
</style>
