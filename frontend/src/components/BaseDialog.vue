<template>
  <dialog
    ref="dialogRef"
    class="base-dialog"
    :class="`base-dialog-${size}`"
    :aria-labelledby="titleId"
    :aria-describedby="describedby"
    :role="alert ? 'alertdialog' : undefined"
    :data-testid="testid"
    @cancel.prevent="requestClose"
    @keydown.esc.prevent.stop="requestClose"
    @click="onClick"
  >
    <div class="base-dialog-panel">
      <header class="base-dialog-header">
        <h2 :id="titleId" class="base-dialog-title">{{ title }}</h2>
        <button
          type="button"
          class="base-dialog-close"
          :aria-label="t('dialog.close')"
          data-testid="dialog-close"
          @click="requestClose"
        >
          <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <line x1="18" y1="6" x2="6" y2="18"></line>
            <line x1="6" y1="6" x2="18" y2="18"></line>
          </svg>
        </button>
      </header>
      <div class="base-dialog-body">
        <slot />
      </div>
      <footer v-if="$slots.actions" class="base-dialog-actions">
        <slot name="actions" />
      </footer>
    </div>
  </dialog>
</template>

<script setup lang="ts">
import { nextTick, onBeforeUnmount, onMounted, ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'

/**
 * Modal dialog on the native <dialog> (#484). Mount it with v-if while open.
 * showModal() puts it in the top layer, above the sidebar and any transformed
 * ancestor, makes the rest of the page inert (focus stays inside) and gives Esc.
 * Focus goes to the first [autofocus] or focusable element, and back to what
 * had it when the dialog closes.
 */
const props = withDefaults(defineProps<{
  title: string
  size?: 'small' | 'medium'
  /** Id of the element that describes the dialog (its question). */
  describedby?: string
  /** A question that interrupts (confirmations): role="alertdialog". */
  alert?: boolean
  testid?: string
  /** Close when the backdrop is clicked. */
  dismissible?: boolean
}>(), {
  size: 'small',
  describedby: undefined,
  alert: false,
  testid: undefined,
  dismissible: true,
})

const emit = defineEmits<{ (e: 'close'): void }>()

const { t } = useI18n()
const titleId = `dialog-title-${useId()}`
const dialogRef = ref<HTMLDialogElement | null>(null)
let returnFocusTo: HTMLElement | null = null

const FOCUSABLE = 'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'

function requestClose(): void {
  emit('close')
}

function onClick(event: MouseEvent): void {
  // A click on the <dialog> itself, not on the panel, is a click on the backdrop.
  if (props.dismissible && event.target === dialogRef.value) requestClose()
}

onMounted(async () => {
  const dialog = dialogRef.value
  if (!dialog) return
  returnFocusTo = document.activeElement instanceof HTMLElement ? document.activeElement : null
  if (typeof dialog.showModal === 'function') {
    if (!dialog.open) dialog.showModal()
  } else {
    // jsdom has no showModal().
    dialog.setAttribute('open', '')
  }
  await nextTick()
  const body = dialog.querySelector('.base-dialog-body')
  const target = dialog.querySelector<HTMLElement>('[autofocus]')
    ?? body?.querySelector<HTMLElement>(FOCUSABLE)
    ?? dialog.querySelector<HTMLElement>('.base-dialog-actions ' + FOCUSABLE.split(', ')[0])
    ?? dialog.querySelector<HTMLElement>('.base-dialog-close')
  target?.focus()
})

onBeforeUnmount(() => {
  const dialog = dialogRef.value
  if (dialog && typeof dialog.close === 'function' && dialog.open) dialog.close()
  if (returnFocusTo && returnFocusTo.isConnected) returnFocusTo.focus()
})
</script>

<style scoped>
.base-dialog {
  /* The global reset zeroes margins; auto centres the dialog in the top layer. */
  margin: auto;
  padding: 0;
  border: var(--border-width-default) solid var(--color-border-default);
  border-radius: var(--radius-lg);
  background: var(--color-bg-elevated);
  color: var(--color-text-primary);
  box-shadow: var(--shadow-float);
  width: min(100% - 2 * var(--space-4), 420px);
  max-height: min(100% - 2 * var(--space-4), 720px);
  overflow: auto;
}

.base-dialog-medium {
  width: min(100% - 2 * var(--space-4), 560px);
}

.base-dialog::backdrop {
  background: var(--color-overlay);
}

.base-dialog-panel {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
  padding: var(--space-5) var(--space-6) var(--space-6);
}

.base-dialog-header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--space-3);
}

.base-dialog-title {
  margin: 0;
  font-size: var(--text-section);
  line-height: var(--leading-section);
  font-weight: 600;
  overflow-wrap: anywhere;
}

.base-dialog-close {
  flex: 0 0 auto;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 44px;
  height: 44px;
  margin: calc(-1 * var(--space-2)) calc(-1 * var(--space-3)) 0 0;
  border: none;
  border-radius: var(--radius-md);
  background: transparent;
  color: var(--color-text-secondary);
  cursor: pointer;
}

.base-dialog-close:hover {
  background: var(--color-bg-hover);
  color: var(--color-text-primary);
}

.base-dialog-close:focus-visible {
  outline: 2px solid var(--color-focus-ring);
  outline-offset: 2px;
}

.base-dialog-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
  min-width: 0;
}

.base-dialog-actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: var(--space-2);
}

@media (max-width: 480px) {
  .base-dialog-panel {
    padding: var(--space-4);
  }

  .base-dialog-actions {
    flex-direction: column-reverse;
  }

  .base-dialog-actions > :deep(*) {
    width: 100%;
  }
}
</style>
