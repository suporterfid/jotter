<?php

namespace Tests\Feature\OAuthVault;

use App\Domain\Vault\Store\OAuth\OAuthAppCredentials;
use App\Models\OAuthAppRegistration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\InteractsWithFakeOAuthProvider;
use Tests\TestCase;

/** The operator's app per provider, from Administration → Storage or .env (#525, O1). */
class OAuthAppRegistrationTest extends TestCase
{
    use InteractsWithFakeOAuthProvider;
    use RefreshDatabase;

    public function test_an_instance_admin_saves_and_forgets_an_app_whose_secrets_never_leave_the_server(): void
    {
        $this->setUpFakeOAuthProvider(app: false);
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)->getJson('/api/admin/oauth-vault-apps')->assertOk()
            ->assertJsonPath('data.0.provider', 'testdrive')
            ->assertJsonPath('data.0.source', null)
            ->assertJsonPath('data.0.redirect_uri', url('/api/oauth/testdrive/callback'))
            ->assertJsonPath('data.0.webhook_url', url('/webhooks/testdrive'));

        $this->actingAs($admin)->putJson('/api/admin/oauth-vault-apps/testdrive', [
            'client_id' => 'abc', 'client_secret' => 's3cret-value', 'webhook_secret' => 'hook',
        ])->assertOk();

        $row = OAuthAppRegistration::query()->sole();
        $this->assertStringNotContainsString('s3cret-value', (string) $row->getRawOriginal('client_secret'));
        $client = app(OAuthAppCredentials::class)->for('testdrive');
        $this->assertSame(['abc', 's3cret-value', 'hook', 'database'], [$client->clientId, $client->clientSecret, $client->webhookSecret, $client->source]);

        $listing = $this->actingAs($admin)->getJson('/api/admin/oauth-vault-apps')->assertOk()
            ->assertJsonPath('data.0.source', 'database')->assertJsonPath('data.0.client_id', 'abc')->assertJsonPath('data.0.webhook_secret_set', true);
        $this->assertStringNotContainsString('s3cret-value', $listing->getContent());
        $this->assertDatabaseHas('audit_log', ['event' => 'vault_store.oauth_app_registered']);

        $this->actingAs($admin)->deleteJson('/api/admin/oauth-vault-apps/testdrive')->assertOk();
        $this->assertNull(app(OAuthAppCredentials::class)->for('testdrive'));
        $this->actingAs($admin)->deleteJson('/api/admin/oauth-vault-apps/testdrive')->assertStatus(409);
    }

    public function test_env_wins_and_only_instance_admins_may_change_apps(): void
    {
        $this->setUpFakeOAuthProvider();
        OAuthAppRegistration::create(['provider' => 'testdrive', 'client_id' => 'db', 'client_secret' => 'db-secret']);
        $this->assertSame('env', app(OAuthAppCredentials::class)->for('testdrive')->source);
        $this->assertSame('test-client', app(OAuthAppCredentials::class)->for('testdrive')->clientId);

        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->putJson('/api/admin/oauth-vault-apps/testdrive', ['client_id' => 'x', 'client_secret' => 'y'])->assertStatus(409);

        $user = User::factory()->create();
        $this->actingAs($user)->getJson('/api/admin/oauth-vault-apps')->assertForbidden();
        $this->actingAs($user)->putJson('/api/admin/oauth-vault-apps/testdrive', ['client_id' => 'x', 'client_secret' => 'y'])->assertForbidden();
    }

    public function test_the_routes_do_not_exist_without_an_enabled_oauth_driver(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->getJson('/api/admin/oauth-vault-apps')->assertNotFound();
        $this->actingAs($admin)->putJson('/api/admin/oauth-vault-apps/dropbox', ['client_id' => 'x', 'client_secret' => 'y'])->assertNotFound();
    }
}
