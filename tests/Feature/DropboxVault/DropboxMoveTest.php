<?php

namespace Tests\Feature\DropboxVault;

use App\Domain\Backup\InstanceBackup;
use App\Domain\Provisioning\TenantDeletion;
use App\Domain\Vault\AttachmentStorage;
use App\Domain\Vault\Move\VaultMover;
use App\Domain\Vault\Move\VaultMoveRefused;
use App\Domain\Vault\Store\Dropbox\DropboxContentHash;
use App\Domain\Vault\Store\Dropbox\DropboxLifecycle;
use App\Domain\Vault\Store\Dropbox\DropboxSync;
use App\Domain\Vault\VaultStorage;
use App\Models\Note;
use App\Models\NoteRevision;
use App\Models\Tenant;
use App\Models\TenantVaultStore;
use App\Models\VaultMove;
use App\Models\VaultRemoteCursor;
use App\Models\VaultRemoteFile;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Support\InteractsWithFakeDropbox;
use Tests\TestCase;

/** vault:move local ↔ Dropbox and the LGPD lifecycle (#529). */
class DropboxMoveTest extends TestCase
{
    use InteractsWithFakeDropbox;
    use RefreshDatabase;

    private Tenant $tenant;

    private Workspace $workspace;

    private TenantVaultStore $store;

