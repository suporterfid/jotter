import { reactive, readonly } from 'vue'
import { applyThemeColor, DEFAULT_BRAND_THEME, isBrandTheme, type BrandTheme } from '../pwa/theme'

/**
 * Operator branding delivered by GET /api/auth/config. Defaults reproduce the
 * stock Jotter identity so a self-hosted install renders exactly as before the
 * config request resolves (or if it fails).
 */
export interface BrandConfig {
  name: string
  logo_url: string | null
  support_url: string | null
  terms_url: string | null
  privacy_url: string | null
  powered_by: boolean
  powered_by_url: string
  /** Visual theme preset, rendered as `data-brand` on `<html>`. */
  theme: BrandTheme
}

export const DEFAULT_BRAND: BrandConfig = {
  name: 'Jotter',
  logo_url: null,
  support_url: null,
  terms_url: null,
  privacy_url: null,
  powered_by: true,
  powered_by_url: 'https://github.com/suporterfid/jotter',
  theme: DEFAULT_BRAND_THEME,
}

/** localStorage key read by the static offline page. */
export const BRAND_THEME_STORAGE_KEY = 'jotter-brand-theme'

const state = reactive<BrandConfig>({ ...DEFAULT_BRAND })

export const brand = readonly(state)

export function setBrand(config: Partial<BrandConfig> | null | undefined): void {
  Object.assign(state, DEFAULT_BRAND, config ?? {})
  if (!state.name || !state.name.trim()) state.name = DEFAULT_BRAND.name
  // No theme in the config (request failed, or an older backend): keep the one
  // the production shell rendered, which comes from the same configuration.
  const theme = config?.theme
  state.theme = isBrandTheme(theme) ? theme : shellBrandTheme()
  applyBrandTheme(state.theme)
}

function shellBrandTheme(): BrandTheme {
  if (typeof document === 'undefined') return DEFAULT_BRAND_THEME
  const value = document.documentElement.getAttribute('data-brand')
  return isBrandTheme(value) ? value : DEFAULT_BRAND_THEME
}

/**
 * Puts the theme preset on `<html>` so `styles/themes/*.css` apply. The
 * production shell already renders it before first paint; this keeps the dev
 * shell and later config changes in step, and refreshes the browser chrome.
 */
function applyBrandTheme(theme: BrandTheme): void {
  if (typeof document === 'undefined') return
  const root = document.documentElement
  if (root.getAttribute('data-brand') !== theme) root.setAttribute('data-brand', theme)
  // The cached offline page (public/offline.html) reads this to match the app.
  try {
    if (theme === DEFAULT_BRAND_THEME) localStorage.removeItem(BRAND_THEME_STORAGE_KEY)
    else localStorage.setItem(BRAND_THEME_STORAGE_KEY, theme)
  } catch {
    // Storage may be unavailable (private mode); the offline page then uses the stock look.
  }
  applyThemeColor(root.getAttribute('data-theme') === 'dark' ? 'dark' : 'light')
}

export function resetBrand(): void {
  setBrand(null)
}

/** Links shown in footers: only the configured ones, in a stable order. */
export function brandLinks(config: BrandConfig = state): Array<{ key: 'terms' | 'privacy' | 'support'; href: string }> {
  const entries: Array<{ key: 'terms' | 'privacy' | 'support'; href: string | null }> = [
    { key: 'terms', href: config.terms_url },
    { key: 'privacy', href: config.privacy_url },
    { key: 'support', href: config.support_url },
  ]
  return entries.filter((entry): entry is { key: 'terms' | 'privacy' | 'support'; href: string } => !!entry.href)
}
