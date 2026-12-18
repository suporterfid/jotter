<?php

namespace App\Domain\Vault\Store\Dropbox;

use App\Domain\Audit\AuditEvent;
use App\Domain\Audit\AuditRecorder;
use App\Domain\Links\WikilinkProjector;
use App\Domain\Vault\MarkdownDocument;
use App\Domain\Vault\NoteProjector;
use App\Domain\Vault\NoteRevisions;
use App\Domain\Vault\Store\GitHub\GitHubSyncNotifier;
use App\Domain\Vault\Store\StoreUnavailable;
use App\Domain\Vault\Store\WorkspaceStorageReadOnly;
use App\Models\Attachment;
use App\Models\Note;
use App\Models\TenantVaultStore;
use App\Models\VaultRemoteCursor;
use App\Models\VaultSyncState;
use App\Models\Workspace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Brings edits made in Dropbox into Jotter (#528, plan §5.4–§5.5).
 *
 * For each workspace of the store: `list_folder/continue` from the
 * workspace's cursor until `has_more=false`; a `reset` (expired cursor), or a
 * workspace never listed, compares a full `list_folder` with the index.
 * A file whose `rev` equals the index is Jotter's own write or a repeated
 * delivery and is skipped, so a webhook delivered twice adds no revision.
 * Changed notes are downloaded, projected and get a revision by `dropbox`.
 *
 * **Mass-deletion guard:** when one pull would remove more than half of a
 * workspace's files (and at least MASS_DELETION_MIN of them), nothing is
 * applied: the store turns `failed` (writes 423), the cursor stays, and the
 * organization's admins are told. `vault:pull --store=ID --accept-deletions`
 * applies it once an admin confirms the files really were removed.
 */
class DropboxSync
{
    public const MASS_DELETION_MIN = 10;

    public const ACTOR = 'dropbox';

    public function __construct(
        private readonly DropboxStoreFactory $factory,
        private readonly NoteProjector $projector = new NoteProjector,
        private readonly NoteRevisions $revisions = new NoteRevisions,
        private readonly WikilinkProjector $wikilinks = new WikilinkProjector,
        private readonly AuditRecorder $audit = new AuditRecorder,
        private readonly GitHubSyncNotifier $notifier = new GitHubSyncNotifier,
    ) {}

    /**
     * @return array{status: string, applied: int, deleted: int, conflicts: int}
     */
    public function pull(TenantVaultStore $record, ?int $maxFiles = null, ?float $deadline = null, bool $acceptDeletions = false): array
    {
        $lock = Cache::lock('vault-sync:'.$record->id, 300);
        if (! $lock->get()) {
            VaultSyncState::for($record)->forceFill(['pull_pending' => true])->save();

            return ['status' => 'locked', 'applied' => 0, 'deleted' => 0, 'conflicts' => 0];
        }

        try {
            return $this->pullLocked($record->fresh() ?? $record, $maxFiles, $deadline, $acceptDeletions);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{status: string, applied: int, deleted: int, conflicts: int}
     */
    private function pullLocked(TenantVaultStore $record, ?int $maxFiles, ?float $deadline, bool $acceptDeletions): array
    {
        $state = VaultSyncState::for($record);
        if ($record->status === TenantVaultStore::STATUS_REAUTH_REQUIRED) {
            return ['status' => 'reauth_required', 'applied' => 0, 'deleted' => 0, 'conflicts' => 0];
        }
        if ($record->status === TenantVaultStore::STATUS_FAILED && ! $acceptDeletions) {
            return ['status' => 'failed', 'applied' => 0, 'deleted' => 0, 'conflicts' => 0];
        }

        $applied = 0;
        $deleted = 0;
        $complete = true;
        $status = 'pulled';
        $workspaces = Workspace::query()->where('vault_store_id', $record->id)->whereNotNull('vault_prefix')->orderBy('id')->get();

        try {
            foreach ($workspaces as $workspace) {
                $budget = $maxFiles === null ? null : max(0, $maxFiles - $applied);
                $result = $this->pullWorkspace($record, $workspace, $budget, $deadline, $acceptDeletions, $state);
                $applied += $result['applied'];
                $deleted += $result['deleted'];
                if ($result['status'] === 'mass_deletion') {
                    $status = 'mass_deletion';
                    $complete = false;
                    break;
                }
                if ($result['status'] === 'partial') {
                    $complete = false;
                    $status = 'partial';
                    break;
                }
            }
        } catch (StoreUnavailable|WorkspaceStorageReadOnly $exception) {
            $state->forceFill(['pull_pending' => true, 'last_pull_at' => now(), 'last_error' => mb_substr($exception->getMessage(), 0, 1000)])->save();

            return ['status' => 'unavailable', 'applied' => $applied, 'deleted' => $deleted, 'conflicts' => 0];
        }

        $state->forceFill([
            'initialized' => true,
            'last_pull_at' => now(),
            'pull_pending' => ! $complete && $status !== 'mass_deletion',
            'last_error' => $complete ? null : $state->last_error,
        ])->save();

        if ($acceptDeletions && $complete && $record->fresh()?->status === TenantVaultStore::STATUS_FAILED) {
            $this->markHealthy($record);
        }

        return ['status' => $status, 'applied' => $applied, 'deleted' => $deleted, 'conflicts' => 0];
    }

    /**
     * @return array{status: string, applied: int, deleted: int}
     */
    private function pullWorkspace(TenantVaultStore $record, Workspace $workspace, ?int $maxFiles, ?float $deadline, bool $acceptDeletions, VaultSyncState $state): array
    {
        $store = $this->factory->store($record, $workspace, (string) $workspace->vault_prefix);
        $cursorRow = VaultRemoteCursor::query()->firstOrCreate(['vault_store_id' => $record->id, 'prefix' => $store->prefix()]);
        $known = $store->indexedRevs();
        $knownByLower = [];
        foreach (array_keys($known) as $path) {
            $knownByLower[mb_strtolower((string) $path)] = (string) $path;
        }

        // path (lower case) => ['path' => workspace path, 'entry' => metadata|null (null = deleted)]
        $events = [];
        $nextCursor = null;
        $full = $cursorRow->seeded_at === null || $cursorRow->cursor === null;
        $listed = true;

        if (! $full) {
            $cursor = (string) $cursorRow->cursor;
            try {
                do {
                    if ($deadline !== null && microtime(true) > $deadline) {
                        $listed = false;
                        break;
                    }
                    $page = $store->changesSince($cursor);
                    foreach ($page['entries'] as $entry) {
                        $this->collect($store, $events, $knownByLower, (array) $entry, $state);
                    }
                    $cursor = $page['cursor'];
                } while ($page['has_more']);
                $nextCursor = $cursor;
            } catch (DropboxApiError $error) {
                if (! $error->is('reset')) {
                    throw new StoreUnavailable(__('messages.vault_store_unavailable').' ('.$error->getMessage().')', 0, $error);
                }
                $full = true;
                $events = [];
            }
        }

        if ($full) {
            [$files, $nextCursor, $ignored] = $store->fullListing();
            foreach ($ignored as $display) {
                $state->addWarning('ignored:'.$display, ['type' => 'ignored', 'path' => $display, 'reason' => 'path not supported']);
            }
            $state->save();
            $seen = [];
            foreach ($files as $relative => $entry) {
                $lower = mb_strtolower((string) $relative);
                $seen[$lower] = true;
                $path = $knownByLower[$lower] ?? (string) $relative;
                if (($known[$path] ?? null) !== (string) $entry['rev']) {
                    $events[$lower] = ['path' => $path, 'entry' => $entry];
                }
            }
            foreach ($knownByLower as $lower => $path) {
                if (! isset($seen[$lower])) {
                    $events[$lower] = ['path' => $path, 'entry' => null];
                }
            }
        }

        $removals = array_filter($events, static fn (array $event): bool => $event['entry'] === null);
        $total = count($known);
        if (! $acceptDeletions && $total >= self::MASS_DELETION_MIN && count($removals) * 2 > $total) {
            $this->refuseMassDeletion($record, $workspace, count($removals), $total);

            return ['status' => 'mass_deletion', 'applied' => 0, 'deleted' => 0];
        }

        ksort($events, SORT_STRING);
        $applied = 0;
        $deleted = 0;
        $markdown = false;
        $complete = $listed;
        foreach ($events as $event) {
            if (($maxFiles !== null && $applied + $deleted >= $maxFiles) || ($deadline !== null && microtime(true) > $deadline)) {
                $complete = false;
                break;
            }
            if ($event['entry'] === null) {
                $deleted += $this->applyDelete($store, $workspace, $event['path']);
            } else {
                $outcome = $this->applyFile($store, $workspace, $event['path'], $event['entry'], $known);
                if ($outcome !== null) {
                    $applied++;
                    $markdown = $markdown || $outcome;
                }
            }
        }

        if ($markdown) {
            $this->wikilinks->resolveWorkspaceLinks($workspace);
        }
        if ($complete) {
            $cursorRow->forceFill(['cursor' => $nextCursor, 'seeded_at' => $cursorRow->seeded_at ?? now()])->save();
        }

        return ['status' => $complete ? 'pulled' : 'partial', 'applied' => $applied, 'deleted' => $deleted];
    }

    /**
     * One `list_folder/continue` entry: the last event per path wins.
     *
     * @param  array<string, array{path: string, entry: array<string, mixed>|null}>  $events
     * @param  array<string, string>  $knownByLower
     * @param  array<string, mixed>  $entry
     */
    private function collect(DropboxVaultStore $store, array &$events, array $knownByLower, array $entry, VaultSyncState $state): void
    {
        $tag = (string) ($entry['.tag'] ?? '');
        if ($tag === 'folder') {
            return;
        }
        $display = (string) ($entry['path_display'] ?? $entry['path_lower'] ?? '');
        $relative = $store->relativeFromDropbox($display);
        if ($relative === null) {
            if ($tag === 'file') {
                $state->addWarning('ignored:'.$display, ['type' => 'ignored', 'path' => $display, 'reason' => 'path not supported']);
                $state->save();
            }

            return;
        }
        $lower = mb_strtolower($relative);

        if ($tag === 'deleted') {
            // A deleted folder comes as one entry: every indexed file below it goes.
            foreach ($knownByLower as $knownLower => $path) {
                if ($knownLower === $lower || str_starts_with($knownLower, $lower.'/')) {
                    $events[$knownLower] = ['path' => $path, 'entry' => null];
                }
            }

            return;
        }
        if ($tag !== 'file' || ! isset($entry['rev'])) {
            return;
        }
        if (($entry['is_downloadable'] ?? true) === false) {
            $state->addWarning('ignored:'.$relative, ['type' => 'ignored', 'path' => $relative, 'reason' => 'not downloadable (Paper or shortcut)']);
            $state->save();

            return;
        }
        $limit = DropboxVaultStore::MAX_FILE_BYTES;
        if ((int) ($entry['size'] ?? 0) > $limit) {
            $state->addWarning('ignored:'.$relative, ['type' => 'ignored', 'path' => $relative, 'reason' => 'larger than '.$limit.' bytes']);
            $state->save();

            return;
        }

        $events[$lower] = ['path' => $knownByLower[$lower] ?? $relative, 'entry' => $entry];
    }

    /**
     * Null when the index already has this rev (Jotter's own write, a repeated
     * delivery); otherwise whether a note was projected.
     *
     * @param  array<string, mixed>  $entry
     * @param  array<string, string>  $known
     */
    private function applyFile(DropboxVaultStore $store, Workspace $workspace, string $path, array $entry, array $known): ?bool
    {
        if (($known[$path] ?? null) === (string) $entry['rev']) {
            return null;
        }

        return DB::transaction(function () use ($store, $workspace, $path, $entry): bool {
            $store->rememberRemote($path, $entry);
            if (! self::isNote($path)) {
                Attachment::query()->where('workspace_id', $workspace->id)->where('path', $path)->toBase()->update(['remote_version' => (string) $entry['rev']]);

                return false;
            }

            $contents = $store->readReported($path, $entry);
            $version = $store->stat($path)?->version ?? (string) $entry['rev'];

            // A note removed earlier (in Jotter or in Dropbox) comes back at its path.
            $trashed = Note::onlyTrashed()->where('workspace_id', $workspace->id)->where('path', $path)->first();
            $trashed?->restore();

            $note = $this->projector->project($workspace, $path, MarkdownDocument::parse($contents, self::fallbackTitle($path)));
            $this->revisions->recordRevision($note, $contents, self::ACTOR);
            Note::query()->whereKey($note->id)->toBase()->update(['remote_version' => $version]);

            return true;
        });
    }

    private function applyDelete(DropboxVaultStore $store, Workspace $workspace, string $path): int
    {
        $removed = $store->forgetRemote($path);
        if ($removed === []) {
            $removed = [$path];
        }
        // Same as vault:reindex for a file that left the vault: the note goes to the trash, restorable.
        Note::query()->where('workspace_id', $workspace->id)->whereIn('path', $removed)->get()->each(fn (Note $note) => $note->delete());

        return count($removed);
    }

    private function refuseMassDeletion(TenantVaultStore $record, Workspace $workspace, int $removals, int $total): void
    {
        $reason = "Dropbox reported {$removals} of {$total} files of workspace \"{$workspace->name}\" deleted at once. Nothing was applied.";
        $wasFailed = TenantVaultStore::query()->whereKey($record->id)->value('status') === TenantVaultStore::STATUS_FAILED;
        TenantVaultStore::query()->whereKey($record->id)->update([
            'status' => TenantVaultStore::STATUS_FAILED,
            'last_error' => mb_substr($reason, 0, 1000),
            'last_checked_at' => now(),
        ]);
        Workspace::query()->where('vault_store_id', $record->id)->where('storage_state', 'active')->update(['storage_state' => 'degraded']);

        if (! $wasFailed) {
            $this->audit->record(AuditEvent::VAULT_STORE_FAILED, (int) $record->tenant_id, $workspace->id, null, [
                'vault_store_id' => $record->id,
                'error' => $reason,
                'mass_deletion' => ['removed' => $removals, 'total' => $total],
            ]);
            $this->notifier->aboutStore($record, $workspace->id, 'mass_deletion', __('messages.dropbox_mass_deletion', [
                'name' => $record->name,
                'count' => $removals,
                'total' => $total,
            ]), ['actor_name' => 'Dropbox', 'removed' => $removals, 'total' => $total]);
        }
    }

    private function markHealthy(TenantVaultStore $record): void
    {
        TenantVaultStore::query()->whereKey($record->id)->update([
            'status' => TenantVaultStore::STATUS_OK,
            'last_error' => null,
            'last_checked_at' => now(),
        ]);
        Workspace::query()->where('vault_store_id', $record->id)->where('storage_state', 'degraded')->update(['storage_state' => 'active']);
    }

    public static function isNote(string $path): bool
    {
        $lower = strtolower($path);

        return str_ends_with($lower, '.md') && ! str_ends_with($lower, '.excalidraw.md')
            && ! str_starts_with($path, '.trash/');
    }

    private static function fallbackTitle(string $path): string
    {
        $base = basename($path);
        if (str_ends_with(strtolower($base), '.md')) {
            $base = substr($base, 0, -3);
        }

        return $base === '' ? 'Untitled' : $base;
    }
}
