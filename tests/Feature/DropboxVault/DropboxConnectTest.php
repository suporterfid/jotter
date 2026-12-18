<?php

namespace Tests\Feature\DropboxVault;

use App\Domain\Vault\Store\OAuth\OAuthTokenManager;
use App\Domain\Vault\Store\WorkspaceStorageReadOnly;
use App\Models\Membership;
use App\Models\Tenant;
use App\Models\TenantVaultStore;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Dropbox connection: Connect, Reconnect, Disconnect and the read-only probe (#526). */
class DropboxConnectTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    /** @var list<string> */
    private array $issuedRefresh = [];

    private string $accountId = 'dbid:AAA111';

    private bool $revokedGrant = false;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'jotter.vault_stores.drivers' => ['local', 'dropbox'],
            'jotter.oauth_vaults.apps.dropbox' => ['client_id' => 'app-key', 'client_secret' => 'app-secret', 'webhook_secret' => 'app-secret'],
        ]);
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme']);
        $this->owner = User::factory()->create(['name' => 'Owner']);
        Membership::create(['subject_id' => (string) $this->owner->id, 'tenant_id' => $this->tenant->id, 'role' => 'owner']);

        Http::fake(function (Request $request) {
            $url = $request->url();
            if ($url === 'https://api.dropboxapi.com/oauth2/token') {
                if ($request['client_id'] !== 'app-key' || $request['client_secret'] !== 'app-secret') {
                    return Http::response(['error' => 'invalid_client'], 400);
                }
                if ($request['grant_type'] === 'refresh_token') {
                    if ($this->revokedGrant || ! in_array($request['refresh_token'], $this->issuedRefresh, true)) {
                        return Http::response(['error' => 'invalid_grant', 'error_description' => 'refresh token is invalid or revoked'], 400);
                    }

                    return Http::response(['access_token' => 'sl.refreshed', 'expires_in' => 14400, 'token_type' => 'bearer']);
                }
                if ($request['grant_type'] !== 'authorization_code' || strlen((string) $request['code_verifier']) < 43) {
                    return Http::response(['error' => 'invalid_grant'], 400);
                }
                $refresh = 'refresh-'.count($this->issuedRefresh);
                $this->issuedRefresh[] = $refresh;

                return Http::response(['access_token' => 'sl.first', 'expires_in' => 14400, 'refresh_token' => $refresh, 'account_id' => $this->accountId, 'token_type' => 'bearer']);
            }
            if (! str_starts_with((string) $request->header('Authorization')[0], 'Bearer sl.')) {
                return Http::response(['error_summary' => 'invalid_access_token/'], 401);
            }

            return match ($url) {
                'https://api.dropboxapi.com/2/users/get_current_account' => Http::response([
                    'account_id' => $this->accountId,
                    'name' => ['display_name' => 'Ana Souza'],
                    'email' => 'ana@example.com',
                ]),
                'https://api.dropboxapi.com/2/files/list_folder' => Http::response(['entries' => [], 'cursor' => 'c1', 'has_more' => false]),
                'https://api.dropboxapi.com/2/auth/token/revoke' => Http::response(null),
                default => Http::response(['error_summary' => 'not_found/'], 404),
            };
        });
    }

    private function connect(?int $storeId = null): string
    {
        $url = $this->actingAs($this->owner)
            ->postJson("/api/admin/tenants/{$this->tenant->id}/oauth/dropbox/connect", $storeId === null ? [] : ['vault_store_id' => $storeId])
            ->assertOk()->json('data.url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return '/api/oauth/dropbox/callback?'.http_build_query(['code' => 'the-code', 'state' => $query['state']]);
    }

    public function test_the_authorize_url_asks_for_offline_app_folder_access_with_pkce(): void
    {
        $url = $this->actingAs($this->owner)->postJson("/api/admin/tenants/{$this->tenant->id}/oauth/dropbox/connect")->json('data.url');

        $this->assertStringStartsWith('https://www.dropbox.com/oauth2/authorize?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('app-key', $query['client_id']);
        $this->assertSame('code', $query['response_type']);
        $this->assertSame('offline', $query['token_access_type']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame(43, strlen($query['code_challenge']));
        $this->assertSame(url('/api/oauth/dropbox/callback'), $query['redirect_uri']);
        $this->assertSame('account_info.read files.metadata.read files.content.read files.content.write', $query['scope']);
    }

    public function test_connect_creates_a_dropbox_store_after_a_read_only_probe(): void
    {
        $this->actingAs($this->owner)->get($this->connect())->assertRedirect();

        $store = TenantVaultStore::query()->sole();
        $this->assertSame('dropbox', $store->driver);
        $this->assertSame('Dropbox — Ana Souza', $store->name);
        $this->assertSame(['account_id' => 'dbid:AAA111', 'account_name' => 'Ana Souza', 'account_email' => 'ana@example.com'], $store->settings);
        $this->assertSame('refresh-0', $store->decryptedCredentials()['refresh_token']);
        $this->assertSame(TenantVaultStore::STATUS_OK, $store->status);

        Http::assertSent(fn (Request $r): bool => $r->url() === 'https://api.dropboxapi.com/oauth2/token'
            && $r['code'] === 'the-code' && $r['redirect_uri'] === url('/api/oauth/dropbox/callback'));
        Http::assertSent(fn (Request $r): bool => $r->url() === 'https://api.dropboxapi.com/2/files/list_folder' && $r['path'] === '' && $r['limit'] === 1);
        // Nothing is written to the account at connect time.
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), 'content.dropboxapi.com') || str_contains($r->url(), '/files/upload'));
    }

    public function test_tokens_refresh_without_rotation_and_a_revoked_grant_needs_reconnect(): void
    {
        $this->actingAs($this->owner)->get($this->connect());
        $store = TenantVaultStore::query()->sole();
        Cache::flush();

        $this->assertSame('sl.refreshed', app(OAuthTokenManager::class)->accessToken($store));
        $this->assertSame('refresh-0', $store->fresh()->decryptedCredentials()['refresh_token'], 'Dropbox keeps the same refresh token.');

        Cache::flush();
        $this->revokedGrant = true;
        try {
            app(OAuthTokenManager::class)->accessToken($store->fresh());
            $this->fail('Expected read-only.');
        } catch (WorkspaceStorageReadOnly) {
        }
        $this->assertSame(TenantVaultStore::STATUS_REAUTH_REQUIRED, $store->fresh()->status);
        $this->assertStringContainsString('invalid_grant', (string) $store->fresh()->last_error);

        // Test connection keeps it waiting for Reconnect.
        $this->actingAs($this->owner)->postJson("/api/admin/vault-stores/{$store->id}/test")->assertStatus(422)
            ->assertJsonPath('data.status', TenantVaultStore::STATUS_REAUTH_REQUIRED);

        $this->revokedGrant = false;
        $this->actingAs($this->owner)->get($this->connect($store->id))->assertRedirect();
        $this->assertSame(TenantVaultStore::STATUS_OK, $store->fresh()->status);
        $this->assertSame('refresh-1', $store->fresh()->decryptedCredentials()['refresh_token']);
    }

    public function test_test_connection_checks_the_account_and_disconnect_revokes(): void
    {
        $this->actingAs($this->owner)->get($this->connect());
        $store = TenantVaultStore::query()->sole();

        $this->actingAs($this->owner)->postJson("/api/admin/vault-stores/{$store->id}/test")->assertOk()->assertJsonPath('data.status', 'ok');

        $this->accountId = 'dbid:OTHER';
        $this->actingAs($this->owner)->postJson("/api/admin/vault-stores/{$store->id}/test")->assertStatus(422)->assertJsonPath('data.status', 'failed');
        $this->accountId = 'dbid:AAA111';

        $this->actingAs($this->owner)->postJson("/api/admin/vault-stores/{$store->id}/oauth/disconnect")->assertOk()
            ->assertJsonPath('data.status', TenantVaultStore::STATUS_REAUTH_REQUIRED);
        Http::assertSent(fn (Request $r): bool => $r->url() === 'https://api.dropboxapi.com/2/auth/token/revoke'
            && str_starts_with($r->header('Authorization')[0], 'Bearer sl.') && $r->body() === 'null');
    }

    public function test_the_storage_config_offers_dropbox_but_the_form_does_not(): void
    {
        $this->actingAs($this->owner)->getJson('/api/admin/vault-stores/config')->assertOk()
            ->assertJsonPath('data.oauth.0.provider', 'dropbox')
            ->assertJsonPath('data.oauth.0.label', 'Dropbox')
            ->assertJsonPath('data.oauth.0.app_configured', true)
            ->assertJsonFragment(['drivers' => ['local', 'dropbox']]);

        $this->actingAs($this->owner)->postJson("/api/admin/tenants/{$this->tenant->id}/vault-stores", [
            'name' => 'By hand', 'driver' => 'dropbox', 'settings' => [],
        ])->assertStatus(422)->assertJsonValidationErrors(['driver']);
    }

    public function test_dropbox_is_off_until_the_operator_lists_it(): void
    {
        config(['jotter.vault_stores.drivers' => ['local']]);
        $this->actingAs($this->owner)->postJson("/api/admin/tenants/{$this->tenant->id}/oauth/dropbox/connect")->assertNotFound();
        $this->actingAs($this->owner)->getJson('/api/admin/vault-stores/config')->assertJsonPath('data.oauth', []);
    }
}
