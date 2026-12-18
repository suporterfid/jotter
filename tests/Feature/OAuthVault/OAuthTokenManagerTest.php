<?php

namespace Tests\Feature\OAuthVault;

use App\Domain\Vault\Store\OAuth\OAuthTokenManager;
use App\Domain\Vault\Store\StoreUnavailable;
use App\Domain\Vault\Store\WorkspaceStorageReadOnly;
use App\Models\Tenant;
use App\Models\TenantVaultStore;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\InteractsWithFakeOAuthProvider;
use Tests\TestCase;

/** Access tokens, refresh with rotation, and the reauth_required state (#525, plan §4.3). */
class OAuthTokenManagerTest extends TestCase
{
    use InteractsWithFakeOAuthProvider;
    use RefreshDatabase;

    private TenantVaultStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeOAuthProvider();
        $tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme']);
        $this->drive->refreshTokens['rt-start'] = 'acct-1';
        $this->store = TenantVaultStore::create([
            'tenant_id' => $tenant->id,
            'name' => 'Drive',
            'driver' => 'testdrive',
            'settings' => ['account_id' => 'acct-1'],
            'credentials' => ['refresh_token' => 'rt-start'],
            'status' => TenantVaultStore::STATUS_OK,
        ]);
    }

    private function tokens(): OAuthTokenManager
    {
        return app(OAuthTokenManager::class);
    }

    public function test_one_refresh_serves_every_call_until_five_minutes_before_expiry(): void
    {
        $first = $this->tokens()->accessToken($this->store);
        $this->assertSame($first, $this->tokens()->accessToken($this->store));
        $this->assertSame(1, $this->drive->refreshCalls);
        $this->assertArrayHasKey($first, $this->drive->accessTokens);

        // Cached encrypted: the raw cache value is not the token.
        $this->assertNotSame($first, Cache::get('oauth-vault-token:'.$this->store->id));

        $this->travel(14400 - 299)->seconds();
        $second = $this->tokens()->accessToken($this->store);
        $this->assertNotSame($first, $second);
        $this->assertSame(2, $this->drive->refreshCalls);
    }

    public function test_a_rotated_refresh_token_replaces_the_stored_one(): void
    {
        $this->drive->rotate = true;
        $this->tokens()->accessToken($this->store);

        $stored = $this->store->fresh()->decryptedCredentials()['refresh_token'];
        $this->assertNotSame('rt-start', $stored);
        $this->assertArrayHasKey($stored, $this->drive->refreshTokens);
        $this->assertArrayNotHasKey('rt-start', $this->drive->refreshTokens);

        // A second process that waited on the lock reuses the token instead of refreshing with the old one.
        $this->tokens()->accessToken($this->store->fresh());
        $this->assertSame(1, $this->drive->refreshCalls);
    }

    public function test_a_revoked_grant_makes_the_store_wait_for_reconnect_and_its_workspaces_read_only(): void
    {
        $workspace = Workspace::create(['tenant_id' => $this->store->tenant_id, 'slug' => 'notes', 'name' => 'Notes', 'vault_path' => 'notes']);
        $workspace->forceFill(['vault_store_id' => $this->store->id])->save();
        $this->drive->grantRevoked = true;

        try {
            $this->tokens()->accessToken($this->store);
            $this->fail('Expected WorkspaceStorageReadOnly.');
        } catch (WorkspaceStorageReadOnly $readOnly) {
            $this->assertSame(423, $readOnly->render()->getStatusCode());
            $this->assertSame(__('messages.vault_store_reauth_required'), $readOnly->getMessage());
        }

        $this->assertSame(TenantVaultStore::STATUS_REAUTH_REQUIRED, $this->store->fresh()->status);
        $this->assertSame('degraded', $workspace->fresh()->storage_state);
        $this->assertDatabaseHas('audit_log', ['event' => 'vault_store.reauth_required']);

        // No more calls to the provider until Reconnect.
        $this->expectException(WorkspaceStorageReadOnly::class);
        try {
            $this->tokens()->accessToken($this->store->fresh());
        } finally {
            $this->assertSame(1, $this->drive->refreshCalls);
        }
    }

    public function test_a_provider_outage_is_a_503_not_a_reconnect(): void
    {
        config(['jotter.oauth_vaults.apps.testdrive' => []]);

        $this->expectException(StoreUnavailable::class);
        try {
            $this->tokens()->accessToken($this->store);
        } finally {
            $this->assertSame(TenantVaultStore::STATUS_OK, $this->store->fresh()->status);
        }
    }
}