    /** @var array<string, string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeDropbox();
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme']);
        Tenant::create(['slug' => 'other', 'name' => 'Other']);
        $this->workspace = Workspace::create([
            'tenant_id' => $this->tenant->id, 'slug' => 'default', 'name' => 'Default',
            'vault_path' => storage_path('app/vaults/dropbox-move-'.uniqid()),
        ]);
        $storage = app(VaultStorage::class);
        foreach (['Home.md' => "# Home\n\n[[Ideas/One]]\n", 'Ideas/One.md' => "# One ção\n\nzebra\n"] as $path => $body) {
            $storage->write($this->workspace, $path, $body);
            $this->files[$path] = $body;
        }
        $png = "\x89PNG\r\n\x1a\n".random_bytes(4096);
        app(AttachmentStorage::class)->writeAttachment($this->workspace, $png, '_resources/pic.png', 'image/png');
        $this->files['_resources/pic.png'] = $png;
        ksort($this->files, SORT_STRING);

        $this->store = $this->dropboxStore($this->tenant);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory((string) $this->workspace->vault_path);
        parent::tearDown();
    }

    /** @return array<string, string> */
    private function dropboxFiles(string $prefix): array
    {
        $out = [];
        foreach ($this->dropbox->files as $file) {
            if (str_starts_with($file['display'], '/'.$prefix.'/')) {
                $out[substr($file['display'], strlen($prefix) + 2)] = $file['body'];
            }
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    /** @return array<string, string> */
    private function localFiles(): array
    {
        $root = (string) $this->workspace->vault_path;
        $out = [];
        foreach (File::allFiles($root, true) as $file) {
            $relative = str_replace('\\', '/', $file->getRelativePathname());
            if (! str_starts_with($relative, '.jotter') && ! str_starts_with($relative, '.trash/')) {
                $out[$relative] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    public function test_a_workspace_goes_to_dropbox_and_back_with_every_file_unchanged(): void
    {
        $mover = app(VaultMover::class);
        $downloadsBefore = $this->dropbox->count('files/download');

        $move = $mover->runToCompletion($mover->start($this->workspace, $this->store, 'admin'), 2);

        $this->assertSame(VaultMove::COMPLETED, $move->status, (string) $move->error);
        $workspace = $this->workspace->fresh();
        $this->assertSame($this->store->id, (int) $workspace->vault_store_id);
        $this->assertSame('default-'.$workspace->id, $workspace->vault_prefix);
        $this->assertSame($this->files, $this->dropboxFiles($workspace->vault_prefix));
        foreach ($this->files as $path => $bytes) {
            $this->assertSame(DropboxContentHash::of($bytes), VaultRemoteFile::query()->where('path', $workspace->vault_prefix.'/'.$path)->value('content_hash'));
        }
        $this->assertSame($downloadsBefore, $this->dropbox->count('files/download'), 'Copies are checked by content_hash, not downloaded again.');
        $home = Note::query()->where('workspace_id', $workspace->id)->where('path', 'Home.md')->first();
        $this->assertSame($this->dropbox->files[mb_strtolower('/'.$workspace->vault_prefix.'/Home.md')]['rev'], $home->remote_version);

        // The first pull after the move finds nothing to apply: Jotter wrote every rev.
        $this->newDropboxRequest();
        $this->assertSame(0, app(DropboxSync::class)->pull($this->store->fresh())['applied']);

        // And back, after an edit made in Dropbox meanwhile.
        $mover->finalize($move);
        $this->dropbox->putExternal('/'.$workspace->vault_prefix.'/Ideas/One.md', "# One ção\n\nzebra, edited on the phone\n");
        $this->files['Ideas/One.md'] = "# One ção\n\nzebra, edited on the phone\n";
        $this->newDropboxRequest();

        $back = $mover->runToCompletion($mover->start($workspace, null, 'admin'), 2);

        $this->assertSame(VaultMove::COMPLETED, $back->status, (string) $back->error);
        $this->assertNull($this->workspace->fresh()->vault_store_id);
        $this->assertSame($this->files, $this->localFiles());
        $one = Note::query()->where('workspace_id', $workspace->id)->where('path', 'Ideas/One.md')->first();
        $this->assertStringContainsString('edited on the phone', (string) NoteRevision::query()->where('note_id', $one->id)->latest('id')->value('content'));
    }

    public function test_paths_that_only_differ_in_case_are_refused_before_anything_is_copied(): void
    {
        app(VaultStorage::class)->write($this->workspace, 'home.md', "# lower\n");

        try {
            app(VaultMover::class)->start($this->workspace, $this->store, 'admin');
            $this->fail('Case twins must be refused.');
        } catch (VaultMoveRefused $refused) {
            $this->assertStringContainsString('Home.md / home.md', $refused->getMessage());
        }
        $this->assertSame([], $this->dropbox->files);
        $this->assertSame('active', $this->workspace->fresh()->storage_state);
    }

    public function test_an_account_without_room_is_refused(): void
    {
        $this->dropbox->allocated = 100;

        $this->expectException(VaultMoveRefused::class);
        $this->expectExceptionMessageMatches('/100 bytes free/');
        app(VaultMover::class)->start($this->workspace, $this->store, 'admin');
    }

    public function test_a_store_waiting_for_reconnect_is_refused(): void
    {
        $this->store->forceFill(['status' => TenantVaultStore::STATUS_REAUTH_REQUIRED])->save();

        $this->expectException(VaultMoveRefused::class);
        $this->expectExceptionMessageMatches('/not connected/');
        app(VaultMover::class)->start($this->workspace, $this->store->fresh(), 'admin');
    }

    public function test_backups_skip_dropbox_workspaces_unless_asked(): void
    {
        $mover = app(VaultMover::class);
        $mover->runToCompletion($mover->start($this->workspace, $this->store, 'admin'));
        $this->newDropboxRequest();
        $dir = storage_path('app/backups-test-'.uniqid());
        File::ensureDirectoryExists($dir);

        try {
            $skipped = app(InstanceBackup::class)->create($dir.'/a.zip', withDatabase: false);
            $this->assertSame([['workspace' => 'default', 'driver' => 'dropbox', 'included' => false, 'reason' => 'Dropbox keeps the file versions']], $skipped['remote_vaults']);

            $included = app(InstanceBackup::class)->create($dir.'/b.zip', withDatabase: false, withRemoteVaults: true);
            $this->assertTrue($included['remote_vaults'][0]['included']);
            $this->assertGreaterThanOrEqual(count($this->files), $included['files']);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_deleting_the_organization_revokes_the_token_and_leaves_the_files_in_dropbox(): void
    {
        $mover = app(VaultMover::class);
        $mover->runToCompletion($mover->start($this->workspace, $this->store, 'admin'));
        $prefix = (string) $this->workspace->fresh()->vault_prefix;
        $this->newDropboxRequest();

        $plan = app(TenantDeletion::class)->plan($this->tenant);
        $this->assertContains('Dropbox app folder of Fake', $plan['remote_vaults']);

        $result = app(TenantDeletion::class)->delete($this->tenant->fresh(), 'operator');

        $this->assertTrue($this->dropbox->revoked);
        $this->assertSame($this->files, $this->dropboxFiles($prefix));
        $this->assertSame(0, VaultRemoteFile::query()->count());
        $this->assertSame(0, VaultRemoteCursor::query()->count());
        $this->assertDatabaseHas('audit_log', ['event' => 'vault.remote_erased']);
        $this->assertStringContainsString("files kept in the customer's Dropbox", json_encode($result));
    }

    public function test_a_restore_forgets_the_dropbox_index_so_the_next_pull_reloads_it(): void
    {
        $mover = app(VaultMover::class);
        $mover->runToCompletion($mover->start($this->workspace, $this->store, 'admin'));
        $this->assertGreaterThan(0, VaultRemoteFile::query()->count());

        app(DropboxLifecycle::class)->afterRestore();

        $this->assertSame(0, VaultRemoteFile::query()->where('vault_store_id', $this->store->id)->count());
        $this->assertSame(0, VaultRemoteCursor::query()->count());
    }
}
