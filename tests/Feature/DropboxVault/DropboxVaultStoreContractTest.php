<?php

namespace Tests\Feature\DropboxVault;

use App\Domain\Vault\Store\Dropbox\DropboxVaultStore;
use App\Domain\Vault\Store\VaultStore;
use App\Domain\Vault\Store\VaultStoreResolver;
use App\Models\Tenant;
use Tests\Support\InteractsWithFakeDropbox;
use Tests\Support\VaultStoreContractTest;

/** The shared VaultStore contract, run on the Dropbox driver against FakeDropbox (#527). */
class DropboxVaultStoreContractTest extends VaultStoreContractTest
{
    use InteractsWithFakeDropbox;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeDropbox();
    }

    protected function makeStore(): VaultStore
    {
        $tenant = Tenant::create(['slug' => 'acme-'.uniqid(), 'name' => 'Acme']);

        return app(VaultStoreResolver::class)->for($this->workspaceOnDropbox($this->dropboxStore($tenant)));
    }

    public function test_resolver_returns_the_dropbox_driver_with_synchronous_capabilities(): void
    {
        $store = $this->makeStore();

        $this->assertInstanceOf(DropboxVaultStore::class, $store);
        $this->assertSame('dropbox', $store->driver());
        $this->assertFalse($store->capabilities()->writeBehind);
        $this->assertTrue($store->capabilities()->conditionalWrite);
        $this->assertFalse($store->capabilities()->presignedUrls);
    }
}
