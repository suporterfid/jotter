# Jotter visual identity

This is the implementation contract for Jotter's digital product UI and its static publishing pages. It follows the editorial, content-first character of the canonical identity specification without copying Notion assets, copy, icons, or trademarks.

## Principles

- Use semantic tokens only; components do not declare color literals.
- Keep reading surfaces calm, dense enough for work, and centered at a 720 px maximum measure.
- Support light, dark, and system preference from the first paint.
- Treat internationalization, RTL, keyboard access, zoom, and reduced motion as structural requirements.

## Theme and tokens

`frontend/src/styles/tokens.css` is the source of truth. Every `--color-*` token has matching light and dark values. Key foundations are:

| Token | Light | Dark |
|---|---:|---:|
| `--color-bg-canvas` | `#FFFFFF` | `#191919` |
| `--color-bg-surface` | `#F7F6F3` | `#202020` |
| `--color-bg-elevated` | `#FFFFFF` | `#252525` |
| `--color-text-primary` | `#252525` | `#F1F1EF` |
| `--color-action-primary` | `#1A6DC1` | `#529CCA` |
| `--color-focus-ring` | `#1A6DC1` | `#79B8E8` |

Status messages use their paired `*-fg`, `*-bg`, and `*-border` tokens. A status also requires text or another non-color cue. Primary action content uses `--color-action-primary-content`.

The user preference is persisted under `jotter-theme` as `system`, `light`, or `dark`. `system` follows `prefers-color-scheme`; both SPA shells and static pages resolve it before first paint. `color-scheme`, `prefers-reduced-motion`, and `forced-colors` are supported.

## Typography and layout

- UI/body: Inter with Noto script fallbacks.
- Editorial accent: Source Serif 4 with Noto Serif fallbacks.
- Code/data: IBM Plex Mono with Noto Sans Mono fallbacks.
- Font weights: 400, 500, 600, 700 only; assets are self-hosted and use `font-display: swap`.
- Use the canonical 4 px spacing scale, logical CSS properties, 2/4/6/8 px radii, and three reserved elevation levels.
- Controls preserve a 44 by 44 CSS px target. Focus is `2px solid var(--color-focus-ring)` with a 2 px offset.

The app provides a persistent/collapsible sidebar on larger screens and an overlay sidebar on small screens. Tables scroll within their own region. Actions wrap rather than clipping. Public pages and the editor use the 720 px reading measure; data views may expand when needed.

## Theme presets

An operator can re-skin the app without forking it: `JOTTER_BRAND_THEME` selects a preset (decision "Optional brand theme presets", 2026-12-16, in `docs/decisions.md`). The default, `jotter`, is the identity described above and changes nothing.

- The production shell renders `<html data-brand="…">` from the configuration before first paint, together with that preset's `theme-color`. The SPA reads `data.brand.theme` from `GET /api/auth/config` and keeps the attribute in step (the dev shell relies on this); when the config carries no theme, the attribute the shell rendered is kept.
- A preset lives in `frontend/src/styles/themes/<name>.css`, imported after `tokens.css`. Every selector is scoped to `:root[data-brand="<name>"]`. It overrides canonical tokens only (the compatibility aliases follow; a zero-specificity `:where()` rule may adjust element defaults), and its light and dark blocks each define every canonical `--color-*` token, so a preset never mixes with the stock palette. `scripts/check-design-tokens.sh` checks light/dark parity per preset.
- Adding a preset means: the CSS file, its name in `App\Support\Branding::THEMES` and `BRAND_THEMES` (`frontend/src/pwa/theme.ts`), its canvas colors in both theme-color maps and in the two shells' first-paint script, and a contrast test.

### `ttai`

Matches the TTAI dashboard (`suporterfid/ttai-platform`, `packages/ui/src/styles/globals.css` and `packages/ui/src/themes/tokens.ts`) while keeping Jotter's stack, components and logo.

| Token | Light | Dark |
|---|---:|---:|
| `--color-bg-canvas` | `#FAFAF8` | `#1C1C1A` |
| `--color-bg-surface` | `#F5F5F3` | `#161615` |
| `--color-bg-elevated` | `#FFFFFF` | `#212120` |
| `--color-text-primary` | `#1A1A18` | `#E8E8E5` |
| `--color-action-primary` | `#3D5A80` | `#6B8FBE` |
| `--color-focus-ring` | `#3D5A80` | `#8AA8D0` |

