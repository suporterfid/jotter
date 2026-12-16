<template>
  <div ref="rootRef" class="user-menu" @keydown.escape.stop="closeMenu(true)">
    <button
      ref="triggerRef"
      type="button"
      class="user-menu-trigger"
      data-testid="user-menu-btn"
      aria-haspopup="menu"
      :aria-expanded="isOpen"
      :aria-controls="menuId"
      :aria-label="t('userMenu.open', { name: user.name })"
      @click="toggleMenu"
      @keydown.down.prevent="openMenu(0)"
      @keydown.up.prevent="openMenu(-1)"
    >
      <span class="user-badge" data-testid="user-profile">
        <span class="user-name">{{ user.name }}</span>
        <span class="user-email">{{ user.email }}</span>
      </span>
      <svg class="user-menu-caret" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
        <polyline points="18 15 12 9 6 15"></polyline>
      </svg>
    </button>

    <div
      v-if="isOpen"
      :id="menuId"
      ref="menuRef"
      class="user-menu-list"
      role="menu"
      data-testid="user-menu"
      :aria-label="t('userMenu.label')"
      @keydown.down.prevent="moveFocus(1)"
      @keydown.up.prevent="moveFocus(-1)"
      @keydown.home.prevent="focusItem(0)"
      @keydown.end.prevent="focusItem(-1)"
      @keydown.tab="closeMenu(false)"
    >
      <div class="user-menu-header" role="presentation">
        <span class="user-name">{{ user.name }}</span>
        <span class="user-email">{{ user.email }}</span>
      </div>
      <button
        v-if="isLocalAuth"
        type="button"
        role="menuitem"
        class="user-menu-item"
        data-testid="profile-btn"
        @click="choose('open-profile')"
      >{{ t('userMenu.profile') }}</button>
      <button
        v-if="isLocalAuth"
        type="button"
        role="menuitem"
        class="user-menu-item"
        data-testid="change-password-btn"
        @click="choose('open-change-password')"
      >{{ t('userMenu.changePassword') }}</button>
      <button
        type="button"
        role="menuitem"
        class="user-menu-item"
        data-testid="connected-apps-btn"
        @click="choose('open-connected-apps')"
      >{{ t('userMenu.connectedApps') }}</button>
      <button
        type="button"
        role="menuitem"
        class="user-menu-item"
        data-testid="notification-preferences-btn"
        @click="choose('open-notification-preferences')"
      >{{ t('userMenu.notifications') }}</button>
      <div class="user-menu-separator" role="separator"></div>
      <button
        type="button"
        role="menuitem"
        class="user-menu-item user-menu-item-danger"
        data-testid="logout-btn"
        @click="choose('logout')"
      >{{ t('userMenu.signOut') }}</button>
    </div>
  </div>
</template>

