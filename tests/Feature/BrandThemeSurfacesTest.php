<?php

namespace Tests\Feature;

use App\Support\Branding;
use Tests\TestCase;

/**
 * The theme preset (JOTTER_BRAND_THEME) outside the SPA: e-mails, OAuth pages,
 * published pages, the PWA manifest and the static offline page.
 */
final class BrandThemeSurfacesTest extends TestCase
{
    public function test_emails_keep_the_stock_colors_by_default(): void
    {
        $html = (string) $this->blade('<x-mail-layout locale="en" subject="Hello">Body</x-mail-layout>');

        $this->assertStringContainsString('background:#f4f4f2;', $html);
        $this->assertStringContainsString('border:1px solid #d9d7d3;border-radius:8px;', $html);
        $this->assertStringNotContainsString('#3d5a80', $html);
    }

    public function test_emails_use_the_ttai_palette_and_button_color(): void
    {
        config(['jotter.brand' => ['theme' => 'ttai']]);

        $layout = (string) $this->blade('<x-mail-layout locale="en" subject="Hello">Body</x-mail-layout>');
        $this->assertStringContainsString('background:#f5f5f3;', $layout);
        $this->assertStringContainsString('border-radius:14px;', $layout);
        $this->assertStringContainsString('font-family:Open Sans,', $layout);

        $button = (string) $this->view('emails.password-reset', [
            'locale' => 'en',
            'subject' => 'Reset',
            'recipient' => (object) ['name' => 'Ana'],
            'brand' => Branding::configured(),
            'loginUrl' => 'https://jotter.example.com/',
        ]);
        $this->assertStringContainsString('background:#3d5a80;color:#ffffff;border-radius:6px;', $button);
        $this->assertStringNotContainsString('#1a6dc1', $button);
    }

    public function test_oauth_pages_add_the_ttai_palette_only_when_selected(): void
    {
        $stock = (string) $this->view('oauth.error', ['brand' => Branding::configured(), 'message' => 'Nope']);
        $this->assertStringNotContainsString('--accent: #3d5a80', $stock);
        $this->assertStringContainsString('--accent: #6d4aff', $stock);

        config(['jotter.brand' => ['theme' => 'ttai']]);
        $ttai = (string) $this->view('oauth.error', ['brand' => Branding::configured(), 'message' => 'Nope']);
        $this->assertStringContainsString('--accent: #3d5a80;', $ttai);
        $this->assertStringContainsString('--accent: #6b8fbe;', $ttai);
        $this->assertStringContainsString('--accent-content: #111111;', $ttai);
    }

    public function test_app_shell_links_the_manifest_of_the_theme(): void
    {
        $this->assertStringContainsString('<link rel="manifest" href="/manifest.webmanifest">', $this->get('/')->getContent());

        config(['jotter.brand' => ['theme' => 'ttai']]);
        $this->assertStringContainsString('<link rel="manifest" href="/manifest-ttai.webmanifest">', $this->get('/')->getContent());
    }

    public function test_published_pages_carry_the_theme_and_its_stylesheet_block(): void
    {
        config(['jotter.brand' => ['theme' => 'ttai']]);

        $html = (string) $this->view('publish.page', [
            'locale' => 'en',
            'direction' => 'ltr',
            'title' => 'Note',
            'html' => '<p>Body</p>',
            'assetPrefix' => '',
            'themeLabels' => ['preference' => 'Theme', 'system' => 'System', 'light' => 'Light', 'dark' => 'Dark'],
        ]);
        $this->assertStringContainsString('data-brand="ttai"', $html);
        $this->assertStringContainsString('<meta name="theme-color" content="#FAFAF8">', $html);

        $css = file_get_contents(resource_path('views/publish/publish.css'));
        $this->assertStringContainsString(':root[data-brand="ttai"][data-theme="light"]', $css);
        $this->assertStringContainsString(':root[data-brand="ttai"][data-theme="dark"]', $css);
        $this->assertStringNotContainsString('Open Sans', $css, 'Public pages keep Inter (docs/decisions.md).');

        $script = file_get_contents(resource_path('views/publish/publish-theme.js'));
        $this->assertStringContainsString("'#FAFAF8'", $script);
        $this->assertStringContainsString("'#1C1C1A'", $script);
    }

