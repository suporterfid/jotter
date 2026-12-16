<?php

namespace App\Support;

/**
 * Operator-facing branding for one installation. Every value has a default that
 * leaves a self-hosted Jotter exactly as before; a hosted operator overrides them
 * through environment variables only — never by forking the engine.
 */
final class Branding
{
    public const REPOSITORY_URL = 'https://github.com/suporterfid/jotter';

    /** The stock identity. */
    public const DEFAULT_THEME = 'jotter';

    /**
     * Visual theme presets the SPA ships (`frontend/src/styles/themes/`).
     * Each name is rendered as `data-brand` on the shell's `<html>` element.
     */
    public const THEMES = ['jotter', 'ttai'];

    /** Browser chrome (`theme-color`) per theme: the light and dark canvas. */
    public const THEME_COLORS = [
        'jotter' => ['light' => '#FFFFFF', 'dark' => '#191919'],
        'ttai' => ['light' => '#FAFAF8', 'dark' => '#1C1C1A'],
    ];

    /**
     * E-mail colors per theme. E-mail clients ignore stylesheets and web fonts,
     * so the templates inline these. `jotter` is the stock look, unchanged.
     */
    public const EMAIL_PALETTES = [
        'jotter' => [
            'page' => '#f4f4f2',
            'card' => '#ffffff',
            'border' => '#d9d7d3',
            'divider' => '#eeecea',
            'text' => '#252525',
            'muted' => '#5f5f5f',
            'action' => '#1a6dc1',
            'action_content' => '#ffffff',
            'card_radius' => '8px',
            'button_radius' => '6px',
            'font' => '-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif',
        ],
        'ttai' => [
            'page' => '#f5f5f3',
            'card' => '#ffffff',
            'border' => '#d3d3cf',
            'divider' => '#ededeb',
            'text' => '#1a1a18',
            'muted' => '#5f5f5c',
            'action' => '#3d5a80',
            'action_content' => '#ffffff',
            'card_radius' => '14px',
            'button_radius' => '6px',
            'font' => 'Open Sans,-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif',
        ],
    ];

    /**
     * OAuth consent and error page colors for non-default themes, as the
     * CSS variables of `resources/views/oauth/_layout.blade.php`. The stock
     * theme keeps the values written in that layout.
     */
    public const OAUTH_PALETTES = [
        'ttai' => [
            'light' => [
                'bg' => '#f5f5f3', 'card' => '#ffffff', 'text' => '#1a1a18', 'muted' => '#5f5f5c',
                'border' => '#d3d3cf', 'accent' => '#3d5a80', 'accent-content' => '#ffffff',
                'warn-bg' => '#f8ebdd', 'warn' => '#8a4d12', 'err' => '#a02828',
            ],
            'dark' => [
                'bg' => '#161615', 'card' => '#212120', 'text' => '#e8e8e5', 'muted' => '#a8a8a4',
                'border' => '#353533', 'accent' => '#6b8fbe', 'accent-content' => '#111111',
                'warn-bg' => '#3d2810', 'warn' => '#d9a066', 'err' => '#e07a7a',
            ],
        ],
    ];

    public function __construct(
        public readonly string $name,
        public readonly ?string $logoUrl,
        public readonly ?string $supportUrl,
        public readonly ?string $termsUrl,
        public readonly ?string $privacyUrl,
        public readonly bool $poweredBy,
        public readonly string $theme = self::DEFAULT_THEME,
    ) {}

    public static function configured(): self
    {
        $brand = (array) config('jotter.brand', []);

        return new self(
            name: self::stringOrNull($brand['name'] ?? null) ?? (string) config('app.name', 'Jotter'),
            logoUrl: self::stringOrNull($brand['logo_url'] ?? null),
            supportUrl: self::stringOrNull($brand['support_url'] ?? null),
            termsUrl: self::stringOrNull($brand['terms_url'] ?? null),
            privacyUrl: self::stringOrNull($brand['privacy_url'] ?? null),
            poweredBy: (bool) ($brand['powered_by'] ?? true),
            theme: self::themeOrDefault($brand['theme'] ?? null),
        );
    }

    /**
     * @return array{light: string, dark: string}
     */
    public function themeColors(): array
    {
        return self::THEME_COLORS[$this->theme];
    }

    /**
     * @return array<string, string>
     */
    public function emailPalette(): array
    {
        return self::EMAIL_PALETTES[$this->theme];
    }

    /**
     * @return array{light: array<string, string>, dark: array<string, string>}|null
     */
    public function oauthPalette(): ?array
    {
        return self::OAUTH_PALETTES[$this->theme] ?? null;
    }

    /** The PWA manifest the shell links: one static file per theme. */
    public function manifestPath(): string
    {
        return $this->theme === self::DEFAULT_THEME
            ? '/manifest.webmanifest'
            : '/manifest-'.$this->theme.'.webmanifest';
    }

    /**
     * @return array{name: string, logo_url: ?string, support_url: ?string, terms_url: ?string, privacy_url: ?string, powered_by: bool, powered_by_url: string, theme: string}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'logo_url' => $this->logoUrl,
            'support_url' => $this->supportUrl,
            'terms_url' => $this->termsUrl,
            'privacy_url' => $this->privacyUrl,
            'powered_by' => $this->poweredBy,
            'powered_by_url' => self::REPOSITORY_URL,
            'theme' => $this->theme,
        ];
    }

    private static function themeOrDefault(mixed $value): string
    {
        $theme = strtolower(self::stringOrNull($value) ?? '');

        return in_array($theme, self::THEMES, true) ? $theme : self::DEFAULT_THEME;
    }

    private static function stringOrNull(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
