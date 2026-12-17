import { computed, getCurrentScope, onScopeDispose, ref, watch } from 'vue'
import { applyThemeColor } from '../pwa/theme'

export type ThemePreference = 'system' | 'light' | 'dark'
type ResolvedTheme = Exclude<ThemePreference, 'system'>

const storageKey = 'jotter-theme'

function storedPreference(): ThemePreference {
  const value = localStorage.getItem(storageKey)
  return value === 'light' || value === 'dark' || value === 'system' ? value : 'system'
}

function systemQuery(): MediaQueryList | undefined {
  return window.matchMedia?.('(prefers-color-scheme: dark)')
}

/**
 * Keeps an explicit user preference separate from the resolved DOM theme.
 * `system` follows the OS, also when it switches while the page is open;
 * light and dark always win over it.
 */
export function useTheme() {
  const preference = ref<ThemePreference>(storedPreference())
  // matchMedia is not reactive: mirror it in a ref the change listener updates,
  // so `resolvedTheme` recomputes on an OS switch (#507).
  const query = systemQuery()
  const systemTheme = ref<ResolvedTheme>(query?.matches ? 'dark' : 'light')
  const resolvedTheme = computed<ResolvedTheme>(() => preference.value === 'system' ? systemTheme.value : preference.value)

  function applyTheme() {
    const theme = resolvedTheme.value
    document.documentElement.setAttribute('data-theme', theme)
    applyThemeColor(theme)
  }

  watch(preference, () => {
    localStorage.setItem(storageKey, preference.value)
  }, { immediate: true })

  watch(resolvedTheme, applyTheme, { immediate: true })

  const onSystemChange = (event: MediaQueryListEvent) => {
    systemTheme.value = event.matches ? 'dark' : 'light'
  }
  query?.addEventListener?.('change', onSystemChange)
  if (getCurrentScope()) {
    onScopeDispose(() => query?.removeEventListener?.('change', onSystemChange))
  }

  return { preference, resolvedTheme }
}
