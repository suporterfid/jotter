<?php

namespace Tests\Feature;

use App\Domain\Vault\Store\StoreCapabilities;
use App\Domain\Vault\Store\StoreEntry;
use App\Domain\Vault\Store\StorePage;
use App\Domain\Vault\Store\VaultStore;
use App\Domain\Vault\Store\VaultStoreResolver;
use App\Domain\Vault\VaultReindexer;
use App\Models\Note;
use App\Models\Tenant;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The reindexer must only trash a note when its store says the file is gone,
 * bring such a note back when the file returns, and never let one workspace
 * stop the hourly `vault:reindex --all` (AI Brain report audit, 2026-12-18).
 */
final class VaultReindexerFailureTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $vaults = [];

    /** @var array<int, array{exists?: list<string>, list?: bool}> workspace id => what fails */
    private array $failures = [];

    protected function setUp(): void
    {
        parent::setUp();
        $failures = &$this->failures;
        $this->app->instance(VaultStoreResolver::class, new class($failures) extends VaultStoreResolver
        {
            /** @param array<int, array{exists?: list<string>, list?: bool}> $failures */
            public function __construct(private array &$failures)
            {
                parent::__construct();
            }

            public function for(Workspace $workspace): VaultStore
            {
                return new FlakyStore(parent::for($workspace), $this->failures[(int) $workspace->id] ?? []);
            }
        });
    }

    protected function tearDown(): void
    {
        foreach ($this->vaults as $path) {
            foreach (glob($path.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($path);
        }
        parent::tearDown();
    }

    public function test_a_failed_existence_check_keeps_the_note(): void
    {
        $workspace = $this->workspace('keep', ['a.md' => "# A\n", 'b.md' => "# B\n"]);
        app(VaultReindexer::class)->reindex($workspace);

        $this->failures[$workspace->id] = ['exists' => ['a.md']];
        $result = app(VaultReindexer::class)->reindex($workspace);

        $this->assertSame(0, $result['removed']);
        $this->assertSame(2, Note::query()->where('workspace_id', $workspace->id)->count());
        $this->assertSame(0, Note::onlyTrashed()->count());
    }

    public function test_a_file_that_comes_back_restores_its_note_instead_of_failing(): void
    {
        $workspace = $this->workspace('back', ['a.md' => "# A\n", 'b.md' => "# B\n"]);
        $reindexer = app(VaultReindexer::class);
        $reindexer->reindex($workspace);
        $id = Note::query()->where('path', 'b.md')->value('id');

        unlink($workspace->vault_path.'/b.md');
        $this->assertSame(1, $reindexer->reindex($workspace)['removed']);
        $this->assertTrue(Note::withTrashed()->find($id)->trashed());

        file_put_contents($workspace->vault_path.'/b.md', "# B again\n");
        $reindexer->reindex($workspace);

        $note = Note::query()->where('workspace_id', $workspace->id)->where('path', 'b.md')->sole();
        $this->assertSame($id, $note->id, 'The same note comes back, with its history.');
        $this->assertSame('B again', $note->title);
        $this->assertSame(2, Note::withTrashed()->where('workspace_id', $workspace->id)->count());
    }

    public function test_one_failing_workspace_does_not_stop_the_others(): void
    {
        $broken = $this->workspace('broken', ['a.md' => "# A\n"]);
        $healthy = $this->workspace('healthy', ['h.md' => "# H\n"]);
        $this->failures[$broken->id] = ['list' => true];

        $this->artisan('vault:reindex', ['--all' => true])
            ->expectsOutputToContain("Failed workspace {$broken->id} (broken)")
            ->assertFailed();

        $this->assertDatabaseHas('notes', ['workspace_id' => $healthy->id, 'path' => 'h.md', 'deleted_at' => null]);
    }

    /** @param array<string, string> $files */
    private function workspace(string $slug, array $files): Workspace
    {
        $path = storage_path('app/vaults/reindex_failure_'.$slug.'_'.uniqid());
        mkdir($path, 0755, true);
        $this->vaults[] = $path;
        foreach ($files as $name => $contents) {
            file_put_contents($path.'/'.$name, $contents);
        }
        $tenant = Tenant::query()->firstOrCreate(['slug' => 'reindex-failure'], ['name' => 'Reindex failure']);

        return Workspace::create(['tenant_id' => $tenant->id, 'slug' => $slug, 'name' => ucfirst($slug), 'vault_path' => $path]);
    }
}

/** A store that fails like a broken driver would: not an outage, just an error. */
final class FlakyStore implements VaultStore
{
    /** @param array{exists?: list<string>, list?: bool} $fail */
    public function __construct(private readonly VaultStore $inner, private readonly array $fail) {}

    public function driver(): string
    {
        return $this->inner->driver();
    }

    public function read(string $path): string
    {
        return $this->inner->read($path);
    }

    public function readStream(string $path)
    {
        return $this->inner->readStream($path);
    }

    public function stat(string $path): ?StoreEntry
    {
        return $this->inner->stat($path);
    }

    public function exists(string $path): bool
    {
        if (in_array($path, $this->fail['exists'] ?? [], true)) {
            throw new \RuntimeException("permission denied: {$path}");
        }

        return $this->inner->exists($path);
    }

    public function mimeType(string $path): ?string
    {
        return $this->inner->mimeType($path);
    }

    public function isDirectory(string $path): bool
    {
        return $this->inner->isDirectory($path);
    }

    public function write(string $path, string $contents, ?string $expectedVersion = null): StoreEntry
    {
        return $this->inner->write($path, $contents, $expectedVersion);
    }

    public function writeStream(string $path, $stream): StoreEntry
    {
        return $this->inner->writeStream($path, $stream);
    }

    public function delete(string $path, ?string $expectedVersion = null): void
    {
        $this->inner->delete($path, $expectedVersion);
    }

    public function move(string $from, string $to): void
    {
        $this->inner->move($from, $to);
    }

    public function list(string $prefix = '', ?string $cursor = null, int $limit = 1000): StorePage
    {
        if ($this->fail['list'] ?? false) {
            throw new \RuntimeException('listing failed');
        }

        return $this->inner->list($prefix, $cursor, $limit);
    }

    public function makeDirectory(string $path): void
    {
        $this->inner->makeDirectory($path);
    }

    public function deleteDirectory(string $path): void
    {
        $this->inner->deleteDirectory($path);
    }

    public function capabilities(): StoreCapabilities
    {
        return $this->inner->capabilities();
    }
}
