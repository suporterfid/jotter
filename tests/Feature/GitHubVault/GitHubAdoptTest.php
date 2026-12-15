<?php

namespace Tests\Feature\GitHubVault;

use App\Models\GitHubInstallation;
use App\Models\Membership;
use App\Models\Note;
use App\Models\Tenant;
use App\Models\TenantVaultStore;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Support\InteractsWithFakeGitHub;
use Tests\TestCase;

/**
 * Adopting existing, non-empty repositories as workspaces (#474), and the
 * GitHub setup return without state.
 */
class GitHubAdoptTest extends TestCase
{
    use InteractsWithFakeGitHub;
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeGitHub(app: true);
        $this->github->createRepo('acme/dev-vps-brain', [
            'AGENTS.md' => "# Agents\n",
            '00-contexto/estado-atual.md' => "# Estado\n",
            '.githooks/pre-commit' => "#!/bin/sh\n",
        ]);
        $this->github->createRepo('acme/casa-brain', ['README.md' => "# Casa\n"]);
        $this->github->createRepo('acme/not-installed', ['README.md' => "# No\n"]);
        $this->github->installApp(77, ['acme/dev-vps-brain', 'acme/casa-brain']);
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme']);
        GitHubInstallation::create(['tenant_id' => $this->tenant->id, 'installation_id' => 77, 'account_login' => 'acme']);
        $this->owner = User::factory()->create(['name' => 'Owner']);
        Membership::create(['subject_id' => (string) $this->owner->id, 'tenant_id' => $this->tenant->id, 'role' => 'owner']);
        $this->base = sys_get_temp_dir().'/jotter-adopt-'.uniqid('', true);
        File::ensureDirectoryExists($this->base);
        config(['vault.base_path' => $this->base]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);
        $this->tearDownFakeGitHub();
        parent::tearDown();
    }

    /**
     * @param list<array<string, string>> $repositories
     */
    private function adopt(array $repositories, ?User $as = null, int $installation = 77): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($as ?? $this->owner)->postJson("/api/admin/tenants/{$this->tenant->id}/github/installations/{$installation}/adopt", [
            'controller_confirmed' => true,
            'repositories' => $repositories,
        ]);
    }

    public function test_a_non_empty_repository_becomes_a_workspace_and_the_pull_imports_it_without_writing(): void
    {
        $writesBefore = $this->github->writeCount();

        $result = $this->adopt([['full_name' => 'acme/dev-vps-brain']])->assertOk()->json('data.0');

        $this->assertSame('created', $result['status']);
        $this->assertSame('dev-vps', $result['slug']);
        $store = TenantVaultStore::query()->findOrFail($result['vault_store_id']);
        $this->assertEquals(['owner' => 'acme', 'repo' => 'dev-vps-brain', 'branch' => 'main', 'installation_id' => 77], array_intersect_key($store->settings, array_flip(['owner', 'repo', 'branch', 'installation_id'])));
        $this->assertSame('ok', $store->status);
        $workspace = Workspace::query()->findOrFail($result['workspace_id']);
        $this->assertSame($store->id, (int) $workspace->vault_store_id);
        $this->assertSame('dev-vps-brain', $workspace->name);
        $this->assertDatabaseHas('audit_log', ['event' => 'vault_store.github_adopted']);

        $this->artisan('vault:pull', ['--pending' => true])->assertSuccessful();

        $this->assertEqualsCanonicalizing(['AGENTS.md', '00-contexto/estado-atual.md'], Note::query()->where('workspace_id', $workspace->id)->pluck('path')->all());
        $this->assertSame($writesBefore, $this->github->writeCount(), 'Adopting never writes to the repository.');
        $this->assertArrayHasKey('.githooks/pre-commit', $this->github->files('acme/dev-vps-brain'));
    }

    public function test_two_repositories_in_one_call_and_a_second_adoption_is_skipped(): void
    {
        $results = $this->adopt([['full_name' => 'acme/dev-vps-brain'], ['full_name' => 'acme/casa-brain', 'slug' => 'casa', 'name' => 'Casa']])
            ->assertOk()->json('data');
        $this->assertSame(['created', 'created'], array_column($results, 'status'));
        $this->assertSame(2, Workspace::query()->whereNotNull('vault_store_id')->count());

        $again = $this->adopt([['full_name' => 'acme/dev-vps-brain']])->assertOk()->json('data.0');
        $this->assertSame('skipped', $again['status']);
        $this->assertSame('already_adopted', $again['reason']);
        $this->assertSame(2, TenantVaultStore::query()->count());
    }

    public function test_a_store_created_without_a_workspace_is_reused(): void
    {
        $store = $this->appStore($this->tenant, 77, 'acme/casa-brain');

        $result = $this->adopt([['full_name' => 'acme/casa-brain']])->assertOk()->json('data.0');

        $this->assertSame('created', $result['status']);
        $this->assertSame($store->id, $result['vault_store_id']);
        $this->assertSame(1, TenantVaultStore::query()->count());
    }

    public function test_a_taken_slug_is_reported_without_creating_a_store(): void
    {
        Workspace::create(['tenant_id' => $this->tenant->id, 'slug' => 'dev-vps', 'name' => 'Taken', 'vault_path' => $this->base.'/taken']);

        $result = $this->adopt([['full_name' => 'acme/dev-vps-brain']])->assertOk()->json('data.0');

        $this->assertSame(['skipped', 'slug_taken'], [$result['status'], $result['reason']]);
        $this->assertSame(0, TenantVaultStore::query()->count());
    }

    public function test_a_repository_outside_the_installation_fails(): void
    {
        $result = $this->adopt([['full_name' => 'acme/not-installed']])->assertOk()->json('data.0');

        $this->assertSame(['failed', 'not_in_installation'], [$result['status'], $result['reason']]);
    }

    public function test_only_tenant_admins_with_a_bound_installation_may_adopt(): void
    {
        $stranger = User::factory()->create();
        $this->adopt([['full_name' => 'acme/dev-vps-brain']], $stranger)->assertForbidden();
        $this->adopt([['full_name' => 'acme/dev-vps-brain']], installation: 999)->assertNotFound();
        $this->actingAs($this->owner)->postJson("/api/admin/tenants/{$this->tenant->id}/github/installations/77/adopt", [
            'repositories' => [['full_name' => 'acme/dev-vps-brain']],
        ])->assertUnprocessable()->assertJsonValidationErrors('controller_confirmed');
        $this->assertSame(0, Workspace::query()->count());
    }

    public function test_the_setup_return_without_state_redirects_and_binds_nothing(): void
    {
        $other = Tenant::create(['slug' => 'other', 'name' => 'Other']);

        $this->actingAs($this->owner)->get('/api/github/setup?installation_id=88&setup_action=update')
            ->assertRedirect('/?storage=github&notice=github_access_updated');

        $this->assertDatabaseMissing('github_installations', ['installation_id' => 88]);
        $this->assertSame(1, GitHubInstallation::query()->count());
        $this->assertDatabaseMissing('github_installations', ['tenant_id' => $other->id]);
    }
}
