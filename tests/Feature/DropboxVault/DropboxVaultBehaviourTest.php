<?php

namespace Tests\Feature\DropboxVault;

use App\Domain\Vault\Store\Dropbox\DropboxClient;
use App\Domain\Vault\Store\Dropbox\DropboxContentHash;
use App\Domain\Vault\Store\OAuth\OAuthConnector;
use App\Domain\Vault\Store\OAuth\OAuthProviders;
use App\Domain\Vault\Store\StoreUnavailable;
use App\Domain\Vault\Store\StoreVersionConflict;
use App\Domain\Vault\Store\VaultStoreDrivers;
use App\Domain\Vault\Store\VaultStoreResolver;
use App\Domain\Vault\Store\WorkspaceStorageReadOnly;
use App\Domain\Vault\VaultStorage;
use App\Models\Membership;
use App\Models\Tenant;
use App\Models\TenantVaultStore;
use App\Models\User;
use App\Models\VaultRemoteCursor;
use App\Models\VaultRemoteFile;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\InteractsWithFakeDropbox;
use Tests\TestCase;

/** The Dropbox driver inside the app (#527): rev conflicts, rate limits, tokens, the index. */
class DropboxVaultBehaviourTest extends TestCase
{
    use InteractsWithFakeDropbox;
    use RefreshDatabase;

    private Tenant $tenant;

    private TenantVaultStore $store;

