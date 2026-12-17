<template>
  <BaseDialog
    v-if="request"
    :key="requestKey"
    :title="request.title ?? t('dialog.confirmTitle')"
    :describedby="messageId"
    alert
    :dismissible="false"
    testid="confirm-dialog"
    @close="answer(false)"
  >
    <p :id="messageId" class="confirm-message" data-testid="confirm-message">{{ request.message }}</p>
    <template #actions>
      <button type="button" class="btn-secondary" data-testid="confirm-cancel" autofocus @click="answer(false)">{{ t('dialog.cancel') }}</button>
      <button
        type="button"
        :class="request.danger ? 'btn-danger' : 'btn-primary'"
        data-testid="confirm-accept"
        @click="answer(true)"
      >{{ request.confirmLabel ?? t('dialog.confirm') }}</button>
    </template>
  </BaseDialog>
</template>

<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import BaseDialog from './BaseDialog.vue'
import { answerConfirm, pendingConfirm } from '../composables/confirm'

/**
 * The one confirmation dialog of the app (#484), mounted by App. It shows the
 * question asked through `confirmAction()`. Cancel has the focus first, so
 * Enter alone never confirms a destructive action.
 */
const { t } = useI18n()
const messageId = `confirm-message-${useId()}`
const request = computed(() => pendingConfirm.value)
// A new question remounts the dialog, so focus starts again on Cancel.
const requestKey = ref(0)
watch(request, () => { requestKey.value++ })

function answer(value: boolean): void {
  answerConfirm(value)
}
</script>

<style scoped src="../pages/page-forms.css"></style>
<style scoped>
.confirm-message {
  margin: 0;
  white-space: pre-line;
  overflow-wrap: anywhere;
}
</style>
