<?php

namespace Tests\Feature;

use App\Domain\Audit\AuditEvent;
use App\Domain\Audit\AuditRecorder;
use App\Domain\Auth\MachineTokenIssuer;
use App\Domain\Auth\MachineTokenOptions;
use App\Domain\Vault\Move\VaultMover;
use App\Domain\Vault\Store\GitHub\GitHubFlusher;
use App\Domain\Vault\VaultStorage;
use App\Models\MachineToken;
use App\Models\Membership;
use App\Models\Note;
use App\Models\Tenant;
use App\Models\TenantVaultStore;
use App\Models\User;
use App\Models\VaultJournalEntry;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\InteractsWithFakeGitHub;
use Tests\TestCase;

/**
 * workspace:delete removes a workspace and its store from Jotter and never
 * touches the files in the store. Before it, a GitHub-backed workspace could
 * not be removed: archive only wrote an audit row, a store with a workspace
 * answered 409, and moving the workspace back to local made the daily
 * finalize empty the repository.
 */
class WorkspaceDeleteCommandTest extends TestCase
{
    use InteractsWithFakeGitHub;
    use RefreshDatabase;

    private Tenant $tenant;

    private Workspace $keep;

    private Workspace $brain;

    private TenantVaultStore $store;

    /** @var array<string, string> */
    private array $files = ['Home.md' => "# Home\n", 'Ideas/One.md' => "# One ção\n"];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeGitHub();
        $this->github->createRepo('acme/brain');

        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme']);
        $base = (string) (config('vault.base_path') ?: storage_path('app/vaults'));
        $this->keep = Workspace::create(['tenant_id' => $this->tenant->id, 'slug' => 'notes', 'name' => 'Notes', 'vault_path' => $base.'/ws-delete-keep-'.uniqid()]);
        $this->brain = Workspace::create(['tenant_id' => $this->tenant->id, 'slug' => 'brain', 'name' => 'Brain', 'vault_path' => $base.'/ws-delete-brain-'.uniqid()]);
        foreach ($this->files as $path => $body) {
            app(VaultStorage::class)->write($this->brain, $path, $body);
        }
        app(VaultStorage::class)->write($this->keep, 'Keep.md', "# Keep\n");