    private Workspace $workspace;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jotter.auth_bypass' => false, 'jotter.auth_provider' => 'local']);
        $this->setUpFakeDropbox();
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme']);
        $this->store = $this->dropboxStore($this->tenant);
        $this->workspace = $this->workspaceOnDropbox($this->store);
        $this->editor = User::factory()->create(['is_admin' => false]);
        Membership::create(['tenant_id' => $this->tenant->id, 'workspace_id' => $this->workspace->id, 'subject_id' => (string) $this->editor->id, 'role' => 'editor']);
    }

    private function dropboxPath(string $path): string
    {
        return '/'.$this->workspace->vault_prefix.'/'.$path;
    }

    public function test_notes_go_to_the_workspace_folder_and_keep_the_rev_inside_the_storage_layer(): void
    {
        $note = app(VaultStorage::class)->write($this->workspace, 'Home.md', "# Home\n");

        $this->assertSame("# Home\n", $this->dropbox->body($this->dropboxPath('Home.md')));
        $rev = $this->dropbox->files[mb_strtolower($this->dropboxPath('Home.md'))]['rev'];
        $this->assertSame($rev, $note->fresh()->remote_version);
        $this->assertDatabaseHas('vault_remote_files', [
            'vault_store_id' => $this->store->id,
            'path' => $this->workspace->vault_prefix.'/Home.md',
            'rev' => $rev,
            'content_hash' => DropboxContentHash::of("# Home\n"),
        ]);
    }

    public function test_two_tabs_editing_the_same_note_get_409_on_the_second_save_without_losing_text(): void
    {
        $note = app(VaultStorage::class)->write($this->workspace, 'Shared.md', "# Base\n");
        $base = hash('sha256', "# Base\n");
        $url = "/api/workspaces/{$this->workspace->id}/notes/{$note->id}";

        $this->newDropboxRequest();
        $this->actingAs($this->editor)->putJson($url, ['content' => "# Tab A\n", 'base_sha256' => $base])->assertOk();

        $this->newDropboxRequest();
        $this->actingAs($this->editor)->putJson($url, ['content' => "# Tab B\n", 'base_sha256' => $base])
            ->assertStatus(409)
            ->assertJsonPath('current_sha256', hash('sha256', "# Tab A\n"));

        $this->assertSame("# Tab A\n", $this->dropbox->body($this->dropboxPath('Shared.md')));
    }

    public function test_a_save_never_overwrites_an_edit_made_in_dropbox_after_it_was_read(): void
    {
        $storage = app(VaultStorage::class);
        $storage->write($this->workspace, 'Home.md', "# Home\n");
        // The Dropbox app saves a new version while this request still holds the rev it saw.
        $this->dropbox->putExternal($this->dropboxPath('Home.md'), "# Theirs\n");

        try {
            $storage->write($this->workspace, 'Home.md', "# Mine\n");
            $this->fail('A save with a stale rev must be refused.');
        } catch (StoreVersionConflict $conflict) {
            $this->assertSame(409, $conflict->render()->getStatusCode());
            $this->assertSame($this->dropbox->files[mb_strtolower($this->dropboxPath('Home.md'))]['rev'], $conflict->currentVersion);
        }
        $this->assertSame("# Theirs\n", $this->dropbox->body($this->dropboxPath('Home.md')));
    }

    public function test_rate_limits_are_retried_with_retry_after_within_five_seconds(): void
    {
        $store = app(VaultStoreResolver::class)->for($this->workspace);
        $this->dropbox->failNext('files/upload', 429, 'too_many_requests/', '1');
        $this->dropbox->failNext('files/upload', 409, 'path/too_many_write_operations/');

        $store->write('busy.md', 'ok');

        $this->assertSame('ok', $this->dropbox->body($this->dropboxPath('busy.md')));
        $this->assertSame([1000, 1000], $this->dropboxSleeps, 'Retry-After first, then the default back-off.');
        $this->assertSame(3, $this->dropbox->count('files/upload'));
    }

    public function test_rate_limits_past_three_attempts_answer_503_and_degrade_the_workspace(): void
    {
        $store = app(VaultStoreResolver::class)->for($this->workspace);
        foreach (range(1, 3) as $i) {
            $this->dropbox->failNext('files/upload', 429, 'too_many_requests/', '0');
        }

        try {
            $store->write('busy.md', 'never');
            $this->fail('A rate limit past three attempts must be StoreUnavailable.');
        } catch (StoreUnavailable $unavailable) {
            $this->assertSame(503, $unavailable->render()->getStatusCode());
        }
        $this->assertSame(3, $this->dropbox->count('files/upload'));
        $this->assertSame('degraded', $this->workspace->fresh()->storage_state);
        $this->assertNull($this->dropbox->body($this->dropboxPath('busy.md')));

        // The next save that reaches Dropbox lifts the degraded state.
        $this->newDropboxRequest();
        app(VaultStoreResolver::class)->for($this->workspace->fresh())->write('busy.md', 'later');
        $this->assertSame('active', $this->workspace->fresh()->storage_state);
    }

    public function test_a_retry_after_longer_than_the_budget_is_not_waited_for(): void
    {
        $store = app(VaultStoreResolver::class)->for($this->workspace);
        $this->dropbox->failNext('files/upload', 429, 'too_many_requests/', '30');

        $this->expectException(StoreUnavailable::class);
        try {
            $store->write('busy.md', 'x');
        } finally {
            $this->assertSame([], $this->dropboxSleeps);
        }
    }

    public function test_an_expired_access_token_is_refreshed_once_and_the_call_retried(): void
    {
        $store = app(VaultStoreResolver::class)->for($this->workspace);
        $store->write('a.md', 'one');
        $this->dropbox->expireAccessTokens();

        $store->write('a.md', 'two');

        $this->assertSame('two', $this->dropbox->body($this->dropboxPath('a.md')));
        $this->assertSame(TenantVaultStore::STATUS_OK, $this->store->fresh()->status);
    }

    public function test_a_refused_token_turns_the_store_reauth_required_and_writes_read_only(): void
    {
        $note = app(VaultStorage::class)->write($this->workspace, 'Home.md', "# Home\n");
        $this->newDropboxRequest();
        // The user removed the app from their Dropbox account: the cached token is refused.
        $this->dropbox->failNext('files/get_metadata', 401, 'invalid_access_token/');

        try {
            app(VaultStoreResolver::class)->for($this->workspace)->stat('Home.md');
            $this->fail('A refused token must make the store read-only.');
        } catch (WorkspaceStorageReadOnly $readOnly) {
            $this->assertSame(423, $readOnly->render()->getStatusCode());
        }
        $this->assertSame(TenantVaultStore::STATUS_REAUTH_REQUIRED, $this->store->fresh()->status);
        $this->assertDatabaseHas('audit_log', ['event' => 'vault_store.reauth_required']);

        $this->newDropboxRequest();
        $this->actingAs($this->editor)->putJson("/api/workspaces/{$this->workspace->id}/notes/{$note->id}", ['content' => "# Mine\n"])
            ->assertStatus(423);
        $this->assertSame("# Home\n", $this->dropbox->body($this->dropboxPath('Home.md')));
    }

    public function test_the_first_listing_loads_the_index_from_dropbox_once_and_keeps_the_cursor(): void
    {
        // Files already in the folder before Jotter lists it (e.g. copied in the Dropbox app).
        foreach (['b.md', 'A/2.md', 'a/1.md', 'notas/ação.md'] as $path) {
            $this->dropbox->putExternal($this->dropboxPath($path), $path);
        }
        // Another workspace's folder and a file at the app folder root are never listed.
        $this->dropbox->putExternal('/other-99/x.md', 'x');
        $this->dropbox->putExternal('/root.md', 'r');

        $store = app(VaultStoreResolver::class)->for($this->workspace);
        $paths = array_map(fn ($entry) => $entry->path, $store->list()->entries);

        $this->assertSame(['A/2.md', 'a/1.md', 'b.md', 'notas/ação.md'], $paths);
        $this->assertSame(1, $this->dropbox->count('files/list_folder'));
        $this->assertDatabaseHas('vault_remote_cursors', ['vault_store_id' => $this->store->id, 'prefix' => $this->workspace->vault_prefix]);
        $this->assertNotNull(VaultRemoteCursor::query()->first()->cursor);

        $this->newDropboxRequest();
        app(VaultStoreResolver::class)->for($this->workspace)->list();
        $this->assertSame(1, $this->dropbox->count('files/list_folder'), 'The index is loaded once; the pull keeps it current.');
        $this->assertSame(4, VaultRemoteFile::query()->where('vault_store_id', $this->store->id)->count());
    }

    public function test_a_long_folder_is_loaded_with_list_folder_continue_and_listed_with_a_cursor(): void
    {
        foreach (range(1, 5) as $i) {
            $this->dropbox->putExternal($this->dropboxPath("n{$i}.md"), (string) $i);
        }
        $this->dropbox->pageSize = 2;
        $store = app(VaultStoreResolver::class)->for($this->workspace);

        $seen = [];
        $cursor = null;
        do {
            $page = $store->list('', $cursor, 2);
            $this->assertLessThanOrEqual(2, count($page->entries));
            foreach ($page->entries as $entry) {
                $seen[] = $entry->path;
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        $this->assertSame(['n1.md', 'n2.md', 'n3.md', 'n4.md', 'n5.md'], $seen);
        $this->assertGreaterThanOrEqual(2, $this->dropbox->count('files/list_folder/continue'));
    }

    public function test_header_arguments_are_ascii_only(): void
    {
        $arg = DropboxClient::headerArg(['path' => "/docs/ação\x7f.md"]);

        $this->assertMatchesRegularExpression('/^[\x20-\x7e]+$/', $arg);
        $this->assertSame(['path' => "/docs/ação\x7f.md"], json_decode($arg, true));
    }

    public function test_content_hash_follows_dropbox_4_mib_blocks(): void
    {
        $body = str_repeat('a', DropboxContentHash::BLOCK).'b';
        $expected = hash('sha256', hash('sha256', str_repeat('a', DropboxContentHash::BLOCK), true).hash('sha256', 'b', true));

        $this->assertSame($expected, DropboxContentHash::of($body));
        $this->assertSame(hash('sha256', hash('sha256', 'x', true)), DropboxContentHash::of('x'));
    }

    public function test_deleting_the_workspace_folder_never_touches_the_rest_of_the_app_folder(): void
    {
        $store = app(VaultStoreResolver::class)->for($this->workspace);
        $store->write('a.md', 'a');
        $this->dropbox->putExternal('/other-99/x.md', 'x');

        $store->deleteDirectory('');

        $this->assertNull($this->dropbox->body($this->dropboxPath('a.md')));
        $this->assertSame('x', $this->dropbox->body('/other-99/x.md'));
        $this->assertSame(0, VaultRemoteFile::query()->where('vault_store_id', $this->store->id)->count());
    }

    public function test_disconnect_forgets_the_index_and_leaves_the_files_in_dropbox(): void
    {
        $store = app(VaultStoreResolver::class)->for($this->workspace);
        $store->write('a.md', 'a');
        $store->list();
        $this->assertSame(1, VaultRemoteFile::query()->where('vault_store_id', $this->store->id)->count());

        app(OAuthConnector::class)->disconnect(
            app(OAuthProviders::class)->forDriver('dropbox'),
            $this->store->fresh(),
            null,
        );

        $this->assertSame(0, VaultRemoteFile::query()->where('vault_store_id', $this->store->id)->count());
        $this->assertDatabaseMissing('vault_remote_cursors', ['vault_store_id' => $this->store->id]);
        $this->assertSame('a', $this->dropbox->body($this->dropboxPath('a.md')));
        $this->assertSame(TenantVaultStore::STATUS_REAUTH_REQUIRED, $this->store->fresh()->status);
    }

    public function test_moving_a_workspace_to_dropbox_stays_refused_until_the_move_phase(): void
    {
        $this->assertFalse((new VaultStoreDrivers)->isImplemented('dropbox'));
    }
}