    public function test_offline_page_follows_the_stored_theme(): void
    {
        $offline = file_get_contents(public_path('offline.html'));

        $this->assertStringContainsString("localStorage.getItem('jotter-brand-theme') === 'ttai'", $offline);
        $this->assertStringContainsString(':root[data-brand="ttai"]', $offline);
    }

    /**
     * The server-rendered palettes copy the SPA preset; this keeps them from
     * drifting when frontend/src/styles/themes/ttai.css changes.
     */
    public function test_server_palettes_match_the_spa_preset(): void
    {
        $tokens = ['light' => $this->presetTokens('light'), 'dark' => $this->presetTokens('dark')];

        foreach (['light', 'dark'] as $mode) {
            $this->assertSame(strtoupper(Branding::THEME_COLORS['ttai'][$mode]), $tokens[$mode]['--color-bg-canvas']);

            $oauth = Branding::OAUTH_PALETTES['ttai'][$mode];
            $this->assertSame($tokens[$mode]['--color-bg-surface'], strtoupper($oauth['bg']));
            $this->assertSame($tokens[$mode]['--color-bg-elevated'], strtoupper($oauth['card']));
            $this->assertSame($tokens[$mode]['--color-text-primary'], strtoupper($oauth['text']));
            $this->assertSame($tokens[$mode]['--color-text-secondary'], strtoupper($oauth['muted']));
            $this->assertSame($tokens[$mode]['--color-border-default'], strtoupper($oauth['border']));
            $this->assertSame($tokens[$mode]['--color-action-primary'], strtoupper($oauth['accent']));
            $this->assertSame($tokens[$mode]['--color-action-primary-content'], strtoupper($oauth['accent-content']));
            $this->assertSame($tokens[$mode]['--color-warning-bg'], strtoupper($oauth['warn-bg']));
            $this->assertSame($tokens[$mode]['--color-warning-fg'], strtoupper($oauth['warn']));
            $this->assertSame($tokens[$mode]['--color-danger-fg'], strtoupper($oauth['err']));
        }

        $email = Branding::EMAIL_PALETTES['ttai'];
        $this->assertSame($tokens['light']['--color-bg-surface'], strtoupper($email['page']));
        $this->assertSame($tokens['light']['--color-text-primary'], strtoupper($email['text']));
        $this->assertSame($tokens['light']['--color-text-secondary'], strtoupper($email['muted']));
        $this->assertSame($tokens['light']['--color-border-default'], strtoupper($email['border']));
        $this->assertSame($tokens['light']['--color-action-primary'], strtoupper($email['action']));

        $publishCss = file_get_contents(resource_path('views/publish/publish.css'));
        foreach (['light', 'dark'] as $mode) {
            preg_match('/:root\[data-brand="ttai"\]\[data-theme="'.$mode.'"\] \{([^}]*)\}/', $publishCss, $block);
            $this->assertNotEmpty($block, "publish.css has no ttai {$mode} block");
            preg_match_all('/(--color-[a-z0-9-]+):\s*(#[0-9A-Fa-f]{6})/', $block[1], $pairs, PREG_SET_ORDER);
            $this->assertNotEmpty($pairs);
            foreach ($pairs as [, $name, $value]) {
                $this->assertSame($tokens[$mode][$name] ?? null, strtoupper($value), "publish.css {$mode} {$name} drifted from ttai.css");
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private function presetTokens(string $mode): array
    {
        $css = (string) file_get_contents(base_path('frontend/src/styles/themes/ttai.css'));
        preg_match('/:root\[data-brand="ttai"\]\[data-theme="'.$mode.'"\] \{(.*?)\n\}/s', $css, $block);
        preg_match_all('/(--color-[a-z0-9-]+):\s*(#[0-9A-Fa-f]{6});/', $block[1] ?? '', $pairs, PREG_SET_ORDER);

        $tokens = [];
        foreach ($pairs as [, $name, $value]) {
            $tokens[$name] = strtoupper($value);
        }

        return $tokens;
    }
}
