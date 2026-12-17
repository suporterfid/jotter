import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { nextTick } from 'vue'
import { useTheme } from './useTheme'

describe('useTheme', () => {
  beforeEach(() => {
    localStorage.clear()
    document.documentElement.removeAttribute('data-theme')
    document.head.innerHTML = '<meta name="theme-color" content="#FFFFFF">'
  })

  it('defaults to the persisted system preference and resolves it to a concrete theme', () => {
    const { preference, resolvedTheme } = useTheme()
    expect(preference.value).toBe('system')
    expect(['light', 'dark']).toContain(resolvedTheme.value)
  })

  it('setting mode to dark sets data-theme="dark" on <html>', async () => {
    const { preference } = useTheme()
    preference.value = 'dark'
    await nextTick()
    expect(document.documentElement.getAttribute('data-theme')).toBe('dark')
  })

  it('setting mode to light sets data-theme="light" on <html>', async () => {
    const { preference } = useTheme()
    preference.value = 'light'
    await nextTick()
    expect(document.documentElement.getAttribute('data-theme')).toBe('light')
  })

  it('updates the browser theme color when the resolved theme changes', async () => {
    const { preference } = useTheme()
    preference.value = 'dark'
    await nextTick()

    expect(document.querySelector('meta[name="theme-color"]')?.getAttribute('content')).toBe('#191919')
  })

  it('persists an explicit choice to localStorage', async () => {
    const { preference } = useTheme()
    preference.value = 'dark'
    await nextTick()
    expect(localStorage.getItem('jotter-theme')).toBe('dark')
  })

  it('persists system as an explicit preference', async () => {
    const { preference } = useTheme()
    preference.value = 'system'
    await nextTick()
    expect(localStorage.getItem('jotter-theme')).toBe('system')
  })

  describe('following the OS while the page is open (#507)', () => {
    let listeners: Array<(event: MediaQueryListEvent) => void>
    let matches: boolean
    const original = window.matchMedia

    beforeEach(() => {
      listeners = []
      matches = false
      window.matchMedia = vi.fn().mockImplementation(() => ({
        get matches() { return matches },
        addEventListener: (_: string, listener: (event: MediaQueryListEvent) => void) => listeners.push(listener),
        removeEventListener: (_: string, listener: (event: MediaQueryListEvent) => void) => {
          listeners = listeners.filter((l) => l !== listener)
        },
      })) as unknown as typeof window.matchMedia
    })

    afterEach(() => {
      window.matchMedia = original
    })

    function switchOs(dark: boolean) {
      matches = dark
      listeners.forEach((listener) => listener({ matches: dark } as MediaQueryListEvent))
    }

    it('switches data-theme and resolvedTheme when the OS switches under "system"', async () => {
      const { resolvedTheme } = useTheme()
      await nextTick()
      expect(document.documentElement.getAttribute('data-theme')).toBe('light')

      switchOs(true)
      await nextTick()
      expect(resolvedTheme.value).toBe('dark')
      expect(document.documentElement.getAttribute('data-theme')).toBe('dark')
      expect(document.querySelector('meta[name="theme-color"]')?.getAttribute('content')).toBe('#191919')

      switchOs(false)
      await nextTick()
      expect(document.documentElement.getAttribute('data-theme')).toBe('light')
    })

    it('keeps an explicit light or dark choice when the OS switches', async () => {
      const { preference, resolvedTheme } = useTheme()
      preference.value = 'light'
      await nextTick()

      switchOs(true)
      await nextTick()
      expect(resolvedTheme.value).toBe('light')
      expect(document.documentElement.getAttribute('data-theme')).toBe('light')
    })

    it('follows the OS again after going back to "system"', async () => {
      const { preference } = useTheme()
      preference.value = 'light'
      await nextTick()
      switchOs(true)
      preference.value = 'system'
      await nextTick()
      expect(document.documentElement.getAttribute('data-theme')).toBe('dark')
    })
  })
})
