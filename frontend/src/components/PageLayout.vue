<template>
  <section class="page-layout" data-testid="page-layout" :aria-labelledby="headingId">
    <header class="page-header">
      <button type="button" class="page-back" data-testid="page-back" @click="goBack">
        <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
          <polyline points="15 18 9 12 15 6"></polyline>
        </svg>
        <span>{{ t('page.back') }}</span>
      </button>
      <PageBreadcrumbs :items="breadcrumbs" />
      <div class="page-title-row">
        <div class="page-title-text">
          <h1 :id="headingId" ref="headingRef" class="page-title" tabindex="-1" data-testid="page-title">{{ title }}</h1>
          <p v-if="description" class="page-description" data-testid="page-description">{{ description }}</p>
        </div>
        <div v-if="$slots.actions" class="page-actions" data-testid="page-actions">
          <slot name="actions" />
        </div>
      </div>
    </header>

    <div class="page-body" :class="{ 'has-sections': sections.length > 0 }">
      <nav v-if="sections.length > 0" class="page-sections" :aria-label="t('page.sections')">
        <ul class="page-section-links">
          <li v-for="section in sections" :key="section.name">
            <RouterLink
              :to="{ name: section.name }"
              class="page-section-link"
              :data-testid="`page-section-${section.name}`"
            >{{ section.label }}<span
              v-if="section.badge"
              class="page-section-badge"
              :data-testid="`page-section-badge-${section.name}`"
              :aria-label="t('page.sectionBadge', { count: section.badge })"
            >{{ section.badge }}</span></RouterLink>
          </li>
        </ul>
        <label class="page-section-select-label">
          <span class="visually-hidden">{{ t('page.sections') }}</span>
          <select
            class="page-section-select"
            data-testid="page-section-select"
            :value="activeSection"
            @change="onSelectSection"
          >
            <option v-for="section in sections" :key="section.name" :value="section.name">{{ section.badge ? `${section.label} (${section.badge})` : section.label }}</option>
          </select>
        </label>
      </nav>

      <div class="page-content" data-testid="page-content">
        <slot />
      </div>
    </div>
  </section>
</template>

