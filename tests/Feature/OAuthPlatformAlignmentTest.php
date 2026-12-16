<?php

namespace Tests\Feature;

use App\Domain\OAuth\OAuthServer;
use App\Domain\OAuth\RedirectUriPolicy;
use App\Http\Controllers\OAuthAuthorizeController;
use App\Models\Membership;
use App\Models\OAuthClient;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\OAuthFlow;
use Tests\TestCase;

/**
 * Alignment with the MCP integration field guide (issues #496–#501): the
 * consent hand-back page and CSP, the default redirect allowlist, the refused
 * registration log, operator-created clients and HTTP Basic for Gemini
 * Enterprise, no-store headers, and consent defaults.
 */
final class OAuthPlatformAlignmentTest extends TestCase
{
    use OAuthFlow;
    use RefreshDatabase;

    private Workspace $brain;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jotter.auth_bypass' => false, 'jotter.auth_provider' => 'local', 'jotter.oauth.enabled' => true, 'app.url' => 'https://brain.example.test']);

        $tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme']);
        $this->brain = Workspace::create(['tenant_id' => $tenant->id, 'slug' => 'brain', 'name' => 'Brain', 'vault_path' => storage_path('app/vaults/oauth_align_'.uniqid())]);
        $this->user = User::factory()->create(['is_admin' => false, 'email' => 'joe@acme.test']);
        Membership::create(['tenant_id' => $tenant->id, 'workspace_id' => $this->brain->id, 'subject_id' => (string) $this->user->id, 'role' => 'editor']);
    }

    public function test_consent_post_hands_back_through_a_page_under_csp_form_action(): void
    {
        $client = $this->registerClient();
        $consent = $this->actingAs($this->user)->get($this->authorizeUrl($client['client_id']))->assertOk();
        $this->assertStringContainsString("form-action 'self'", (string) $consent->headers->get('Content-Security-Policy'));
        $consent->assertHeader('Referrer-Policy', 'no-referrer');

        $response = $this->post('/oauth/authorize', [
            'request_id' => $this->consentRequestId($consent),
            'decision' => 'approve',
            'workspace_ids' => [$this->brain->id],
            'client_slug' => 'claude',
            'expires' => '90d',
        ]);

        $response->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertNull($response->headers->get('Location'));
        $this->assertStringContainsString("form-action 'self'", (string) $response->headers->get('Content-Security-Policy'));
        $html = (string) $response->getContent();
        $this->assertStringContainsString('http-equiv="refresh"', $html);
        $this->assertStringContainsString('<meta name="referrer" content="no-referrer">', $html);
        $this->assertStringNotContainsString('<script', $html);

        $target = $this->handBackTarget($response);
        $this->assertStringStartsWith('https://claude.ai/api/mcp/auth_callback?code=jt_oac_', $target);
        $this->assertStringContainsString('state=state-123', $target);
        $this->assertStringContainsString('iss=https%3A%2F%2Fbrain.example.test', $target);
        // The URL is HTML-escaped in the page: no raw "&" between parameters.
        $this->assertStringNotContainsString('&state=', $html);
    }

    public function test_write_starts_unticked_even_when_the_client_asks_for_it(): void
    {
        $client = $this->registerClient();
        $consent = $this->actingAs($this->user)
            ->get($this->authorizeUrl($client['client_id'], ['scope' => 'mcp:read mcp:write offline_access']))
            ->assertOk();

        $this->assertDoesNotMatchRegularExpression('/name="write" value="1"\s+checked/', (string) $consent->getContent());
    }

    public function test_consent_names_the_vendor_from_the_redirect_host(): void
    {
        $consent = $this->actingAs($this->user)->get($this->authorizeUrl($this->registerClient()['client_id']))->assertOk();
        $consent->assertSeeText('processed by Anthropic (claude.ai)');

        $this->assertSame('Anthropic', OAuthAuthorizeController::vendorFor('claude.com'));
        $this->assertSame('OpenAI', OAuthAuthorizeController::vendorFor('chatgpt.com'));
        $this->assertSame('Google', OAuthAuthorizeController::vendorFor('vertexaisearch.cloud.google.com'));
        $this->assertSame('Meta', OAuthAuthorizeController::vendorFor('agent.meta.ai'));
        $this->assertNull(OAuthAuthorizeController::vendorFor('evilgoogle.com'));
        $this->assertNull(OAuthAuthorizeController::vendorFor('example.org'));

        config(['jotter.oauth.redirect_allowlist' => ['https://agents.example.org/cb']]);
        $this->redirectUri = 'https://agents.example.org/cb';
        $other = $this->get($this->authorizeUrl($this->registerClient('https://agents.example.org/cb', 'Agent')['client_id']))->assertOk();
        $other->assertSeeText('processed by the owner of agents.example.org');
    }

    public function test_default_allowlist_covers_claude_and_chatgpt_but_not_muse(): void
    {
        $policy = new RedirectUriPolicy(RedirectUriPolicy::DEFAULT_ALLOWLIST);

        foreach ([
            'https://claude.ai/api/mcp/auth_callback',
            'https://claude.com/api/mcp/auth_callback',
            'https://chatgpt.com/connector_platform_oauth_redirect',
            'http://localhost:33418/callback',
            'http://127.0.0.1:8080/oauth/cb',
        ] as $uri) {
            $this->assertTrue($policy->allowedForRegistration($uri), $uri);
        }
        $this->assertFalse($policy->allowedForRegistration('https://agent.meta.ai/api/hatch/oauth/callback'), 'Muse is opt-in');
        $this->assertFalse($policy->allowedForRegistration('https://chatgpt.com/other'));
    }

    public function test_refused_registrations_are_logged_without_the_ip(): void
    {
        $log = storage_path('logs/oauth-refused-test-'.uniqid().'.log');
        config(['logging.channels.oauth' => ['driver' => 'single', 'path' => $log, 'level' => 'info']]);

        $this->postJson('/oauth/register', [
            'client_name' => 'Muse',
            'redirect_uris' => ['https://agent.meta.ai/api/hatch/oauth/callback'],
            'token_endpoint_auth_method' => 'none',
            'grant_types' => ['authorization_code', 'refresh_token'],
        ], ['REMOTE_ADDR' => '203.0.113.77'])->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');

        $this->assertFileExists($log);
        $contents = (string) file_get_contents($log);
        @unlink($log);
        $this->assertStringContainsString('oauth.registration_refused', $contents);
        $this->assertStringContainsString('https://agent.meta.ai/api/hatch/oauth/callback', $contents);
        $this->assertStringContainsString('"client_name":"Muse"', $contents);
        $this->assertStringContainsString('"token_endpoint_auth_method":"none"', $contents);
        $this->assertStringNotContainsString('203.0.113.77', $contents);
    }

    public function test_gemini_style_manual_client_with_basic_and_an_empty_password(): void
    {
        $this->redirectUri = 'https://vertexaisearch.cloud.google.com/oauth-redirect';
        $this->assertSame(0, Artisan::call('oauth:client', ['name' => 'Gemini Enterprise', 'redirect_uri' => [$this->redirectUri], '--json' => true]));
        $printed = json_decode(trim(Artisan::output()), true);
        $clientId = (string) $printed['client_id'];
        $this->assertSame('', $printed['client_secret']);
        $this->assertSame('https://brain.example.test/api/mcp', $printed['mcp_server_url']);
        $this->assertSame(OAuthClient::KIND_MANUAL, OAuthClient::query()->where('client_id', $clientId)->sole()->kind);

        $consent = $this->actingAs($this->user)->get($this->authorizeUrl($clientId))->assertOk();
        $consent->assertSeeText('processed by Google (vertexaisearch.cloud.google.com)');
        $code = $this->approve($this->consentRequestId($consent), [$this->brain->id])['code'];

        $form = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri,
            'code_verifier' => $this->verifier,
        ];

        // A pasted secret is refused with a readable message and burns nothing.
        $this->withHeader('Authorization', 'Basic '.base64_encode(rawurlencode($clientId).':oops'))
            ->post('/oauth/token', $form)
            ->assertStatus(401)->assertJsonPath('error', 'invalid_client')
            ->assertJson(fn ($json) => $json->where('error_description', fn (string $text): bool => str_contains($text, 'no client secret'))->etc());

        // A body client_id that differs from the Basic user is refused.
        $this->withHeader('Authorization', 'Basic '.base64_encode(rawurlencode($clientId).':'))
            ->post('/oauth/token', $form + ['client_id' => 'jtc_someone_else'])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_request');

        // Basic with the client id and an empty password works (Gemini's default).
        $tokens = $this->withHeader('Authorization', 'Basic '.base64_encode(rawurlencode($clientId).':'))
            ->post('/oauth/token', $form + ['client_id' => $clientId])
            ->assertOk();
        $this->flushHeaders();
        $this->assertStringStartsWith(OAuthServer::ACCESS_PREFIX, (string) $tokens->json('access_token'));
        $this->mcpPing((string) $tokens->json('access_token'))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_public_clients_cannot_send_a_secret_in_the_body(): void
    {
        $client = $this->registerClient();

        $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $client['client_id'], 'client_secret' => 'pasted', 'refresh_token' => 'x'])
            ->assertStatus(401)->assertJsonPath('error', 'invalid_client');
        // An empty client_secret field is treated as absent.
        $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $client['client_id'], 'client_secret' => '', 'refresh_token' => 'x'])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_oauth_client_command_validates_lists_and_deletes(): void
    {
        $this->assertSame(1, Artisan::call('oauth:client', ['name' => 'Bad', 'redirect_uri' => ['http://evil.example/cb']]));
        $this->assertSame(1, Artisan::call('oauth:client', ['name' => 'Bad', 'redirect_uri' => ['https://evil.example/cb#frag']]));
        $this->assertSame(1, Artisan::call('oauth:client', ['name' => '', 'redirect_uri' => []]));
        $this->assertSame(0, OAuthClient::query()->count());

        Artisan::call('oauth:client', ['name' => 'Gemini', 'redirect_uri' => ['https://vertexaisearch.cloud.google.com/oauth-redirect'], '--json' => true]);
        $clientId = (string) json_decode(trim(Artisan::output()), true)['client_id'];

        Artisan::call('oauth:client', ['--list' => true, '--json' => true]);
        $this->assertSame([$clientId], array_column(json_decode(trim(Artisan::output()), true), 'client_id'));

        $this->assertSame(0, Artisan::call('oauth:client', ['--delete' => $clientId]));
        $this->assertSame(0, OAuthClient::query()->count());
    }

    public function test_prune_never_removes_manual_clients(): void
    {
        $manual = OAuthClient::create(['client_id' => 'jtc_manual', 'kind' => OAuthClient::KIND_MANUAL, 'name' => 'Gemini', 'redirect_uris' => ['https://vertexaisearch.cloud.google.com/oauth-redirect'], 'auth_method' => 'none']);
        $dcr = OAuthClient::create(['client_id' => 'jtc_idle', 'kind' => OAuthClient::KIND_DCR, 'name' => 'Idle', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'], 'auth_method' => 'none']);
        OAuthClient::query()->whereKey([$manual->id, $dcr->id])->update(['created_at' => now()->subDays(90)]);

        Artisan::call('oauth:prune');

        $this->assertTrue(OAuthClient::query()->whereKey($manual->id)->exists());
        $this->assertFalse(OAuthClient::query()->whereKey($dcr->id)->exists());
    }

    public function test_discovery_and_mcp_answers_are_never_cached(): void
    {
        $this->get('/.well-known/oauth-authorization-server')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->get('/.well-known/oauth-protected-resource/api/mcp')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->get('/.well-known/oauth-protected-resource')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])
            ->assertStatus(401)->assertHeader('Cache-Control', 'no-store, private');
    }
}