        $this->store = $this->patStore($this->tenant, 'acme/brain');
        $mover = app(VaultMover::class);
        $mover->runToCompletion($mover->start($this->brain, $this->store, 'admin'), 2);
        app(GitHubFlusher::class)->flush($this->store);
        $this->artisan('vault:finalize-moves', ['--now' => true])->assertSuccessful();
        $this->brain->refresh();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory((string) $this->keep->vault_path);
        File::deleteDirectory((string) $this->brain->vault_path);
        parent::tearDown();
    }

    public function test_it_deletes_the_workspace_and_its_store_and_leaves_the_repository_alone(): void
    {
        $commits = $this->github->log('acme/brain');
        $user = User::factory()->create();
        Membership::create(['tenant_id' => $this->tenant->id, 'workspace_id' => $this->brain->id, 'subject_id' => (string) $user->id, 'role' => 'editor']);
        Membership::create(['tenant_id' => $this->tenant->id, 'workspace_id' => $this->keep->id, 'subject_id' => (string) $user->id, 'role' => 'editor']);
        $options = MachineTokenOptions::fromInput($user, $this->tenant, ['mcp:read'], [(int) $this->brain->id, (int) $this->keep->id], [], null);
        app(MachineTokenIssuer::class)->issue($user, $this->tenant, 'reader', $options);
        $audit = app(AuditRecorder::class);
        $audit->record(AuditEvent::MCP_CONNECTED, $this->tenant->id, $this->brain->id);
        $audit->record(AuditEvent::WORKSPACE_ARCHIVED, $this->tenant->id, $this->brain->id);
        mkdir((string) $this->brain->vault_path, 0775, true);
        file_put_contents($this->brain->vault_path.'/cache.md', 'x');

        $this->artisan('workspace:delete', ['workspace' => 'brain', '--with-store' => true, '--force' => true])
            ->expectsOutputToContain('Vault store '.$this->store->id.' deleted; the files in it were not touched.')
            ->assertSuccessful();

        $this->assertSame($this->files, $this->github->files('acme/brain'));
        $this->assertSame($commits, $this->github->log('acme/brain'), 'No commit was made.');
        $this->assertModelMissing($this->brain);
        $this->assertModelMissing($this->store);
        $this->assertSame(0, Note::query()->where('workspace_id', $this->brain->id)->count());
        $this->assertSame(1, Note::query()->where('workspace_id', $this->keep->id)->count());
        $this->assertSame(0, Membership::query()->where('workspace_id', $this->brain->id)->count());
        $this->assertSame([(int) $this->keep->id], MachineToken::query()->firstOrFail()->workspace_ids);
        $this->assertSame(1, DB::table('audit_log')->where('event', 'mcp.connected')->whereNull('workspace_id')->count(), 'Access records are kept, detached.');
        $this->assertSame(0, DB::table('audit_log')->where('event', 'workspace.archived')->count());
        $this->assertDatabaseHas('audit_log', ['event' => 'workspace.deleted', 'tenant_id' => $this->tenant->id]);
        $this->assertDirectoryDoesNotExist((string) $this->brain->vault_path);
        $this->assertDirectoryExists((string) $this->keep->vault_path);
    }

    public function test_without_with_store_the_store_stays(): void
    {
        $this->artisan('workspace:delete', ['workspace' => $this->brain->id, '--force' => true])
            ->expectsOutputToContain('kept')
            ->assertSuccessful();

        $this->assertModelMissing($this->brain);
        $this->assertModelExists($this->store);
        $this->assertSame($this->files, $this->github->files('acme/brain'));
    }

    public function test_dry_run_changes_nothing(): void
    {
        $this->artisan('workspace:delete', ['workspace' => 'brain', '--with-store' => true, '--dry-run' => true])->assertSuccessful();

        $this->assertModelExists($this->brain);
        $this->assertModelExists($this->store);
    }

    public function test_it_refuses_the_only_workspace_of_a_tenant(): void
    {
        $this->artisan('workspace:delete', ['workspace' => 'notes', '--force' => true])->assertSuccessful();

        $this->artisan('workspace:delete', ['workspace' => 'brain', '--force' => true])
            ->expectsOutputToContain('only workspace of its tenant')
            ->assertFailed();
        $this->assertModelExists($this->brain);
    }

    public function test_it_refuses_a_store_with_saves_waiting_in_the_journal(): void
    {
        app(VaultStorage::class)->write($this->brain, 'Unflushed.md', "# Not yet on GitHub\n");
        $this->assertTrue(VaultJournalEntry::query()->where('vault_store_id', $this->store->id)->whereNull('flushed_at')->exists());

        $this->artisan('workspace:delete', ['workspace' => 'brain', '--with-store' => true, '--force' => true])
            ->expectsOutputToContain('waiting in the journal')
            ->assertFailed();
        $this->assertModelExists($this->brain);
        $this->assertModelExists($this->store);
    }

    public function test_it_refuses_a_workspace_whose_move_still_keeps_its_source(): void
    {
        $mover = app(VaultMover::class);
        $mover->runToCompletion($mover->start($this->brain, null, 'admin'), 2);

        $this->artisan('workspace:delete', ['workspace' => 'brain', '--force' => true])
            ->expectsOutputToContain('keeps its source for rollback')
            ->assertFailed();
        $this->assertModelExists($this->brain);
    }

    public function test_a_slug_used_by_two_tenants_needs_the_id_or_tenant(): void
    {
        $other = Tenant::create(['slug' => 'globex', 'name' => 'Globex']);
        Workspace::create(['tenant_id' => $other->id, 'slug' => 'brain', 'name' => 'Brain', 'vault_path' => storage_path('app/vaults/ws-delete-other-'.uniqid())]);
        Workspace::create(['tenant_id' => $other->id, 'slug' => 'other', 'name' => 'Other', 'vault_path' => storage_path('app/vaults/ws-delete-other2-'.uniqid())]);

        $this->artisan('workspace:delete', ['workspace' => 'brain', '--force' => true])
            ->expectsOutputToContain('More than one workspace')
            ->assertFailed();
        $this->artisan('workspace:delete', ['workspace' => 'brain', '--tenant' => $this->tenant->id, '--force' => true])->assertSuccessful();
        $this->assertModelMissing($this->brain);
    }

    public function test_an_admin_sees_the_plan_and_deletes_from_the_api_typing_the_slug(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->store->forceFill(['status' => 'error'])->save(); // e.g. the App was uninstalled: read-only, still deletable

        $this->actingAs($admin)->getJson("/api/admin/workspaces/{$this->brain->id}/deletion?with_store=1")
            ->assertOk()
            ->assertJsonPath('data.workspace', 'brain')
            ->assertJsonPath('data.notes', 2)
            ->assertJsonPath('data.store.id', $this->store->id)
            ->assertJsonPath('data.store.deleted', true)
            ->assertJsonPath('data.refused', null);

        $this->actingAs($admin)->deleteJson("/api/admin/workspaces/{$this->brain->id}", ['confirm_slug' => 'Brain', 'with_store' => true])
            ->assertStatus(422)->assertJsonValidationErrors('confirm_slug');
        $this->assertModelExists($this->brain);

        $this->actingAs($admin)->deleteJson("/api/admin/workspaces/{$this->brain->id}", ['confirm_slug' => 'brain', 'with_store' => true])
            ->assertOk()->assertJsonPath('data.store_deleted', $this->store->id);

        $this->assertModelMissing($this->brain);
        $this->assertModelMissing($this->store);
        $this->assertSame($this->files, $this->github->files('acme/brain'));
    }

    public function test_the_api_refuses_non_admins_and_the_only_workspace(): void
    {
        $user = User::factory()->create();
        Membership::create(['tenant_id' => $this->tenant->id, 'workspace_id' => $this->brain->id, 'subject_id' => (string) $user->id, 'role' => 'owner']);
        $this->actingAs($user)->deleteJson("/api/admin/workspaces/{$this->brain->id}", ['confirm_slug' => 'brain'])->assertForbidden();
        $this->actingAs($user)->getJson("/api/admin/workspaces/{$this->brain->id}/deletion")->assertForbidden();
        $this->assertModelExists($this->brain);

        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->deleteJson("/api/admin/workspaces/{$this->keep->id}", ['confirm_slug' => 'notes'])->assertOk();
        $this->actingAs($admin)->deleteJson("/api/admin/workspaces/{$this->brain->id}", ['confirm_slug' => 'brain'])
            ->assertStatus(409)->assertJsonPath('message', 'This is the only workspace of its tenant; it is not deleted.');
        $this->assertModelExists($this->brain);
    }

    public function test_the_old_archive_route_is_gone(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)->postJson("/api/admin/workspaces/{$this->brain->id}/archive")->assertNotFound();
    }
}
