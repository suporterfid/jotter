<?php

namespace App\Domain\Provisioning;

use App\Domain\Audit\AuditEvent;
use App\Domain\Audit\AuditRecorder;
use App\Models\Membership;
use App\Models\TenantVaultStore;
use App\Models\VaultJournalEntry;
use App\Models\VaultMove;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Removes one workspace from Jotter, and optionally the vault store it used,
 * **without touching the store's contents**: a GitHub repository, an S3
 * prefix or a Dropbox folder keeps every file. Only Jotter's own copy goes:
 *
 * - the workspace row and, by foreign-key cascades, its notes, revisions,
 *   comments, tags, attachments index, groups, boards and projections;
 * - its memberships;
 * - its audit rows, except the access records (AuditEvent::accessRecordValues()),
 *   which are kept for the Marco Civil window but detached, as in TenantDeletion;
 * - the workspace id in token and OAuth grant allowlists;
 * - its local vault folder, only when it lies inside the vault base path.
 *
 * With $withStore the store row goes too (and its index, journal and cursors
 * by cascade), when no other workspace uses it.
 *
 * Refused: the tenant's only workspace, a workspace with a move in progress
 * or a retained move source, and a store with saves still waiting in the
 * write-behind journal (they would be lost).
 *
 * This is not an erasure under the LGPD: no tombstone is written, so restoring
 * an older instance backup brings the workspace back.
 */
final class WorkspaceDeletion
{
    public function __construct(
        private readonly AuditRecorder $audit = new AuditRecorder,
    ) {}

    /**
     * @return array{workspace: string, tenant_id: int, notes: int, vault_path: string, local_folder_removable: bool, store: ?array{id: int, driver: string, name: string, deleted: bool, reason: ?string}, refused: ?string}
     */
    public function plan(Workspace $workspace, bool $withStore = false): array
    {
        $store = $workspace->vault_store_id === null ? null : TenantVaultStore::query()->find($workspace->vault_store_id);

        return [
            'workspace' => (string) $workspace->slug,
            'tenant_id' => (int) $workspace->tenant_id,
            'notes' => (int) DB::table('notes')->where('workspace_id', $workspace->id)->count(),
            'vault_path' => (string) $workspace->vault_path,
            'local_folder_removable' => $this->removableFolder((string) $workspace->vault_path) !== null,
            'store' => $store === null ? null : [
                'id' => (int) $store->id,
                'driver' => (string) $store->driver,
                'name' => (string) $store->name,
                'deleted' => $withStore && $this->storeRefusal($store, $workspace) === null,
                'reason' => $withStore ? $this->storeRefusal($store, $workspace) : null,
            ],
            'refused' => $this->refusal($workspace, $store, $withStore),
        ];
    }

