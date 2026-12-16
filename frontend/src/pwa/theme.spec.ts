import { beforeEach, describe, expect, it } from 'vitest'
import { applyThemeColor, resolveThemeColor } from './theme'

describe('PWA theme color', () => {
  beforeEach(() => {
    document.head.innerHTML = '<meta name="theme-color" content="#FFFFFF">'
    document.documentElement.removeAttribute('data-brand')
  })

  it('maps the canonical light and dark canvas colors', () => {
    expect(resolveThemeColor('light')).toBe('#FFFFFF')
    expect(resolveThemeColor('dark')).toBe('#191919')
  })

  it('maps the TTAI theme preset canvas colors', () => {
    expect(resolveThemeColor('light', 'ttai')).toBe('#FAFAF8')
    expect(resolveThemeColor('dark', 'ttai')).toBe('#1C1C1A')
  })

  it('follows the brand theme on <html> and ignores unknown values', () => {
    document.documentElement.setAttribute('data-brand', 'ttai')
    applyThemeColor('dark')
    expect(document.querySelector('meta[name="theme-color"]')?.getAttribute('content')).toBe('#1C1C1A')

    document.documentElement.setAttribute('data-brand', 'unknown')
    applyThemeColor('dark')
    expect(document.querySelector('meta[name="theme-color"]')?.getAttribute('content')).toBe('#191919')
  })

  it('updates the existing theme-color meta element without duplicating it', () => {
    applyThemeColor('dark')
    applyThemeColor('light')

    expect(document.querySelectorAll('meta[name="theme-color"]')).toHaveLength(1)
    expect(document.querySelector('meta[name="theme-color"]')?.getAttribute('content')).toBe('#FFFFFF')
  })

  it('does nothing when the shell has no theme-color meta element', () => {
    document.head.innerHTML = ''

    expect(() => applyThemeColor('dark')).not.toThrow()
    expect(document.head.innerHTML).toBe('')
  })
})
