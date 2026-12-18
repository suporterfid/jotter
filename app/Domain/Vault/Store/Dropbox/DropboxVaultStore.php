<?php

namespace App\Domain\Vault\Store\Dropbox;

use App\Domain\Vault\Exceptions\VaultNoteNotFound;
use App\Domain\Vault\Store\StoreCapabilities;
use App\Domain\Vault\Store\StoreEntry;
use App\Domain\Vault\Store\StorePage;
use App\Domain\Vault\Store\StoreUnavailable;
use App\Domain\Vault\Store\StoreVersionConflict;
use App\Domain\Vault\Store\VaultPathNormalizer;
use App\Domain\Vault\Store\VaultStore;
use App\Domain\Vault\Store\VaultStoreDrivers;
use App\Domain\Vault\Store\WorkspaceStorageReadOnly;
use App\Models\TenantVaultStore;
use App\Models\VaultRemoteCursor;
use App\Models\VaultRemoteFile;
use App\Models\Workspace;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * One workspace's vault in a Dropbox App folder (#527, plan §5.1–§5.3):
 * `/<workspace prefix>/<path>` inside the app folder of the connected account.
 *
 * - **Synchronous writes** (O3). `files/upload` with `mode=update` + `rev`
 *   when a version is expected, `mode=add` for "must not exist", `overwrite`
 *   otherwise; always `strict_conflict`, never `autorename`. A conflict is
 *   StoreVersionConflict (409); nothing is written over someone else's edit.
 * - **Versions.** StoreEntry::$version is Dropbox's `rev` and stays inside the
 *   storage layer (notes.remote_version). The editor, MCP and WebDAV keep
 *   comparing the SHA-256 of the content, as on every other driver.
 * - **Listing.** `list_folder` is not sorted, so list() is served from the
 *   `vault_remote_files` index (store-relative paths). The index is loaded
 *   with one recursive `list_folder` the first time a workspace prefix is
 *   listed, and kept by this driver's own writes; the change feed that keeps
 *   it current for edits made in Dropbox is the pull (#528).
 * - Reads are memoized for the request (the factory is a scoped singleton).
 */
class DropboxVaultStore implements VaultStore
{
    public const MAX_FILE_BYTES = 150 * 1024 * 1024;

    private const MEMO_MAX_BYTES = 2 * 1024 * 1024;

    private const MEMO_MAX_ENTRIES = 64;

    private const SEED_PAGE = 2000;

    /** @var array<string, string> */
    private array $bodies = [];

    /** @var array<string, StoreEntry|false> */
    private array $stats = [];

    public function __construct(
        private readonly DropboxClient $client,
        private readonly string $prefix,
        private readonly Workspace $workspace,
        private readonly TenantVaultStore $record,
    ) {}

    public function driver(): string
    {
        return VaultStoreDrivers::DROPBOX;
    }

    /** The workspace folder inside the app folder ('' only for a store-wide view). */
    public function prefix(): string
    {
        return $this->prefix;
    }

    public function read(string $path): string
    {
        $path = $this->normalize($path);
        if (isset($this->bodies[$path])) {
            return $this->bodies[$path];
        }

        try {
            [$body, $metadata] = $this->call(fn (): array => $this->client->download($this->dropboxPath($path)));
        } catch (DropboxApiError $error) {
            if ($error->notFound()) {
                $this->stats[$path] = false;
                throw new VaultNoteNotFound($path);
            }
            throw $error;
        }

        if ($metadata !== []) {
            $this->stats[$path] = $this->indexFile($path, $metadata);
        }
        $this->remember($path, $body);

        return $body;
    }

    public function readStream(string $path)
    {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $this->read($path));
        rewind($stream);

        return $stream;
    }

    public function stat(string $path): ?StoreEntry
    {
        $path = $this->normalize($path);
        if (array_key_exists($path, $this->stats)) {
            return $this->stats[$path] ?: null;
        }

        $metadata = $this->metadata($path);
        if ($metadata === null || ($metadata['.tag'] ?? '') !== 'file') {
            if ($metadata === null) {
                $this->unindex($path);
            }
            $this->stats[$path] = false;

            return null;
        }

        return $this->stats[$path] = $this->indexFile($path, $metadata);
    }

    public function exists(string $path): bool
    {
        return $this->stat($path) !== null;
    }

    public function mimeType(string $path): ?string
    {
        $sample = substr($this->read($path), 0, 4096);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($sample);

        return is_string($mime) ? $mime : null;
    }

    public function isDirectory(string $path): bool
    {
        $path = $this->normalizeDirectory($path);
        if ($path === '') {
            return true;
        }

        return ($this->metadata($path)['.tag'] ?? '') === 'folder';
    }

    public function write(string $path, string $contents, ?string $expectedVersion = null): StoreEntry
    {
        $path = $this->normalize($path);
        $this->assertWritable();
        if (strlen($contents) > self::MAX_FILE_BYTES) {
            throw new \RuntimeException("Vault file [{$path}] is larger than Dropbox's single upload limit (150 MB).");
        }

        $mode = match (true) {
            $expectedVersion === null => 'overwrite',
            $expectedVersion === '' => 'add',
            default => ['.tag' => 'update', 'update' => $expectedVersion],
        };

        try {
            $metadata = $this->call(fn (): array => $this->client->upload([
                'path' => $this->dropboxPath($path),
                'mode' => $mode,
                'autorename' => false,
                'mute' => true,
                // A stale rev, or "add" over identical content, is still a conflict.
                'strict_conflict' => true,
            ], $contents));
        } catch (DropboxApiError $error) {
            $this->forget($path);
            if ($expectedVersion !== null && $error->conflict() && ! str_contains($error->summary, 'conflict/folder')) {
                throw new StoreVersionConflict($path, $expectedVersion === '' ? null : $expectedVersion, $this->stat($path)?->version);
            }
            throw new \RuntimeException("Dropbox refused to write [{$path}]: {$error->summary}", 0, $error);
        }

        $entry = $this->indexFile($path, $metadata);
        $this->stats[$path] = $entry;
        $this->remember($path, $contents);
        $this->markHealthy();

        return $entry;
    }

    public function writeStream(string $path, $stream): StoreEntry
    {
        $contents = stream_get_contents($stream);
        if ($contents === false) {
            throw new \RuntimeException("Could not read the upload for [{$path}].");
        }

        return $this->write($path, $contents);
    }

    public function delete(string $path, ?string $expectedVersion = null): void
    {
        $path = $this->normalize($path);
        $this->assertWritable();

        // Always conditional on the rev just seen, so a folder or a newer edit is never removed by mistake.
        $this->forget($path);
        $current = $this->stat($path);
        if ($current === null) {
            throw new VaultNoteNotFound($path);
        }
        if ($expectedVersion !== null && $expectedVersion !== $current->version) {
            throw new StoreVersionConflict($path, $expectedVersion, $current->version);
        }

        try {
            $this->call(fn (): array => $this->client->rpc('files/delete_v2', [
                'path' => $this->dropboxPath($path),
                'parent_rev' => $current->version,
            ]));
        } catch (DropboxApiError $error) {
            $this->forget($path);
            if ($expectedVersion === null && $error->notFound()) {
                $this->unindex($path);
                throw new VaultNoteNotFound($path);
            }
            // Changed or removed between the stat and the delete.
            throw new StoreVersionConflict($path, $expectedVersion ?? $current->version, $this->stat($path)?->version);
        }

        $this->unindex($path);
        $this->forget($path);
        $this->stats[$path] = false;
    }

    public function move(string $from, string $to): void
    {
        $from = $this->normalize($from);
        $to = $this->normalize($to);
        $this->assertWritable();
        if ($this->stat($from) === null) {
            throw new VaultNoteNotFound($from);
        }

        try {
            $result = $this->call(fn (): array => $this->client->rpc('files/move_v2', [
                'from_path' => $this->dropboxPath($from),
                'to_path' => $this->dropboxPath($to),
                'autorename' => false,
                'allow_ownership_transfer' => false,
            ]));
        } catch (DropboxApiError $error) {
            $this->forget($from);
            $this->forget($to);
            if ($error->is('from_lookup/not_found')) {
                throw new VaultNoteNotFound($from);
            }
            if ($error->is('to/conflict')) {
                throw new \RuntimeException("Vault file [{$to}] already exists.", 0, $error);
            }
            throw new \RuntimeException("Dropbox refused to move [{$from}] to [{$to}]: {$error->summary}", 0, $error);
        }

        $this->unindex($from);
        $this->forget($from);
        $this->forget($to);
        $this->stats[$from] = false;
        $metadata = (array) ($result['metadata'] ?? []);
        if (($metadata['.tag'] ?? 'file') === 'file' && isset($metadata['rev'])) {
            $this->stats[$to] = $this->indexFile($to, $metadata);
        }
    }

    public function list(string $prefix = '', ?string $cursor = null, int $limit = 1000): StorePage
    {
        $limit = max(1, $limit);
        $prefix = $this->normalizeDirectory($prefix);
        $this->ensureIndexed();

        $query = VaultRemoteFile::query()->where('vault_store_id', $this->record->id);
        $scope = $this->key($prefix);
        if ($scope !== '') {
            $query->where('path', 'like', self::likeEscape($scope).'/%');
        }
        if ($cursor !== null && $cursor !== '') {
            $query->where('path', '>', $this->key($cursor));
        }

        $rows = $query->orderBy('path')->limit($limit + 1)->get(['path', 'rev', 'size', 'updated_at']);
        $more = $rows->count() > $limit;

        $entries = [];
        foreach ($rows->take($limit) as $row) {
            $relative = $this->relative((string) $row->path);
            if ($relative !== null) {
                $entries[] = new StoreEntry($relative, (int) $row->size, $row->rev, $row->updated_at?->getTimestamp());
            }
        }

        $last = end($entries);

        return new StorePage($entries, $more && $last !== false ? $last->path : null);
    }

    public function makeDirectory(string $path): void
    {
        $path = $this->normalizeDirectory($path);
        $target = $this->dropboxPath($path);
        if ($target === '') {
            return;
        }

        try {
            $this->call(fn (): array => $this->client->rpc('files/create_folder_v2', ['path' => $target, 'autorename' => false]));
        } catch (DropboxApiError $error) {
            if ($error->is('path/conflict/folder')) {
                return;
            }
            throw new \RuntimeException("Dropbox refused to create the folder [{$path}]: {$error->summary}", 0, $error);
        }
    }

    public function deleteDirectory(string $path): void
    {
        $path = $this->normalizeDirectory($path);
        $this->assertWritable();
        $target = $this->dropboxPath($path);
        if ($target === '') {
            throw new \RuntimeException('Refusing to empty a whole Dropbox app folder: the store has no workspace prefix.');
        }

        try {
            $this->call(fn (): array => $this->client->rpc('files/delete_v2', ['path' => $target]));
        } catch (DropboxApiError $error) {
            if (! $error->notFound()) {
                throw new \RuntimeException("Dropbox refused to delete the folder [{$path}]: {$error->summary}", 0, $error);
            }
        }

        $key = $this->key($path);
        VaultRemoteFile::query()->where('vault_store_id', $this->record->id)
            ->where('path', 'like', self::likeEscape($key).'/%')->delete();
        $this->bodies = [];
        $this->stats = [];
    }

    public function capabilities(): StoreCapabilities
    {
        return new StoreCapabilities(
            conditionalWrite: true,
            emptyDirs: true,
            maxFileBytes: self::MAX_FILE_BYTES,
            writeBehind: false,
            presignedUrls: false,
        );
    }

    /** Dropbox's `content_hash` of a file as last written or seen (index), for `vault:move` checks. */
    public function contentHash(string $path): ?string
    {
        $path = $this->normalize($path);
        if ($this->record->id === null) {
            return null;
        }
        $hash = VaultRemoteFile::query()->where('vault_store_id', $this->record->id)->where('path', $this->key($path))->value('content_hash');

        return is_string($hash) && $hash !== '' ? $hash : null;
    }

    /**
     * Free bytes in the account (`users/get_space_usage`), or null when Dropbox
     * does not say (team space with no per-member quota).
     */
    public function spaceAvailable(): ?int
    {
        $usage = $this->call(fn (): array => $this->client->rpc('users/get_space_usage'));
        $allocation = (array) ($usage['allocation'] ?? []);

        return match ((string) ($allocation['.tag'] ?? '')) {
            'individual' => isset($allocation['allocated']) ? max(0, (int) $allocation['allocated'] - (int) ($usage['used'] ?? 0)) : null,
            // A team member: their own limit when the admin set one, else what the team has left.
            'team' => (int) ($allocation['user_within_team_space_allocated'] ?? 0) > 0
                ? max(0, (int) $allocation['user_within_team_space_allocated'] - (int) ($allocation['user_within_team_space_used_cached'] ?? 0))
                : (isset($allocation['allocated']) ? max(0, (int) $allocation['allocated'] - (int) ($allocation['used'] ?? 0)) : null),
            default => null,
        };
    }

    /**
     * Load the index of this workspace prefix from Dropbox once (recursive
     * `list_folder`), keeping the change cursor for the pull (#528).
     */
    public function ensureIndexed(): void
    {
        if ($this->record->id === null) {
            return;
        }
        $seeded = VaultRemoteCursor::query()->where('vault_store_id', $this->record->id)->where('prefix', $this->prefix)
            ->whereNotNull('seeded_at')->exists();
        if ($seeded) {
            return;
        }

        try {
            Cache::lock('dropbox-index:'.$this->record->id.':'.sha1($this->prefix), 120)->block(30, function (): void {
                $state = VaultRemoteCursor::query()->firstOrCreate(['vault_store_id' => $this->record->id, 'prefix' => $this->prefix]);
                if ($state->seeded_at !== null) {
                    return;
                }
                [$entries, $cursor] = $this->fullListing();
                $files = [];
                foreach ($entries as $relative => $entry) {
                    $files[] = [
                        'path' => $this->key($relative),
                        'rev' => (string) $entry['rev'],
                        'content_hash' => isset($entry['content_hash']) ? (string) $entry['content_hash'] : null,
                        'size' => (int) ($entry['size'] ?? 0),
                    ];
                }

                DB::transaction(function () use ($files, $cursor, $state): void {
                    $query = VaultRemoteFile::query()->where('vault_store_id', $this->record->id);
                    if ($this->prefix !== '') {
                        $query->where('path', 'like', self::likeEscape($this->prefix).'/%');
                    }
                    $query->delete();
                    $now = now();
                    foreach (array_chunk($files, 500) as $chunk) {
                        VaultRemoteFile::query()->insert(array_map(fn (array $file): array => $file + [
                            'vault_store_id' => $this->record->id,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ], $chunk));
                    }
                    $state->forceFill(['cursor' => $cursor, 'seeded_at' => $now])->save();
                });
            });
        } catch (LockTimeoutException) {
            throw new StoreUnavailable(__('messages.vault_store_unavailable').' (Dropbox index is still loading)');
        }
    }

    /**
     * Every downloadable file under the workspace folder, keyed by workspace
     * path, and the change cursor to continue from. Unsafe paths are skipped.
     *
     * @return array{0: array<string, array<string, mixed>>, 1: ?string, 2: list<string>}
     */
    public function fullListing(): array
    {
        try {
            $page = $this->call(fn (): array => $this->client->rpc('files/list_folder', [
                'path' => $this->dropboxPath(''),
                'recursive' => true,
                'include_deleted' => false,
                'include_non_downloadable_files' => false,
                'limit' => self::SEED_PAGE,
            ]));
        } catch (DropboxApiError $error) {
            if ($error->notFound()) {
                // The workspace folder does not exist yet: an empty vault.
                return [[], null, []];
            }
            throw $error;
        }

        $files = [];
        $ignored = [];
        while (true) {
            foreach ((array) ($page['entries'] ?? []) as $entry) {
                if (($entry['.tag'] ?? '') !== 'file' || ! isset($entry['rev'])) {
                    continue;
                }
                $display = (string) ($entry['path_display'] ?? '');
                $relative = $this->relativeFromDropbox($display);
                if ($relative !== null) {
                    $files[$relative] = (array) $entry;
                } else {
                    $ignored[] = $display;
                }
            }
            if (! ($page['has_more'] ?? false)) {
                break;
            }
            $cursor = (string) ($page['cursor'] ?? '');
            $page = $this->call(fn (): array => $this->client->rpc('files/list_folder/continue', ['cursor' => $cursor]));
        }

        return [$files, isset($page['cursor']) ? (string) $page['cursor'] : null, $ignored];
    }

    /**
     * Download a file Dropbox reported, by the path Dropbox gave (pull, #528):
     * it may differ from Jotter's path in case or Unicode form.
     *
     * @param  array<string, mixed>  $entry
     */
    public function readReported(string $path, array $entry): string
    {
        $remote = (string) ($entry['path_lower'] ?? $entry['path_display'] ?? $this->dropboxPath($path));
        [$body, $metadata] = $this->call(fn (): array => $this->client->download($remote));
        $this->forget($path);
        if ($metadata !== []) {
            $this->stats[$path] = $this->indexFile($path, $metadata);
        }
        $this->remember($path, $body);

        return $body;
    }

    /**
     * One page of changes after $cursor (`list_folder/continue`).
     *
     * @return array{entries: list<array<string, mixed>>, cursor: string, has_more: bool}
     *
     * @throws DropboxApiError `reset/` when the cursor expired: list everything again
     */
    public function changesSince(string $cursor): array
    {
        $page = $this->call(fn (): array => $this->client->rpc('files/list_folder/continue', ['cursor' => $cursor]));

        return [
            'entries' => array_values((array) ($page['entries'] ?? [])),
            'cursor' => (string) ($page['cursor'] ?? $cursor),
            'has_more' => (bool) ($page['has_more'] ?? false),
        ];
    }

    /**
     * Record a file Dropbox reported (pull, #528) in the index and drop the memo.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function rememberRemote(string $path, array $metadata): StoreEntry
    {
        $this->forget($path);

        return $this->indexFile($path, $metadata);
    }

    /** Forget a file or a whole folder Dropbox reported deleted; returns the index paths removed (workspace-relative). */
    public function forgetRemote(string $path): array
    {
        $this->bodies = [];
        $this->stats = [];
        if ($this->record->id === null) {
            return [];
        }
        $key = $this->key($path);
        $rows = VaultRemoteFile::query()->where('vault_store_id', $this->record->id)
            ->where(fn ($q) => $q->whereRaw('LOWER(path) = ?', [mb_strtolower($key)])
                ->orWhereRaw('LOWER(path) LIKE ?', [self::likeEscape(mb_strtolower($key)).'/%']))
            ->get(['id', 'path']);
        VaultRemoteFile::query()->whereIn('id', $rows->pluck('id'))->delete();

        return $rows->map(fn ($row): ?string => $this->relative((string) $row->path))->filter()->values()->all();
    }

    /**
     * The indexed workspace files: path => rev.
     *
     * @return array<string, string>
     */
    public function indexedRevs(): array
    {
        $query = VaultRemoteFile::query()->where('vault_store_id', $this->record->id);
        if ($this->prefix !== '') {
            $query->where('path', 'like', self::likeEscape($this->prefix).'/%');
        }
        $out = [];
        foreach ($query->get(['path', 'rev']) as $row) {
            $relative = $this->relative((string) $row->path);
            if ($relative !== null) {
                $out[$relative] = (string) $row->rev;
            }
        }

        return $out;
    }

    /** The index path that matches $path ignoring case (Dropbox is case-insensitive), or $path. */
    public function indexedPath(string $path): string
    {
        if ($this->record->id === null) {
            return $path;
        }
        $key = $this->key($path);
        $found = VaultRemoteFile::query()->where('vault_store_id', $this->record->id)
            ->whereRaw('LOWER(path) = ?', [mb_strtolower($key)])->value('path');

        return $found === null ? $path : ($this->relative((string) $found) ?? $path);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function metadata(string $path): ?array
    {
        try {
            return $this->call(fn (): array => $this->client->rpc('files/get_metadata', ['path' => $this->dropboxPath($path)]));
        } catch (DropboxApiError $error) {
            if ($error->notFound()) {
                return null;
            }
            throw $error;
        }
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function indexFile(string $path, array $metadata): StoreEntry
    {
        $rev = (string) ($metadata['rev'] ?? '');
        $size = (int) ($metadata['size'] ?? 0);
        $modified = isset($metadata['server_modified']) ? strtotime((string) $metadata['server_modified']) : false;

        if ($this->record->id !== null && $rev !== '') {
            VaultRemoteFile::query()->updateOrCreate(
                ['vault_store_id' => $this->record->id, 'path' => $this->key($path)],
                ['rev' => $rev, 'content_hash' => isset($metadata['content_hash']) ? (string) $metadata['content_hash'] : null, 'size' => $size],
            );
        }

        return new StoreEntry($path, $size, $rev !== '' ? $rev : null, $modified === false ? null : $modified);
    }

    private function unindex(string $path): void
    {
        if ($this->record->id !== null) {
            VaultRemoteFile::query()->where('vault_store_id', $this->record->id)->where('path', $this->key($path))->delete();
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function call(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (StoreUnavailable $exception) {
            $this->markDegraded();
            throw $exception;
        }
    }

    private function assertWritable(): void
    {
        if ($this->record->id === null || $this->workspace->id === null) {
            return;
        }
        $status = TenantVaultStore::query()->whereKey($this->record->id)->value('status');
        if ($status === TenantVaultStore::STATUS_REAUTH_REQUIRED || $status === TenantVaultStore::STATUS_FAILED) {
            throw new WorkspaceStorageReadOnly((int) $this->record->id, '', 'messages.vault_store_reauth_required');
        }
    }

    private function markDegraded(): void
    {
        if ($this->workspace->id === null) {
            return;
        }
        Workspace::query()->whereKey($this->workspace->id)->where('vault_store_id', $this->record->id)
            ->where('storage_state', 'active')->update(['storage_state' => 'degraded']);
        $this->workspace->storage_state = 'degraded';
    }

    private function markHealthy(): void
    {
        if ($this->workspace->id === null || $this->workspace->storage_state !== 'degraded') {
            return;
        }
        Workspace::query()->whereKey($this->workspace->id)->where('storage_state', 'degraded')->update(['storage_state' => 'active']);
        $this->workspace->storage_state = 'active';
    }

    private function remember(string $path, string $body): void
    {
        if (strlen($body) > self::MEMO_MAX_BYTES) {
            return;
        }
        if (count($this->bodies) >= self::MEMO_MAX_ENTRIES) {
            array_shift($this->bodies);
        }
        $this->bodies[$path] = $body;
    }

    private function forget(string $path): void
    {
        unset($this->bodies[$path], $this->stats[$path]);
    }

    private function normalize(string $path): string
    {
        return VaultPathNormalizer::normalize($path, nfc: true, workspaceId: (int) $this->workspace->id);
    }

    private function normalizeDirectory(string $path): string
    {
        return VaultPathNormalizer::normalize($path, nfc: true, workspaceId: (int) $this->workspace->id, allowRoot: true);
    }

    /** Store-relative path, as kept in the index. */
    private function key(string $path): string
    {
        return ltrim($this->prefix.($path === '' ? '' : '/'.$path), '/');
    }

    /** Path in the Dropbox API ('' is the app folder root). */
    private function dropboxPath(string $path): string
    {
        $key = $this->key($path);

        return $key === '' ? '' : '/'.$key;
    }

    private function relative(string $key): ?string
    {
        if ($this->prefix === '') {
            return $key;
        }

        return str_starts_with($key, $this->prefix.'/') ? substr($key, strlen($this->prefix) + 1) : null;
    }

    /** A `path_display` from Dropbox back to a workspace path, or null outside it or unsafe. */
    public function relativeFromDropbox(string $display): ?string
    {
        $display = ltrim($display, '/');
        // Dropbox is case-insensitive: the workspace folder may come back with another case.
        if ($this->prefix === '') {
            $relative = $display;
        } elseif (strncasecmp($display, $this->prefix.'/', strlen($this->prefix) + 1) === 0) {
            $relative = substr($display, strlen($this->prefix) + 1);
        } else {
            return null;
        }
        if ($relative === '') {
            return null;
        }
        try {
            return $this->normalize($relative);
        } catch (\Throwable) {
            return null;
        }
    }

    private static function likeEscape(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
