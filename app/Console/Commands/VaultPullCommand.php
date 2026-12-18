<?php

namespace App\Console\Commands;

use App\Domain\Vault\Store\Dropbox\DropboxSync;
use App\Domain\Vault\Store\GitHub\GitHubSync;
use App\Models\TenantVaultStore;
use App\Models\VaultSyncState;
use App\Models\Workspace;
use Illuminate\Console\Command;

/**
 * Brings changes made outside Jotter in (GitHub #440, Dropbox #528). The
 * webhooks do this in seconds; this command is the safety net: `--pending`
 * every minute for stores the webhook could not finish, every store every 5
 * minutes (instances without a public URL get no webhook at all). A GitHub ref
 * that did not change answers 304; a Dropbox cursor with no change is one call.
 */
final class VaultPullCommand extends Command
{
    protected $signature = 'vault:pull
        {--store= : Only this vault store id}
        {--pending : Only stores marked pull_pending (webhook not finished)}
        {--files=500 : Files applied per store in this run}
        {--seconds=50 : Stop after this many seconds}
        {--accept-deletions : Dropbox: apply a pull the mass-deletion guard refused (needs --store)}';

    protected $description = 'Pull changes made outside Jotter from remote vault stores (GitHub, Dropbox).';

    private const DRIVERS = ['github', 'dropbox'];

    public function handle(GitHubSync $sync, DropboxSync $dropbox): int
    {
        $deadline = microtime(true) + max(1, (int) $this->option('seconds'));
        $accept = (bool) $this->option('accept-deletions');
        if ($accept && ! $this->option('store')) {
            $this->error('--accept-deletions needs --store=ID: confirm one store at a time.');

            return self::FAILURE;
        }
        $query = TenantVaultStore::query()->whereIn('driver', self::DRIVERS)->where('status', '!=', TenantVaultStore::STATUS_FAILED);
        if ($this->option('store')) {
            $query = TenantVaultStore::query()->whereIn('driver', self::DRIVERS)->whereKey((int) $this->option('store'));
        } elseif ($this->option('pending')) {
            $query->whereIn('id', VaultSyncState::query()->where('pull_pending', true)->pluck('vault_store_id'));
        } else {
            // Only stores a workspace uses (or a move is filling) need polling.
            $query->where(fn ($q) => $q->whereIn('id', Workspace::query()->whereNotNull('vault_store_id')->pluck('vault_store_id'))
                ->orWhereIn('id', VaultSyncState::query()->where('pull_pending', true)->pluck('vault_store_id')));
        }

        foreach ($query->orderBy('id')->get() as $store) {
            if (microtime(true) > $deadline) {
                break;
            }
            $files = max(1, (int) $this->option('files'));
            if ($store->driver === 'dropbox') {
                $result = $dropbox->pull($store, $files, $deadline, $accept);
                $this->line(sprintf('Store #%d: %s, %d file(s), %d removed.', $store->id, $result['status'], $result['applied'], $result['deleted']));

                continue;
            }
            $result = $sync->pull($store, $files, $deadline);
            $this->line(sprintf('Store #%d: %s, %d file(s), %d conflict(s).', $store->id, $result['status'], $result['applied'], $result['conflicts']));
        }

        return self::SUCCESS;
    }
}