<script setup lang="ts">
import { ref, computed, nextTick, onBeforeUnmount, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import type { AuthUser } from '../services/types'

type UserMenuAction =
  | 'open-profile'
  | 'open-change-password'
  | 'open-connected-apps'
  | 'open-notification-preferences'
  | 'logout'

const props = defineProps<{
  user: AuthUser
  authProvider?: string | null
}>()

const emit = defineEmits<{
  (e: 'open-profile'): void
  (e: 'open-change-password'): void
  (e: 'open-connected-apps'): void
  (e: 'open-notification-preferences'): void
  (e: 'logout'): void
}>()

const { t } = useI18n()

const menuId = `user-menu-${useId()}`
const isOpen = ref(false)
const rootRef = ref<HTMLElement | null>(null)
const triggerRef = ref<HTMLButtonElement | null>(null)
const menuRef = ref<HTMLElement | null>(null)

const isLocalAuth = computed(() => props.authProvider === 'local')

function menuItems(): HTMLButtonElement[] {
  return Array.from(menuRef.value?.querySelectorAll<HTMLButtonElement>('[role="menuitem"]') ?? [])
}

function focusItem(index: number) {
  const items = menuItems()
  if (items.length === 0) return
  const target = index < 0 ? items[items.length + index] : items[Math.min(index, items.length - 1)]
  target?.focus()
}

function moveFocus(step: number) {
  const items = menuItems()
  if (items.length === 0) return
  const current = items.indexOf(document.activeElement as HTMLButtonElement)
  const next = current === -1 ? 0 : (current + step + items.length) % items.length
  items[next].focus()
}

function handleOutsidePointer(event: PointerEvent) {
  if (rootRef.value && !rootRef.value.contains(event.target as Node)) closeMenu(false)
}

async function openMenu(focusIndex: number | null = null) {
  if (!isOpen.value) {
    isOpen.value = true
    document.addEventListener('pointerdown', handleOutsidePointer)
  }
  if (focusIndex === null) return
  await nextTick()
  focusItem(focusIndex)
}

function closeMenu(returnFocus: boolean) {
  if (!isOpen.value) return
  isOpen.value = false
  document.removeEventListener('pointerdown', handleOutsidePointer)
  if (returnFocus) triggerRef.value?.focus()
}

function toggleMenu() {
  if (isOpen.value) closeMenu(false)
  else void openMenu()
}

function choose(action: UserMenuAction) {
  closeMenu(false)
  switch (action) {
    case 'open-profile': emit('open-profile'); break
    case 'open-change-password': emit('open-change-password'); break
    case 'open-connected-apps': emit('open-connected-apps'); break
    case 'open-notification-preferences': emit('open-notification-preferences'); break
    case 'logout': emit('logout'); break
  }
}

onBeforeUnmount(() => {
  document.removeEventListener('pointerdown', handleOutsidePointer)
})
</script>

<style scoped>
.user-menu {
  position: relative;
  flex: 1 1 auto;
  min-inline-size: 0;
}

.user-menu-trigger {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  inline-size: 100%;
  min-block-size: 40px;
  padding: var(--space-1) var(--space-2);
  border: none;
  border-radius: var(--radius-sm);
  background: transparent;
  color: var(--color-text);
  text-align: start;
  cursor: pointer;
  transition: background-color var(--duration-fast) var(--ease-standard);
}

.user-menu-trigger:hover,
.user-menu-trigger[aria-expanded='true'] {
  background: var(--color-hover);
}

.user-menu-caret {
  flex: none;
  color: var(--color-text-muted);
}

.user-badge,
.user-menu-header {
  display: flex;
  flex-direction: column;
  min-inline-size: 0;
  flex: 1 1 auto;
}

.user-name {
  font-size: 0.875rem;
  font-weight: 600;
  color: var(--color-text);
  white-space: nowrap;
  text-overflow: ellipsis;
  overflow: hidden;
}

.user-email {
  font-size: 0.75rem;
  color: var(--color-text-muted);
  white-space: nowrap;
  text-overflow: ellipsis;
  overflow: hidden;
}

.user-menu-list {
  position: absolute;
  inset-block-end: calc(100% + var(--space-1));
  inset-inline-start: 0;
  inline-size: max(100%, 220px);
  max-inline-size: calc(100vw - 2 * var(--space-2));
  z-index: var(--layer-modal, 50);
  display: flex;
  flex-direction: column;
  padding: var(--space-1);
  background: var(--color-surface);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md, var(--radius-sm));
  box-shadow: 0 8px 24px color-mix(in srgb, black 18%, transparent);
}

.user-menu-header {
  padding: var(--space-2);
  border-block-end: 1px solid var(--color-border);
  margin-block-end: var(--space-1);
}

.user-menu-item {
  display: flex;
  align-items: center;
  min-block-size: 40px;
  padding: var(--space-1) var(--space-2);
  border: none;
  border-radius: var(--radius-sm);
  background: transparent;
  color: var(--color-text);
  font-size: 0.875rem;
  text-align: start;
  cursor: pointer;
}

.user-menu-item:hover,
.user-menu-item:focus-visible {
  background: var(--color-hover);
}

.user-menu-item-danger {
  color: var(--color-status-danger);
}

.user-menu-item-danger:hover,
.user-menu-item-danger:focus-visible {
  background: color-mix(in srgb, var(--color-status-danger) 12%, transparent);
}

.user-menu-separator {
  block-size: 1px;
  margin-block: var(--space-1);
  background: var(--color-border);
}
</style>
