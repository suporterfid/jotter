<?php

namespace Tests\Support;

use App\Domain\Vault\Store\Dropbox\DropboxStoreFactory;
use App\Models\Tenant;
use App\Models\TenantVaultStore;
use App\Models\Workspace;

/** Wires FakeDropbox and creates `dropbox` stores and workspaces on them (#527). */
trait InteractsWithFakeDropbox
{
    protected FakeDropbox $dropbox;

    /** @var list<int> milliseconds the client asked to sleep */
    protected array $dropboxSleeps = [];

    protected function setUpFakeDropbox(): FakeDropbox
    {
        config([
            'jotter.vault_stores.drivers' => ['local', 'dropbox'],
            'jotter.oauth_vaults.apps.dropbox' => ['client_id' => 'app-key', 'client_secret' => 'app-secret', 'webhook_secret' => 'app-secret'],
        ]);
        $this->app->forgetScopedInstances();
        $this->dropbox = FakeDropbox::install();
        $this->dropboxSleeps = [];
        app(DropboxStoreFactory::class)->useSleep(function (int $ms): void {
            $this->dropboxSleeps[] = $ms;
        });

        return $this->dropbox;
    }

    protected function dropboxStore(Tenant $tenant): TenantVaultStore
    {
        return TenantVaultStore::create([
            'tenant_id' => $tenant->id,
            'name' => 'Dropbox — Fake '.uniqid(),
            'driver' => 'dropbox',
            'settings' => ['account_id' => $this->dropbox->accountId, 'account_name' => 'Fake'],
            'credentials' => ['refresh_token' => 'refresh-test'],
            'status' => 'ok',
        ]);
    }

    protected function workspaceOnDropbox(TenantVaultStore $store, string $slug = 'docs'): Workspace
    {
        $workspace = Workspace::create([
            'tenant_id' => $store->tenant_id,
            'slug' => $slug,
            'name' => ucfirst($slug),
            'vault_path' => storage_path('app/vaults/dropbox-tests-'.uniqid()),
        ]);
        $workspace->forceFill(['vault_store_id' => $store->id, 'vault_prefix' => $slug.'-'.$workspace->id])->save();

        return $workspace->fresh();
    }

    /** Drop the per-request store views and their memo, as a new request would. */
    protected function newDropboxRequest(): void
    {
        app(DropboxStoreFactory::class)->forgetStores();
    }
}
