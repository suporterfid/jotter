<?php

namespace Tests\Feature\OAuthVault;

use App\Domain\Health\InstanceDoctor;
use App\Models\Tenant;
use App\Models\TenantVaultStore;
use App\Models\VaultSyncState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\InteractsWithFakeOAuthProvider;
use Tests\TestCase;

/** `/webhooks/{provider}` and the doctor for OAuth stores (#525, plan §4.4–§4.5). */
class OAuthWebhookTest extends TestCase
{
    use InteractsWithFakeOAuthProvider;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeOAuthProvider();
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme']);
    }

    private function store(string $account, string $status = TenantVaultStore::STATUS_OK): TenantVaultStore
    {
        return TenantVaultStore::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Drive '.$account, 'driver' => 'testdrive',
            'settings' => ['account_id' => $account], 'credentials' => ['refresh_token' => 'rt'], 'status' => $status,
        ]);
    }

    private function deliver(array $payload, ?string $secret = 'hook-secret')
    {
        $body = json_encode($payload);

        return $this->call('POST', '/webhooks/testdrive', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_TEST_SIGNATURE' => hash_hmac('sha256', $body, (string) $secret),
        ], $body);
    }

    public function test_the_verification_challenge_is_echoed_as_plain_text(): void
    {
        $this->get('/webhooks/testdrive?challenge=abc123')->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertSeeText('abc123');
    }

    public function test_a_signed_delivery_marks_the_stores_and_pulls_them_after_the_response(): void
    {
        $one = $this->store('acct-1');
        $other = $this->store('acct-2');
        $waiting = $this->store('acct-1b', TenantVaultStore::STATUS_REAUTH_REQUIRED);
        $waiting->forceFill(['settings' => ['account_id' => 'acct-1']])->save();

        $this->deliver(['accounts' => ['acct-1']])->assertOk()->assertJsonPath('stores', 1);

        $this->assertTrue(VaultSyncState::for($one)->pull_pending);
        $this->assertNotNull(VaultSyncState::for($one)->last_webhook_at);
        $this->assertFalse((bool) VaultSyncState::for($other)->pull_pending);
        $this->assertFalse((bool) VaultSyncState::for($waiting)->pull_pending, 'A store waiting for Reconnect has no token to pull with.');
        $this->assertSame([$one->id], $this->drive->pulled);
    }

    public function test_a_wrong_signature_is_refused_and_unknown_providers_are_404(): void
    {
        $this->store('acct-1');
        $this->deliver(['accounts' => ['acct-1']], 'wrong')->assertStatus(401);
        $this->assertSame([], $this->drive->pulled);

        $this->postJson('/webhooks/nope', [])->assertNotFound();
        config(['jotter.vault_stores.drivers' => ['local']]);
        $this->deliver(['accounts' => ['acct-1']])->assertNotFound();
    }

    public function test_an_oversized_body_is_refused(): void
    {
        $body = str_repeat('a', 1024 * 1024 + 1);
        $this->call('POST', '/webhooks/testdrive', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)->assertStatus(413);
    }

    public function test_the_doctor_reports_a_missing_app_and_stores_waiting_for_reconnect(): void
    {
        $check = fn () => collect(app(InstanceDoctor::class)->run()->checks)->firstWhere('id', 'oauth_vault');

        config(['app.url' => 'https://jotter.test']);
        \Illuminate\Support\Facades\URL::forceRootUrl('https://jotter.test');
        \Illuminate\Support\Facades\URL::forceScheme('https');
        $this->assertTrue($check()->passed, $check()->message);

        $this->store('acct-1', TenantVaultStore::STATUS_REAUTH_REQUIRED);
        config(['jotter.oauth_vaults.apps.testdrive' => []]);
        $result = $check();
        $this->assertFalse($result->passed);
        $this->assertStringContainsString('no OAuth app registered', $result->message);
        $this->assertStringContainsString('needs Reconnect', $result->message);
    }
}
