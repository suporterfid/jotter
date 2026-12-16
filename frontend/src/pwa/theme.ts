export type AppTheme = 'light' | 'dark'

/** Visual theme presets; keep in step with `App\Support\Branding::THEMES`. */
export const BRAND_THEMES = ['jotter', 'ttai'] as const
export type BrandTheme = (typeof BRAND_THEMES)[number]
export const DEFAULT_BRAND_THEME: BrandTheme = 'jotter'

/** The light and dark canvas of each brand theme, used for browser chrome. */
const THEME_COLORS: Record<BrandTheme, Record<AppTheme, string>> = {
  jotter: { light: '#FFFFFF', dark: '#191919' },
  ttai: { light: '#FAFAF8', dark: '#1C1C1A' },
}

export function isBrandTheme(value: unknown): value is BrandTheme {
  return typeof value === 'string' && (BRAND_THEMES as readonly string[]).includes(value)
}

export function resolveThemeColor(theme: AppTheme, brandTheme: BrandTheme = DEFAULT_BRAND_THEME): string {
  return THEME_COLORS[brandTheme][theme]
}

function documentBrandTheme(documentLike: Document): BrandTheme {
  const value = documentLike.documentElement?.getAttribute('data-brand')
  return isBrandTheme(value) ? value : DEFAULT_BRAND_THEME
}

export function applyThemeColor(theme: AppTheme, documentLike: Document = document): void {
  documentLike
    .querySelector('meta[name="theme-color"]')
    ?.setAttribute('content', resolveThemeColor(theme, documentBrandTheme(documentLike)))
}
