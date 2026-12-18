<?php

namespace Tests\Feature\OAuthVault;

use App\Models\Membership;
use App\Models\Tenant;
use App\Models\TenantVaultStore;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InteractsWithFakeOAuthProvider;
use Tests\TestCase;

/** Connect / Reconnect / Disconnect for cloud-drive OAuth stores (#525). */
class OAuthConnectTest extends TestCase
{
    use InteractsWithFakeOAuthProvider;
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeOAuthProvider();
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme']);
        $this->owner = User::factory()->create(['name' => 'Owner']);
        Membership::create(['subject_id' => (string) $this->owner->id, 'tenant_id' => $this->tenant->id, 'role' => 'owner']);
    }

    private function connectUrl(?int $storeId = null): string
    {
        return $this->actingAs($this->owner)
            ->postJson("/api/admin/tenants/{$this->tenant->id}/oauth/testdrive/connect", $storeId === null ? [] : ['vault_store_id' => $storeId])
            ->assertOk()->json('data.url');
    }

    public function test_connect_creates_one_store_per_account_with_an_encrypted_refresh_token(): void
    {
        $url = $this->connectUrl();
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame(url('/api/oauth/testdrive/callback'), $query['redirect_uri']);
        $this->assertSame('offline', $query['token_access_type']);
        // Only the hash of the state is stored; the verifier is encrypted.
        $this->assertDatabaseMissing('oauth_connect_states', ['nonce_hash' => $query['state']]);
        $this->assertDatabaseHas('oauth_connect_states', ['nonce_hash' => hash('sha256', $query['state']), 'tenant_id' => $this->tenant->id]);

        $response = $this->actingAs($this->owner)->get($this->allow($url));
        $store = TenantVaultStore::query()->sole();
        $response->assertRedirect('/admin/storage?oauth=testdrive&result=connected&tenant='.$this->tenant->id.'&store='.$store->id);

        $this->assertSame('testdrive', $store->driver);
        $this->assertSame(TenantVaultStore::STATUS_OK, $store->status);
        $this->assertSame(['account_id' => 'acct-1', 'account_name' => 'Account acct-1'], $store->settings);
        $this->assertSame('Test Drive — Account acct-1', $store->name);
        $refresh = $store->decryptedCredentials()['refresh_token'];
        $this->assertArrayHasKey($refresh, $this->drive->refreshTokens);
        $this->assertStringNotContainsString($refresh, (string) $store->getRawOriginal('credentials'));
        $this->assertDatabaseHas('audit_log', ['event' => 'vault_store.oauth_connected']);

        // The API never shows the token.
        $listing = $this->actingAs($this->owner)->getJson("/api/admin/tenants/{$this->tenant->id}/vault-stores")->assertOk();
        $this->assertStringNotContainsString($refresh, $listing->getContent());
        $listing->assertJsonPath('data.0.has_credentials', true);

        // The same account again updates that store (O5), it never duplicates it.
        $this->actingAs($this->owner)->get($this->allow($this->connectUrl()))->assertRedirect();
        $this->assertSame(1, TenantVaultStore::query()->count());
        $this->assertDatabaseHas('audit_log', ['event' => 'vault_store.oauth_reconnected']);
    }

    public function test_the_state_is_single_use_short_lived_and_bound_to_the_admin(): void
    {
        $url = $this->connectUrl();
        $callback = $this->allow($url);
        $this->actingAs($this->owner)->get($callback)->assertRedirect();
        // Reused.
        $this->actingAs($this->owner)->get($callback)->assertRedirect('/admin/storage?oauth=testdrive&result=state_invalid');
        // Forged.
        $this->actingAs($this->owner)->get('/api/oauth/testdrive/callback?code=x&state=forged')->assertRedirect('/admin/storage?oauth=testdrive&result=state_invalid');

        // Another administrator cannot finish someone else's flow.
        $intruder = User::factory()->create(['is_admin' => true]);
        $theirs = $this->allow($this->connectUrl(), 'acct-2');
        $this->actingAs($intruder)->get($theirs)->assertRedirect('/admin/storage?oauth=testdrive&result=state_invalid');

        // Expired.
        $late = $this->allow($this->connectUrl(), 'acct-3');
        $this->travel(11)->minutes();
        $this->actingAs($this->owner)->get($late)->assertRedirect('/admin/storage?oauth=testdrive&result=state_invalid');

        $this->assertSame(1, TenantVaultStore::query()->count());
    }

    public function test_a_denied_authorization_or_no_offline_access_connects_nothing(): void
    {
        parse_str((string) parse_url($this->connectUrl(), PHP_URL_QUERY), $query);
        $this->actingAs($this->owner)->get('/api/oauth/testdrive/callback?error=access_denied&state='.$query['state'])
            ->assertRedirect('/admin/storage?oauth=testdrive&result=denied&tenant='.$this->tenant->id);

        $this->drive->offline = false;
        $this->actingAs($this->owner)->get($this->allow($this->connectUrl()))
            ->assertRedirect('/admin/storage?oauth=testdrive&result=no_refresh_token&tenant='.$this->tenant->id);

        $this->assertSame(0, TenantVaultStore::query()->count());
    }

    public function test_reconnect_must_use_the_same_account(): void
    {
        $this->actingAs($this->owner)->get($this->allow($this->connectUrl()));
        $store = TenantVaultStore::query()->sole();
        $before = $store->decryptedCredentials()['refresh_token'];

        $this->actingAs($this->owner)->get($this->allow($this->connectUrl($store->id), 'acct-other'))
            ->assertRedirect('/admin/storage?oauth=testdrive&result=other_account&tenant='.$this->tenant->id);
        $this->assertSame($before, $store->fresh()->decryptedCredentials()['refresh_token']);
        $this->assertNotEmpty($this->drive->revoked, 'The token of the wrong account is revoked at once.');

        $store->forceFill(['status' => TenantVaultStore::STATUS_REAUTH_REQUIRED])->save();
        $this->actingAs($this->owner)->get($this->allow($this->connectUrl($store->id)))->assertRedirect();
        $this->assertSame(TenantVaultStore::STATUS_OK, $store->fresh()->status);
        $this->assertNotSame($before, $store->fresh()->decryptedCredentials()['refresh_token']);
    }

    public function test_the_beta_list_limits_new_connections_but_not_reconnects(): void
    {
        $this->actingAs($this->owner)->get($this->allow($this->connectUrl()));
        $store = TenantVaultStore::query()->sole();

        config(['jotter.oauth_vaults.beta_tenants.testdrive' => ['someone-else']]);
        $this->actingAs($this->owner)->postJson("/api/admin/tenants/{$this->tenant->id}/oauth/testdrive/connect")
            ->assertForbidden()->assertJsonPath('message', __('messages.oauth_connect.not_in_beta', ['provider' => 'Test Drive']));
        $this->connectUrl($store->id);

        config(['jotter.oauth_vaults.beta_tenants.testdrive' => ['acme']]);
        $this->connectUrl();
        config(['jotter.oauth_vaults.beta_tenants.testdrive' => [(string) $this->tenant->id]]);
        $this->connectUrl();
    }

    public function test_disconnect_revokes_the_token_and_leaves_the_store_waiting_for_reconnect(): void
    {
        $this->actingAs($this->owner)->get($this->allow($this->connectUrl()));
        $store = TenantVaultStore::query()->sole();

        $this->actingAs($this->owner)->postJson("/api/admin/vault-stores/{$store->id}/oauth/disconnect")
            ->assertOk()->assertJsonPath('data.status', TenantVaultStore::STATUS_REAUTH_REQUIRED)->assertJsonPath('data.has_credentials', false);

        $this->assertCount(1, $this->drive->revoked);
        $this->assertSame([], $store->fresh()->decryptedCredentials());
        $this->assertDatabaseHas('audit_log', ['event' => 'vault_store.oauth_disconnected']);
    }

    public function test_oauth_stores_are_never_created_or_edited_through_the_store_form(): void
    {
        $this->actingAs($this->owner)->postJson("/api/admin/tenants/{$this->tenant->id}/vault-stores", [
            'name' => 'By hand', 'driver' => 'testdrive', 'settings' => ['account_id' => 'x'],
        ])->assertStatus(422)->assertJsonValidationErrors(['driver']);

        $this->actingAs($this->owner)->get($this->allow($this->connectUrl()));
        $store = TenantVaultStore::query()->sole();
        $this->actingAs($this->owner)->putJson("/api/admin/vault-stores/{$store->id}", ['credentials' => ['refresh_token' => 'mine']])
            ->assertStatus(422)->assertJsonValidationErrors(['credentials']);
        $this->actingAs($this->owner)->putJson("/api/admin/vault-stores/{$store->id}", ['name' => 'Renamed'])->assertOk();
        $this->assertNotSame('mine', $store->fresh()->decryptedCredentials()['refresh_token']);
    }

    public function test_the_storage_config_offers_enabled_providers_only(): void
    {
        $this->actingAs($this->owner)->getJson('/api/admin/vault-stores/config')->assertOk()
            ->assertJsonPath('data.oauth.0.provider', 'testdrive')
            ->assertJsonPath('data.oauth.0.app_configured', true);

        config(['jotter.vault_stores.drivers' => ['local']]);
        $this->actingAs($this->owner)->postJson("/api/admin/tenants/{$this->tenant->id}/oauth/testdrive/connect")->assertNotFound();
        $this->actingAs($this->owner)->get('/api/oauth/testdrive/callback?code=x&state=y')->assertNotFound();
        $this->actingAs($this->owner)->postJson("/api/admin/tenants/{$this->tenant->id}/oauth/unknown/connect")->assertNotFound();
    }

    public function test_without_an_app_connect_is_refused_and_members_cannot_connect(): void
    {
        $member = User::factory()->create();
        Membership::create(['subject_id' => (string) $member->id, 'tenant_id' => $this->tenant->id, 'role' => 'editor']);
        $this->actingAs($member)->postJson("/api/admin/tenants/{$this->tenant->id}/oauth/testdrive/connect")->assertForbidden();

        config(['jotter.oauth_vaults.apps.testdrive' => []]);
        $this->actingAs($this->owner)->postJson("/api/admin/tenants/{$this->tenant->id}/oauth/testdrive/connect")
            ->assertStatus(422)->assertJsonPath('message', __('messages.oauth_connect.app_not_configured'));
        $this->assertSame(0, DB::table('oauth_connect_states')->count());
    }
}