- Type: Open Sans (self-hosted `@fontsource-variable/open-sans`, used at 400–700) for UI and editorial text; IBM Plex Mono stays for code. Browsers download Open Sans only while this preset is active.
- Buttons, inputs, selects and text areas inherit the page font (zero-specificity rule, so component fonts such as monospace inputs still win).
- Shape: radii 4/6/10/14 px (`inline`/`sm`/`md`/`lg`); shadows tinted blue-grey, heavier in dark mode. Motion and focus ring are already identical.
- Contrast: `frontend/tests/styles/ttai-theme.spec.ts` requires 4.5:1 for primary, secondary and link text on every background, for primary-action content on its three states, and for each status text on its own background and on the canvas; 3:1 for strong borders and the focus ring. TTAI's own muted grey (`#6B6B68` light, `#888885` dark) and dark-mode status hues were darkened or lightened where they fell short; TTAI's amber accent is not used: it reaches only 3.43:1 on white, and the TTAI dashboard itself never applies it (its highlights use the warning palette, as Jotter does), so the preset has no `--color-accent-*` token.
- Outside the SPA (one source of values: `App\Support\Branding`, checked against `ttai.css` by `tests/Feature/BrandThemeSurfacesTest.php`):
  - **Published pages and shared notes**: `page.blade.php` renders `data-brand` and the preset's `theme-color`; `publish.css` carries a `ttai` color block and the preset's radii, and headings use the UI face. They keep **Inter**: public pages do not use Open Sans (decision above).
  - **OAuth consent and error pages**: `Branding::OAUTH_PALETTES` overrides the layout's CSS variables, light and dark.
  - **E-mails**: `Branding::EMAIL_PALETTES` inlines page, card, border, text and button colors (e-mail clients ignore stylesheets); the font stack starts with Open Sans where the reader has it installed.
  - **Offline page**: static and cached, so the SPA stores the preset under `localStorage['jotter-brand-theme']` and `offline.html` reads it.
  - **PWA manifest**: one static file per preset (`manifest-ttai.webmanifest`); the shell links the one for the configured theme, and the release image ships it.
  - **PDF export** stays black on white on purpose: it is print output.
- Layout patterns (TTAI's design-system components, rebuilt in Vue on the shared tokens, so the stock theme uses them too):
  - **Active sidebar item**: `--color-nav-active-bg` / `--color-nav-active-fg` (note list and note tree). Stock keeps the 20% action tint; `ttai` uses its soft navy (`#D0DAE8` / `#1E3A60` light, `#1E2C3D` / `#86A6D0` dark), checked at 4.5:1.
  - **`components/ds/StatusBadge.vue`**: pill with `status` `success`, `warning`, `danger`, `info` or `neutral`, colored by the status tokens; the slot text is the label. Used by Administration → Storage.
  - **`components/ds/StatCard.vue`**: label, value (a missing value shows `—`, zero shows `0`), optional hint, `loading`. Used by the workspace analytics summary.
  - **`components/ds/PageBreadcrumbs.vue`** and `PageLayout.vue`: optional `breadcrumbs` (last crumb is the current page, `aria-current="page"`), `description` and an `actions` slot. Without them the header is unchanged.

## Internationalization and RTL

All interface copy uses i18n message keys. Locale changes synchronize `html[lang]`; Arabic and Hebrew locales set `html[dir="rtl"]`. New layout code must use logical inline/block properties and mirror only directional icons. Allow at least 30% text expansion (2x for short controls), locale-aware pluralization, dates, numbers, sorting, and autonym language names. Do not apply Latin letter-spacing or per-character wrappers to Arabic, Hebrew, CJK, Thai, or Devanagari content.

## Public publishing

`resources/views/publish/page.blade.php` and `publish.css` form an offline static contract. Generated pages carry theme bootstrap, canonical theme tokens, keyboard focus, reduced motion, forced-colors behavior, and self-hosted Inter. No public page may reintroduce the legacy black/purple/Open Sans surface; the opt-in `ttai` preset's Open Sans applies to the app only.

## Governance and verification

Run `bash scripts/check-design-tokens.sh` after styling changes. It enforces no raw component color literals, no palette-token leakage, no external font CDN, visible focus, and light/dark token parity. Add a token to both themes and its intended foreground pairing before use.

Before release, verify light/dark/system, 200% zoom, keyboard focus, forced colors, reduced motion, long labels, mixed direction text, CJK wrapping, pseudo-locales `en-XA` and `ar-XB`, static published pages, and browser-based accessibility checks.
