<?php

namespace Tests\Feature\DropboxVault;

use App\Domain\Vault\Store\Dropbox\DropboxSync;
use App\Domain\Vault\Store\VaultStoreResolver;
use App\Domain\Vault\VaultStorage;
use App\Models\Membership;
use App\Models\Note;
use App\Models\NoteRevision;
use App\Models\Tenant;
use App\Models\TenantVaultStore;
use App\Models\User;
use App\Models\VaultRemoteCursor;
use App\Models\VaultRemoteFile;
use App\Models\VaultSyncState;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\InteractsWithFakeDropbox;
use Tests\TestCase;

/** Edits made in Dropbox come into Jotter: webhook, cursor, reset, mass-deletion guard (#528). */
class DropboxSyncTest extends TestCase
{
    use InteractsWithFakeDropbox;
    use RefreshDatabase;

    private Tenant $tenant;

    private TenantVaultStore $store;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeDropbox();
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme']);
        $this->store = $this->dropboxStore($this->tenant);
        $this->workspace = $this->workspaceOnDropbox($this->store);
    }

    private function path(string $relative): string
    {
        return '/'.$this->workspace->vault_prefix.'/'.$relative;
    }

    private function deliver(array $accounts, string $secret = 'app-secret')
    {
        $body = json_encode(['list_folder' => ['accounts' => $accounts], 'delta' => ['users' => [12345]]]);

        return $this->call('POST', '/webhooks/dropbox', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_DROPBOX_SIGNATURE' => hash_hmac('sha256', $body, $secret),
        ], $body);
    }

    /** @return array{status: string, applied: int, deleted: int, conflicts: int} */
    private function pull(bool $accept = false): array
    {
        $this->newDropboxRequest();

        return app(DropboxSync::class)->pull($this->store->fresh(), null, null, $accept);
    }

    private function note(string $path): ?Note
    {
        return Note::query()->where('workspace_id', $this->workspace->id)->where('path', $path)->first();
    }

    public function test_the_verification_challenge_is_echoed_as_plain_text(): void
    {
        $this->get('/webhooks/dropbox?challenge=dbx-challenge-123')->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=utf-8')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertSee('dbx-challenge-123', false);
        $this->get('/webhooks/dropbox')->assertNotFound();
    }

    public function test_a_signed_delivery_brings_an_edit_made_in_dropbox_into_jotter(): void
    {
        app(VaultStorage::class)->write($this->workspace, 'Home.md', "# Home\n");
        $this->pull();
        $this->dropbox->putExternal($this->path('Home.md'), "# Home\n\nEdited on the phone.\n");
        $this->dropbox->putExternal($this->path('New.md'), "# New\n");
        $this->newDropboxRequest();

        $this->deliver([$this->dropbox->accountId])->assertOk()->assertJsonPath('stores', 1);

        $home = $this->note('Home.md');
        $this->assertStringContainsString('Edited on the phone.', NoteRevision::query()->where('note_id', $home->id)->latest('id')->value('content'));
        $this->assertSame('dropbox', NoteRevision::query()->where('note_id', $home->id)->latest('id')->value('actor_id'));
        $this->assertSame('New', $this->note('New.md')?->title);
        $this->assertSame($this->dropbox->files[mb_strtolower($this->path('New.md'))]['rev'], $this->note('New.md')->remote_version);
        $this->assertFalse((bool) VaultSyncState::for($this->store)->pull_pending);
    }

    public function test_a_wrong_signature_is_refused_and_a_repeated_delivery_adds_no_revision(): void
    {
        $this->pull();
        $this->dropbox->putExternal($this->path('A.md'), "# A\n");

        $this->deliver([$this->dropbox->accountId], 'wrong-secret')->assertStatus(401);
        $this->assertNull($this->note('A.md'));

        $this->newDropboxRequest();
        $this->deliver([$this->dropbox->accountId])->assertOk();
        $this->newDropboxRequest();
        $this->deliver([$this->dropbox->accountId])->assertOk();
        // The same change seen again through a full listing is skipped too.
        VaultRemoteCursor::query()->update(['cursor' => null]);
        $this->pull();

        $this->assertSame(1, NoteRevision::query()->where('note_id', $this->note('A.md')->id)->count());
    }

    public function test_jotters_own_writes_coming_back_in_the_feed_are_skipped(): void
    {
        $this->pull();
        app(VaultStorage::class)->write($this->workspace, 'Mine.md', "# Mine\n");
        $before = NoteRevision::query()->count();
        $downloads = $this->dropbox->count('files/download');

        $result = $this->pull();

        $this->assertSame(0, $result['applied']);
        $this->assertSame($before, NoteRevision::query()->count());
        $this->assertSame($downloads, $this->dropbox->count('files/download'));
    }

    public function test_a_file_deleted_in_dropbox_goes_to_the_trash_and_comes_back_when_restored(): void
    {
        app(VaultStorage::class)->write($this->workspace, 'Gone.md', "# Gone\n");
        app(VaultStorage::class)->write($this->workspace, 'Kept.md', "# Kept\n");
        $this->pull();

        $this->dropbox->deleteExternal($this->path('Gone.md'));
        $this->assertSame(1, $this->pull()['deleted']);
        $this->assertNull($this->note('Gone.md'));
        $this->assertNotNull(Note::onlyTrashed()->where('path', 'Gone.md')->first());
        $this->assertNotNull($this->note('Kept.md'));

        $this->dropbox->putExternal($this->path('Gone.md'), "# Gone\n\nBack.\n");
        $this->pull();
        $this->assertNotNull($this->note('Gone.md'));
        $this->assertSame(1, Note::withTrashed()->where('workspace_id', $this->workspace->id)->where('path', 'Gone.md')->count());
    }

    public function test_a_deleted_folder_removes_every_note_below_it(): void
    {
        foreach (['proj/a.md', 'proj/sub/b.md', 'other.md'] as $path) {
            app(VaultStorage::class)->write($this->workspace, $path, "# x\n");
        }
        $this->pull();

        $this->dropbox->deleteExternal($this->path('proj'));
        $this->assertSame(2, $this->pull()['deleted']);

        $this->assertNull($this->note('proj/a.md'));
        $this->assertNull($this->note('proj/sub/b.md'));
        $this->assertNotNull($this->note('other.md'));
        $this->assertSame(['other.md'], array_keys(app(VaultStoreResolver::class)->for($this->workspace)->indexedRevs()));
    }

    public function test_an_expired_cursor_compares_a_full_listing_with_the_index(): void
    {
        app(VaultStorage::class)->write($this->workspace, 'a.md', "# A\n");
        app(VaultStorage::class)->write($this->workspace, 'b.md', "# B\n");
        $this->pull();
        $this->dropbox->putExternal($this->path('a.md'), "# A2\n");
        $this->dropbox->deleteExternal($this->path('b.md'));
        $this->dropbox->resetCursors();

        $result = $this->pull();

        $this->assertSame(['status' => 'pulled', 'applied' => 1, 'deleted' => 1, 'conflicts' => 0], $result);
        $this->assertSame('A2', $this->note('a.md')->title);
        $this->assertNull($this->note('b.md'));
    }

    public function test_the_first_pull_projects_files_already_in_the_folder(): void
    {
        $this->dropbox->putExternal($this->path('Existing.md'), "# Existing\n");
        $this->dropbox->putExternal($this->path('_resources/pic.png'), "\x89PNG");

        $result = $this->pull();

        $this->assertSame(2, $result['applied']);
        $this->assertSame('Existing', $this->note('Existing.md')?->title);
        $this->assertNotNull(VaultRemoteCursor::query()->where('prefix', $this->workspace->vault_prefix)->value('seeded_at'));
    }

    public function test_case_changes_and_nfd_paths_map_to_the_same_note(): void
    {
        app(VaultStorage::class)->write($this->workspace, 'Notas/ação.md', "# Ação\n");
        $this->pull();

        // The Dropbox app on macOS reports the folder in another case and the name in NFD.
        $nfd = \Normalizer::normalize('ação.md', \Normalizer::FORM_D);
        $this->dropbox->putExternal('/'.strtoupper($this->workspace->vault_prefix).'/notas/'.$nfd, "# Ação 2\n");
        $this->pull();

        $this->assertSame(1, Note::query()->where('workspace_id', $this->workspace->id)->count());
        $this->assertSame('Ação 2', $this->note('Notas/ação.md')->title);
        $this->assertSame(1, VaultRemoteFile::query()->where('vault_store_id', $this->store->id)->count());
    }

    public function test_unsafe_paths_are_ignored_and_reported_to_the_doctor(): void
    {
        $this->pull();
        $this->dropbox->putExternal($this->path('ok.md'), "# ok\n");
        $this->dropbox->putExternal($this->path('.git/config'), 'x');

        $this->pull();

        $this->assertNotNull($this->note('ok.md'));
        $this->assertSame(1, Note::query()->where('workspace_id', $this->workspace->id)->count());
        $this->assertArrayHasKey('ignored:/'.$this->workspace->vault_prefix.'/.git/config', VaultSyncState::for($this->store)->warnings ?? []);
    }

    public function test_more_than_half_of_the_files_vanishing_is_refused_until_an_operator_accepts_it(): void
    {
        $owner = User::factory()->create();
        Membership::create(['tenant_id' => $this->tenant->id, 'subject_id' => (string) $owner->id, 'role' => 'owner']);
        foreach (range(1, 12) as $i) {
            app(VaultStorage::class)->write($this->workspace, "n{$i}.md", "# N{$i}\n");
        }
        $this->pull();
        foreach (range(1, 7) as $i) {
            $this->dropbox->deleteExternal($this->path("n{$i}.md"));
        }

        $result = $this->pull();

        $this->assertSame('mass_deletion', $result['status']);
        $this->assertSame(12, Note::query()->where('workspace_id', $this->workspace->id)->count(), 'Nothing is applied.');
        $this->assertSame(TenantVaultStore::STATUS_FAILED, $this->store->fresh()->status);
        $this->assertSame('degraded', $this->workspace->fresh()->storage_state);
        $this->assertDatabaseHas('audit_log', ['event' => 'vault_store.failed']);
        $this->assertDatabaseHas('notifications', ['user_id' => $owner->id]);

        // The cron leaves a failed store alone; an operator confirms with --accept-deletions.
        $this->artisan('vault:pull')->assertSuccessful();
        $this->assertSame(12, Note::query()->where('workspace_id', $this->workspace->id)->count());
        $this->newDropboxRequest();
        $this->artisan('vault:pull', ['--store' => $this->store->id, '--accept-deletions' => true])->assertSuccessful();

        $this->assertSame(5, Note::query()->where('workspace_id', $this->workspace->id)->count());
        $this->assertSame(TenantVaultStore::STATUS_OK, $this->store->fresh()->status);
        $this->assertSame('active', $this->workspace->fresh()->storage_state);
    }

    public function test_a_few_deletions_in_a_small_vault_are_applied(): void
    {
        app(VaultStorage::class)->write($this->workspace, 'a.md', "# A\n");
        app(VaultStorage::class)->write($this->workspace, 'b.md', "# B\n");
        $this->pull();
        $this->dropbox->deleteExternal($this->path('a.md'));
        $this->dropbox->deleteExternal($this->path('b.md'));

        $this->assertSame('pulled', $this->pull()['status']);
        $this->assertSame(TenantVaultStore::STATUS_OK, $this->store->fresh()->status);
    }

    public function test_the_five_minute_poll_pulls_dropbox_stores_without_a_webhook(): void
    {
        $this->pull();
        $this->dropbox->putExternal($this->path('Polled.md'), "# Polled\n");
        $this->newDropboxRequest();

        $this->artisan('vault:pull')->assertSuccessful();

        $this->assertNotNull($this->note('Polled.md'));
    }

    public function test_accept_deletions_needs_a_store(): void
    {
        $this->artisan('vault:pull', ['--accept-deletions' => true])->assertFailed();
    }
}