    /**
     * @throws RuntimeException when the workspace (or its store) must not be deleted
     * @return array{workspace: string, notes: int, audit_deleted: int, access_records_kept: int, memberships: int, local_folder_removed: bool, store_deleted: ?int}
     */
    public function delete(Workspace $workspace, bool $withStore = false, ?string $actorId = null): array
    {
        $store = $workspace->vault_store_id === null ? null : TenantVaultStore::query()->find($workspace->vault_store_id);
        $refusal = $this->refusal($workspace, $store, $withStore);
        if ($refusal !== null) {
            throw new RuntimeException($refusal);
        }

        $workspaceId = (int) $workspace->id;
        $tenantId = (int) $workspace->tenant_id;
        $slug = (string) $workspace->slug;
        $folder = $this->removableFolder((string) $workspace->vault_path);
        $counts = ['workspace' => $slug, 'notes' => (int) DB::table('notes')->where('workspace_id', $workspaceId)->count()];

        DB::transaction(function () use ($workspace, $workspaceId, $tenantId, $store, $withStore, &$counts): void {
            $counts['access_records_kept'] = DB::table('audit_log')
                ->where('workspace_id', $workspaceId)
                ->whereIn('event', AuditEvent::accessRecordValues())
                ->update(['workspace_id' => null, 'note_id' => null]);
            $counts['audit_deleted'] = DB::table('audit_log')->where('workspace_id', $workspaceId)->delete();
            $counts['memberships'] = Membership::query()->where('tenant_id', $tenantId)->where('workspace_id', $workspaceId)->delete();

            foreach (['machine_tokens', 'oauth_grants'] as $table) {
                DB::table($table)->where('tenant_id', $tenantId)->whereNotNull('workspace_ids')->orderBy('id')
                    ->each(function (object $row) use ($table, $workspaceId): void {
                        $ids = array_values(array_map('intval', (array) json_decode((string) $row->workspace_ids, true)));
                        if (in_array($workspaceId, $ids, true)) {
                            DB::table($table)->where('id', $row->id)->update([
                                'workspace_ids' => json_encode(array_values(array_diff($ids, [$workspaceId]))),
                            ]);
                        }
                    });
            }

            $workspace->delete();

            $counts['store_deleted'] = null;
            if ($withStore && $store !== null) {
                $counts['store_deleted'] = (int) $store->id;
                $store->delete();
            }
        });

        $counts['local_folder_removed'] = false;
        if ($folder !== null) {
            File::deleteDirectory($folder);
            $counts['local_folder_removed'] = true;
        }

        $this->audit->record(event: AuditEvent::WORKSPACE_DELETED, tenantId: $tenantId, actorId: $actorId, metadata: [
            'workspace' => $slug,
            'workspace_id' => $workspaceId,
            'notes' => $counts['notes'],
            'store' => $store === null ? null : ['id' => (int) $store->id, 'driver' => (string) $store->driver, 'deleted' => $counts['store_deleted'] !== null],
            'remote_files' => 'kept',
        ]);
        if ($counts['store_deleted'] !== null) {
            $this->audit->record(AuditEvent::VAULT_STORE_DELETED, $tenantId, null, $actorId, ['vault_store_id' => $counts['store_deleted']]);
        }

        return $counts;
    }

    private function refusal(Workspace $workspace, ?TenantVaultStore $store, bool $withStore): ?string
    {
        if (Workspace::query()->where('tenant_id', $workspace->tenant_id)->whereKeyNot($workspace->id)->doesntExist()) {
            return 'This is the only workspace of its tenant; it is not deleted.';
        }
        $moving = VaultMove::query()->where('workspace_id', $workspace->id)
            ->whereIn('status', [VaultMove::COPYING, VaultMove::COMPLETED])
            ->exists();
        if ($moving) {
            return 'A move of this workspace is in progress or keeps its source for rollback; finish or finalize it first (vault:finalize-moves).';
        }
        if ($withStore && $store !== null) {
            return $this->storeRefusal($store, $workspace);
        }

        return null;
    }

    private function storeRefusal(TenantVaultStore $store, Workspace $workspace): ?string
    {
        if ($store->workspaces()->whereKeyNot($workspace->id)->exists()) {
            return 'Another workspace uses this store; it is kept.';
        }
        $neededByMove = VaultMove::query()
            ->whereIn('status', [VaultMove::COPYING, VaultMove::COMPLETED])
            ->where(fn ($query) => $query->where('from_store_id', $store->id)->orWhere('to_store_id', $store->id))
            ->exists();
        if ($neededByMove) {
            return 'A move still needs this store; it is kept.';
        }
        if (VaultJournalEntry::query()->where('vault_store_id', $store->id)->whereNull('flushed_at')->exists()) {
            return 'Saves to this store are still waiting in the journal (vault:flush); deleting it would lose them.';
        }

        return null;
    }

    /** The folder when it exists and lies strictly inside the vault base path; null otherwise. */
    private function removableFolder(string $vaultPath): ?string
    {
        $base = realpath((string) (config('vault.base_path') ?: storage_path('app/vaults')));
        $path = realpath($vaultPath);
        if ($base === false || $path === false || ! is_dir($path)) {
            return null;
        }

        return str_starts_with($path, rtrim($base, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR) ? $path : null;
    }
}
