<template>
  <article class="stat-card" data-testid="stat-card" :aria-busy="loading ? 'true' : undefined">
    <span class="stat-card-label">{{ label }}</span>
    <strong class="stat-card-value" data-testid="stat-card-value">{{ loading ? '…' : display }}</strong>
    <span v-if="hint" class="stat-card-hint">{{ hint }}</span>
  </article>
</template>

<script setup lang="ts">
import { computed } from 'vue'

/**
 * One headline number with its label, for summary rows (analytics, admin).
 * An empty value shows an em dash, so a missing figure never reads as zero.
 */
const props = withDefaults(defineProps<{
  label: string
  value?: string | number | null
  hint?: string
  loading?: boolean
}>(), {
  value: null,
  hint: '',
  loading: false,
})

const display = computed(() => (props.value === null || props.value === undefined || props.value === '' ? '—' : String(props.value)))
</script>

<style scoped>
.stat-card {
  display: grid;
  gap: var(--space-2);
  align-content: start;
  padding: var(--space-4);
  border: var(--border-width-default) solid var(--color-border-default);
  border-radius: var(--radius-md);
  background: var(--color-bg-surface);
  color: var(--color-text-secondary);
  font-size: var(--text-caption);
}

.stat-card-value {
  color: var(--color-text-primary);
  font-size: var(--text-subheading);
  line-height: 1.2;
  font-variant-numeric: tabular-nums;
}

.stat-card-hint {
  color: var(--color-text-secondary);
}
</style>
