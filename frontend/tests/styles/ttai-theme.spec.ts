import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'

const tokensCss = readFileSync(join(process.cwd(), 'src/styles/tokens.css'), 'utf8')
const ttaiCss = readFileSync(join(process.cwd(), 'src/styles/themes/ttai.css'), 'utf8')
const fontsCss = readFileSync(join(process.cwd(), 'src/styles/fonts.css'), 'utf8')
const mainTs = readFileSync(join(process.cwd(), 'src/main.ts'), 'utf8')

type Mode = 'light' | 'dark'

function block(css: string, selector: string): string {
  const escaped = selector.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
  return css.match(new RegExp(`${escaped}\\s*\\{([\\s\\S]*?)\\n\\}`, 'm'))?.[1] ?? ''
}

function declarations(body: string): Map<string, string> {
  const result = new Map<string, string>()
  for (const match of body.matchAll(/(--[a-z0-9-]+)\s*:\s*([^;]+);/g)) result.set(match[1], match[2].trim())
  return result
}

/** The canonical color tokens: the ones tokens.css gives a literal value, not an alias. */
function canonicalColorTokens(mode: Mode): string[] {
  return [...declarations(block(tokensCss, `:root[data-theme="${mode}"]`))]
    .filter(([name, value]) => name.startsWith('--color-') && !value.startsWith('var('))
    .map(([name]) => name)
}

function ttaiTokens(mode: Mode): Map<string, string> {
  return declarations(block(ttaiCss, `:root[data-brand="ttai"][data-theme="${mode}"]`))
}

function channel(value: number): number {
  const c = value / 255
  return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4
}

function luminance(hex: string): number {
  const clean = hex.replace('#', '')
  const [r, g, b] = [0, 2, 4].map((i) => parseInt(clean.slice(i, i + 2), 16))
  return 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b)
}

function contrast(a: string, b: string): number {
  const [high, low] = [luminance(a), luminance(b)].sort((x, y) => y - x)
  return (high + 0.05) / (low + 0.05)
}

const backgrounds = ['--color-bg-canvas', '--color-bg-surface', '--color-bg-elevated', '--color-bg-hover', '--color-bg-selected']
const textTokens = ['--color-text-primary', '--color-text-secondary', '--color-text-link']
const statuses = ['success', 'warning', 'danger', 'info']

describe.each<Mode>(['light', 'dark'])('TTAI theme preset (%s)', (mode) => {
  const tokens = ttaiTokens(mode)
  const value = (name: string) => {
    const found = tokens.get(name)
    if (!found) throw new Error(`${name} is not defined in the ${mode} block of ttai.css`)
    return found
  }

  it('overrides every canonical color token, so it never mixes with the stock palette', () => {
    const canonical = canonicalColorTokens(mode)
    expect(canonical.length).toBeGreaterThan(20)
    expect(canonical.filter((name) => !tokens.has(name))).toEqual([])
  })

  it.each(textTokens.flatMap((text) => backgrounds.map((bg) => [text, bg])))('%s on %s meets 4.5:1', (text, bg) => {
    expect(contrast(value(text), value(bg))).toBeGreaterThanOrEqual(4.5)
  })

  it.each(['--color-action-primary', '--color-action-primary-hover', '--color-action-primary-active'])(
    'primary action content on %s meets 4.5:1',
    (action) => {
      expect(contrast(value('--color-action-primary-content'), value(action))).toBeGreaterThanOrEqual(4.5)
    },
  )

  it('active sidebar item text meets 4.5:1 on its soft background', () => {
    expect(contrast(value('--color-nav-active-fg'), value('--color-nav-active-bg'))).toBeGreaterThanOrEqual(4.5)
  })

  it.each(statuses)('%s status text meets 4.5:1 on its own background and on the canvas', (status) => {
    expect(contrast(value(`--color-${status}-fg`), value(`--color-${status}-bg`))).toBeGreaterThanOrEqual(4.5)
    expect(contrast(value(`--color-${status}-fg`), value('--color-bg-canvas'))).toBeGreaterThanOrEqual(4.5)
  })

  it.each(['--color-border-strong', '--color-focus-ring'])('%s meets 3:1 against the canvas and the surface', (token) => {
    expect(contrast(value(token), value('--color-bg-canvas'))).toBeGreaterThanOrEqual(3)
    expect(contrast(value(token), value('--color-bg-surface'))).toBeGreaterThanOrEqual(3)
  })
})

describe('TTAI theme preset scope and assets', () => {
  it('only applies under <html data-brand="ttai">', () => {
    const withoutComments = ttaiCss.replace(/\/\*[\s\S]*?\*\//g, '')
    const selectors = [...withoutComments.matchAll(/([^{}]+)\{/g)].map((match) => match[1].trim())
    expect(selectors.length).toBeGreaterThan(0)
    for (const selector of selectors) {
      expect(selector.startsWith(':root[data-brand="ttai"]') || selector.startsWith(':where(:root[data-brand="ttai"])')).toBe(true)
    }
  })

  it('loads after the stock tokens so its overrides win', () => {
    expect(mainTs.indexOf("'./styles/themes/ttai.css'")).toBeGreaterThan(mainTs.indexOf("'./styles/tokens.css'"))
  })

  it('self-hosts Open Sans and uses it for the interface', () => {
    expect(fontsCss).toContain('@fontsource-variable/open-sans/wght.css')
    expect(block(ttaiCss, ':root[data-brand="ttai"]')).toContain('--font-ui: "Open Sans Variable"')
  })

  it('keeps the stock canvas colors the shells and PWA chrome rely on', () => {
    expect(ttaiTokens('light').get('--color-bg-canvas')).toBe('#FAFAF8')
    expect(ttaiTokens('dark').get('--color-bg-canvas')).toBe('#1C1C1A')
  })
})
