<template>
  <span class="status-badge" :class="`status-badge-${status}`" data-testid="status-badge"><slot /></span>
</template>

<script setup lang="ts">
/**
 * A small pill that names a state (ok, failed, pending...). The colors come
 * from the status tokens, so every theme preset restyles it. The text is the
 * label: never rely on the color alone.
 */
export type StatusBadgeStatus = 'success' | 'warning' | 'danger' | 'info' | 'neutral'

withDefaults(defineProps<{
  status?: StatusBadgeStatus
}>(), {
  status: 'neutral',
})
</script>

<style scoped>
.status-badge {
  display: inline-flex;
  align-items: center;
  font-size: var(--text-caption);
  line-height: 1.5;
  padding: 0 var(--space-2);
  border: var(--border-width-default) solid var(--color-border-default);
  border-radius: 999px;
  background: var(--color-bg-hover);
  color: var(--color-text-secondary);
  white-space: nowrap;
}

.status-badge-success {
  color: var(--color-success-fg);
  background: var(--color-success-bg);
  border-color: var(--color-success-border);
}

.status-badge-warning {
  color: var(--color-warning-fg);
  background: var(--color-warning-bg);
  border-color: var(--color-warning-border);
}

.status-badge-danger {
  color: var(--color-danger-fg);
  background: var(--color-danger-bg);
  border-color: var(--color-danger-border);
}

.status-badge-info {
  color: var(--color-info-fg);
  background: var(--color-info-bg);
  border-color: var(--color-info-border);
}
</style>