<script setup lang="ts">
import { computed, nextTick, onMounted, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { brand } from '../services/brand'
import PageBreadcrumbs, { type Breadcrumb } from './ds/PageBreadcrumbs.vue'

/**
 * Shared shell for routed pages (modals-to-pages, #480): back button, a
 * focusable h1, optional section navigation, and the page's own scroll area.
 * Breadcrumbs, a description and an actions slot are optional; without them
 * the header is just the back button and the title.
 * On every navigation it moves focus to the h1 and updates document.title.
 */
export interface PageSection {
  /** Route name of the section. */
  name: string
  label: string
  /** A count shown next to the label, such as requests waiting for a decision. */
  badge?: number
}

const props = withDefaults(defineProps<{
  title: string
  sections?: PageSection[]
  breadcrumbs?: Breadcrumb[]
  description?: string
}>(), {
  sections: () => [],
  breadcrumbs: () => [],
  description: '',
})

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const headingId = `page-title-${useId()}`
const headingRef = ref<HTMLHeadingElement | null>(null)

const activeSection = computed(() => {
  const matched = props.sections.find(section => route.matched.some(record => record.name === section.name))
  return matched?.name ?? props.sections[0]?.name ?? ''
})

function onSelectSection(event: Event) {
  const name = (event.target as HTMLSelectElement).value
  if (name && name !== activeSection.value) void router.push({ name })
}

function goBack() {
  void router.push({ name: 'workspace' })
}

function updateTitle() {
  const section = props.sections.find(s => s.name === activeSection.value)
  const parts = [section && section.label !== props.title ? section.label : null, props.title, brand.name].filter(Boolean)
  document.title = parts.join(' · ')
}

function announce() {
  updateTitle()
  void nextTick(() => headingRef.value?.focus())
}

onMounted(announce)
watch(() => route.fullPath, announce)
// Sections can arrive after the page (Administration › Storage waits for the
// storage config): keep the tab title right without moving focus again.
watch(() => [props.title, activeSection.value, props.sections.map(s => s.label).join('|')], updateTitle)
</script>

<style scoped>
.page-layout {
  flex: 1;
  min-height: 0;
  overflow-y: auto;
  display: flex;
  flex-direction: column;
  background: var(--color-bg-canvas);
  color: var(--color-text-primary);
}

.page-header {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: var(--space-2);
  padding: var(--space-6) var(--space-8) var(--space-4);
}

.page-back {
  display: inline-flex;
  align-items: center;
  gap: var(--space-1);
  min-height: 44px;
  padding: 0 var(--space-3);
  border: var(--border-width-default) solid var(--color-border-default);
  border-radius: var(--radius-md);
  background: var(--color-bg-surface);
  color: var(--color-text-primary);
  font: inherit;
  cursor: pointer;
}

.page-back:hover {
  background: var(--color-bg-hover);
}

.page-back:focus-visible,
.page-section-link:focus-visible,
.page-section-select:focus-visible {
  outline: 2px solid var(--color-focus-ring);
  outline-offset: 2px;
}

.page-title-row {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  justify-content: space-between;
  gap: var(--space-3) var(--space-4);
  width: 100%;
}

.page-title-text {
  display: flex;
  flex-direction: column;
  gap: var(--space-1);
  min-width: 0;
}

.page-description {
  margin: 0;
  max-width: 70ch;
  color: var(--color-text-secondary);
}

.page-actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.page-title {
  margin: 0;
  font-size: var(--text-h1);
  line-height: var(--leading-title);
}

.page-title:focus {
  outline: none; /* a11y-ok: the heading takes programmatic focus on navigation (tabindex="-1"); it is not a keyboard stop */
}

.page-body {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-6);
  padding: 0 var(--space-8) var(--space-8);
}

.page-body.has-sections {
  grid-template-columns: 220px minmax(0, 1fr);
}

.page-content {
  max-width: 960px;
  min-width: 0;
}

.page-section-links {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: var(--space-1);
}

.page-section-link {
  display: flex;
  align-items: center;
  min-height: 44px;
  padding: 0 var(--space-3);
  border-radius: var(--radius-md);
  color: var(--color-text-primary);
  text-decoration: none;
}

.page-section-badge {
  display: inline-block;
  min-width: 1.25rem;
  margin-left: var(--space-2);
  padding: 0 var(--space-1);
  border-radius: var(--radius-pill);
  font-size: var(--text-caption);
  text-align: center;
  color: var(--color-warning-fg);
  background: var(--color-warning-bg);
  border: var(--border-width-default) solid var(--color-warning-border);
}

.page-section-link:hover {
  background: var(--color-bg-hover);
}

.page-section-link.router-link-active {
  background: var(--color-bg-selected);
  font-weight: 600;
}

.page-section-select-label {
  display: none;
}

.page-section-select {
  width: 100%;
  min-height: 44px;
  padding: 0 var(--space-3);
  border: var(--border-width-default) solid var(--color-border-default);
  border-radius: var(--radius-md);
  background: var(--color-bg-surface);
  color: var(--color-text-primary);
  font: inherit;
  font-size: 16px;
}

.visually-hidden {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip: rect(0 0 0 0);
  white-space: nowrap;
}

@media (max-width: 1023px) {
  .page-body.has-sections {
    grid-template-columns: minmax(0, 1fr);
  }

  .page-section-links {
    flex-direction: row;
    flex-wrap: wrap;
  }
}

@media (max-width: 768px) {
  /* Room for the fixed 44 px menu button in the top-left corner. */
  .page-header {
    padding: var(--space-4) var(--space-4) var(--space-3) calc(44px + var(--space-6));
  }

  .page-body {
    padding: 0 var(--space-4) var(--space-6);
  }

  .page-section-links {
    display: none;
  }

  .page-section-select-label {
    display: block;
  }
}
</style>
