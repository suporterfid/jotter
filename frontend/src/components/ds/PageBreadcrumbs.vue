<template>
  <nav v-if="items.length > 0" class="page-breadcrumbs" data-testid="page-breadcrumbs" :aria-label="t('page.breadcrumbs')">
    <ol class="page-breadcrumbs-list">
      <li v-for="(item, index) in items" :key="`${index}-${item.label}`" class="page-breadcrumbs-item">
        <span
          v-if="index === items.length - 1 || !item.to"
          class="page-breadcrumbs-current"
          :aria-current="index === items.length - 1 ? 'page' : undefined"
          data-testid="page-breadcrumb"
        >{{ item.label }}</span>
        <RouterLink v-else :to="item.to" class="page-breadcrumbs-link" data-testid="page-breadcrumb">{{ item.label }}</RouterLink>
        <span v-if="index < items.length - 1" class="page-breadcrumbs-separator" aria-hidden="true">/</span>
      </li>
    </ol>
  </nav>
</template>

<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import type { RouteLocationRaw } from 'vue-router'

/**
 * Where the current page sits. The last crumb is the page itself and is not
 * a link; earlier crumbs link when they carry a route.
 */
export interface Breadcrumb {
  label: string
  to?: RouteLocationRaw
}

withDefaults(defineProps<{
  items?: Breadcrumb[]
}>(), {
  items: () => [],
})

const { t } = useI18n()
</script>

<style scoped>
.page-breadcrumbs-list {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-1);
  margin: 0;
  padding: 0;
  list-style: none;
  font-size: var(--text-small);
  color: var(--color-text-secondary);
}

.page-breadcrumbs-item {
  display: inline-flex;
  align-items: center;
  gap: var(--space-1);
  min-width: 0;
}

.page-breadcrumbs-link {
  color: var(--color-text-link);
  text-decoration: none;
  border-radius: var(--radius-sm);
}

.page-breadcrumbs-link:hover {
  text-decoration: underline;
}

.page-breadcrumbs-link:focus-visible {
  outline: 2px solid var(--color-focus-ring);
  outline-offset: 2px;
}

.page-breadcrumbs-current {
  color: var(--color-text-primary);
  overflow-wrap: anywhere;
}
</style>
