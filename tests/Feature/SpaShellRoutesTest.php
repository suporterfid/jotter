<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The SPA shell is served at `/` and under a closed list of client-routed
 * prefixes (modals-to-pages, #480). Anything else keeps its real 404 so the
 * shell never hides a broken link or shadows /share, /oauth and the API.
 */
class SpaShellRoutesTest extends TestCase
{
    public function test_client_routed_prefixes_serve_the_spa_shell(): void
    {
        foreach (['/admin', '/admin/storage', '/settings', '/settings/profile', '/workspaces/1/import', '/workspaces/1/notes/2/history'] as $path) {
            $this->get($path)->assertOk()->assertViewIs('app');
        }
    }

    public function test_paths_outside_the_prefix_list_still_answer_404(): void
    {
        foreach (['/rota-inexistente', '/administrator', '/settingsx/profile'] as $path) {
            $this->get($path)->assertNotFound();
        }
    }
}
