<template>
  <BaseDialog :title="t('coverImageModal.heading')" testid="cover-image-dialog" @close="$emit('close')">
    <div class="cover-tabs" role="group" :aria-label="t('coverImageModal.sourceLabel')">
      <button
        type="button"
        class="cover-tab-btn"
        data-testid="cover-upload-tab-btn"
        :aria-pressed="activeTab === 'upload'"
        @click="activeTab = 'upload'"
      >{{ t('coverImageModal.upload') }}</button>
      <button
        type="button"
        class="cover-tab-btn"
        data-testid="cover-url-tab-btn"
        :aria-pressed="activeTab === 'url'"
        @click="activeTab = 'url'"
      >{{ t('coverImageModal.url') }}</button>
    </div>

    <p v-if="error" class="cover-error" role="alert" data-testid="cover-upload-error">{{ error }}</p>

    <div v-if="activeTab === 'upload'" class="cover-field">
      <label class="cover-label" :for="fileId">{{ t('coverImageModal.fileLabel') }}</label>
      <input
        :id="fileId"
        type="file"
        accept="image/*"
        class="cover-input"
        data-testid="cover-upload-input"
        :aria-describedby="`${fileId}-help`"
        :disabled="uploading"
        @change="handleFileSelected"
      />
      <p :id="`${fileId}-help`" class="cover-help">
        {{ uploading ? t('coverImageModal.uploading') : t('coverImageModal.uploadDesc') }}
      </p>
    </div>

    <form v-else class="cover-field" @submit.prevent="submitUrl">
      <label class="cover-label" :for="urlId">{{ t('coverImageModal.urlLabel') }}</label>
      <input
        :id="urlId"
        v-model="urlDraft"
        type="url"
        class="cover-input"
        data-testid="cover-url-input"
        :aria-describedby="`${urlId}-help`"
        :placeholder="t('coverImageModal.urlPlaceholder')"
      />
      <p :id="`${urlId}-help`" class="cover-help">{{ t('coverImageModal.urlDesc') }}</p>
      <div class="cover-actions">
        <button type="button" class="btn-secondary" @click="$emit('close')">{{ t('coverImageModal.cancel') }}</button>
        <button
          type="submit"
          class="btn-primary"
          data-testid="cover-url-submit-btn"
          :disabled="urlDraft.trim() === ''"
        >{{ t('coverImageModal.setCover') }}</button>
      </div>
    </form>
  </BaseDialog>
</template>

<script setup lang="ts">
import { ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import BaseDialog from './BaseDialog.vue'
import { uploadAttachment } from '../services/api'

/** Pick a note's cover image: upload a file or paste a URL (dialog, #484). */
const { t } = useI18n()

const props = defineProps<{
  workspaceId: number
}>()

const emit = defineEmits<{
  (e: 'set-cover', url: string): void
  (e: 'close'): void
}>()

const fileId = `cover-file-${useId()}`
const urlId = `cover-url-${useId()}`
const activeTab = ref<'upload' | 'url'>('upload')
const urlDraft = ref('')
const uploading = ref(false)
const error = ref<string | null>(null)

async function handleFileSelected(event: Event) {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  if (!file) return
  uploading.value = true
  error.value = null
  try {
    const attachment = await uploadAttachment(props.workspaceId, file)
    emit('set-cover', attachment.url)
  } catch (err) {
    console.error('Cover image upload failed:', err)
    const message = (err as { response?: { data?: { message?: string } } })?.response?.data?.message
    error.value = t('coverImageModal.uploadFailed', { message: message || t('app.unknownError') })
    input.value = ''
  } finally {
    uploading.value = false
  }
}

function submitUrl() {
  const url = urlDraft.value.trim()
  if (url) emit('set-cover', url)
}
</script>

<style scoped>
.cover-tabs {
  display: flex;
  gap: var(--space-2);
}

.cover-tab-btn {
  flex: 1;
  min-height: 44px;
  background: transparent;
  border: var(--border-width-default) solid var(--color-border-default);
  border-radius: var(--radius-md);
  padding: var(--space-2);
  color: var(--color-text-secondary);
  cursor: pointer;
  font: inherit;
}

.cover-tab-btn[aria-pressed='true'] {
  border-color: var(--color-action-primary);
  color: var(--color-action-primary);
  font-weight: 600;
}

.cover-field {
  display: flex;
  flex-direction: column;
  gap: var(--space-1);
}

.cover-label {
  font-weight: 600;
  font-size: var(--text-small);
}

.cover-input {
  width: 100%;
  min-height: 44px;
  background: var(--color-bg-canvas);
  border: var(--border-width-default) solid var(--color-border-default);
  border-radius: var(--radius-md);
  padding: var(--space-2) var(--space-3);
  color: var(--color-text-primary);
  font: inherit;
}

.cover-input:focus-visible,
.cover-tab-btn:focus-visible,
.btn-primary:focus-visible,
.btn-secondary:focus-visible {
  outline: 2px solid var(--color-focus-ring);
  outline-offset: 2px;
}

.cover-help {
  margin: 0;
  font-size: var(--text-small);
  color: var(--color-text-secondary);
}

.cover-error {
  margin: 0;
  padding: var(--space-2) var(--space-3);
  border: var(--border-width-default) solid var(--color-danger-border);
  border-radius: var(--radius-md);
  background: var(--color-danger-bg);
  color: var(--color-danger-fg);
  font-size: var(--text-small);
}

.cover-actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: var(--space-2);
  margin-top: var(--space-3);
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
