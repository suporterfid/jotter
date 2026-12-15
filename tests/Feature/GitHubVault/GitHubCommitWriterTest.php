<?php

namespace Tests\Feature\GitHubVault;

use App\Domain\Auth\MachineTokenIssuer;
use App\Domain\Auth\MachineTokenOptions;
use App\Domain\Vault\Store\GitHub\GitHubFlusher;
use App\Domain\Vault\Store\GitHub\GitHubSync;
use App\Models\MachineToken;
use App\Models\Membership;
use App\Models\OAuthClient;
use App\Models\Tenant;
use App\Models\TenantVaultStore;
use App\Models\User;
use App\Models\VaultJournalEntry;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\InteractsWithFakeGitHub;
use Tests\TestCase;

/**
 * Agent writes over MCP are committed with the writer's display name and
 * the credential's label, never an e-mail address (#471).
 */
class GitHubCommitWriterTest extends TestCase
{
    use InteractsWithFakeGitHub;
    use RefreshDatabase;

    private Tenant $tenant;

    private TenantVaultStore $store;

    private Workspace $workspace;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jotter.auth_bypass' => false, 'jotter.auth_provider' => 'local']);
        $this->setUpFakeGitHub();
        $this->github->createRepo('acme/brain', ['AGENTS.md' => "# Agents\n"]);
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme']);
        $this->store = $this->patStore($this->tenant, 'acme/brain');
        $this->workspace = $this->workspaceOn($this->store, 'brain');
        app(GitHubSync::class)->pull($this->store);
        $this->owner = User::factory()->create(['name' => 'Alex', 'email' => 'alex@example.com', 'is_admin' => false]);
        Membership::create(['tenant_id' => $this->tenant->id, 'workspace_id' => $this->workspace->id, 'subject_id' => (string) $this->owner->id, 'role' => 'editor']);
    }

    private function issue(string $name): array
    {
        $options = MachineTokenOptions::fromInput($this->owner, $this->tenant, ['mcp:read', 'mcp:write'], null, ['inbox/**:create,append'], 'hermes');

        return app(MachineTokenIssuer::class)->issue($this->owner, $this->tenant, $name, $options);
    }

    private function createNote(string $plain, string $path): void
    {
        $this->withToken($plain)->postJson('/api/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'create_note', 'arguments' => ['workspace_id' => $this->workspace->id, 'path' => $path, 'content' => "# Test\n"]],
        ])->assertOk()->assertJsonMissingPath('result.isError');
        $this->flushHeaders();
    }

    private function flush(): void
    {
        $this->assertSame('flushed', app(GitHubFlusher::class)->flush($this->store, ignoreBackoff: true)['status']);
    }

    public function test_a_machine_token_write_names_the_user_and_the_token(): void
    {
        $this->createNote($this->issue('Hermes VPS')['plain'], 'inbox/hermes.md');

        $row = VaultJournalEntry::query()->where('path', 'inbox/hermes.md')->firstOrFail();
        $this->assertSame((string) $this->owner->id, $row->actor_id);
        $this->assertSame('Alex via Hermes VPS', $row->actor_name);

        $this->flush();
        $message = $this->github->log('acme/brain')[0];
        $this->assertStringContainsString('Alex via Hermes VPS', $message);
        $this->assertStringNotContainsString('@', $message);
    }

    public function test_an_oauth_write_names_the_oauth_client(): void
    {
        $issued = $this->issue('ignored');
        $client = OAuthClient::create(['client_id' => 'client-claude', 'kind' => 'dcr', 'name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'], 'auth_method' => 'none']);
        MachineToken::query()->whereKey($issued['token']->id)->update(['kind' => MachineToken::KIND_OAUTH, 'client_id' => $client->id]);

        $this->createNote($issued['plain'], 'inbox/claude.md');

        $this->assertSame('Alex via Claude', VaultJournalEntry::query()->where('path', 'inbox/claude.md')->value('actor_name'));
        $this->flush();
        $this->assertStringContainsString('Alex via Claude', $this->github->log('acme/brain')[0]);
    }

    public function test_a_token_named_after_an_email_falls_back_to_the_client_slug(): void
    {
        $this->createNote($this->issue('alex@example.com')['plain'], 'inbox/slug.md');

        $this->assertSame('Alex via hermes', VaultJournalEntry::query()->where('path', 'inbox/slug.md')->value('actor_name'));
        $this->flush();
        $this->assertStringNotContainsString('@', $this->github->log('acme/brain')[0]);
    }
}
