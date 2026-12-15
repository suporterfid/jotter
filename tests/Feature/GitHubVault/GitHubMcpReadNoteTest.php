<?php

namespace Tests\Feature\GitHubVault;

use App\Domain\Mcp\McpToolCatalog;
use App\Domain\Vault\Store\GitHub\GitHubSync;
use App\Models\MachineToken;
use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\InteractsWithFakeGitHub;
use Tests\TestCase;

/**
 * read_note on a workspace adopted from GitHub returns the text in
 * structuredContent too, matching its outputSchema (#470).
 */
class GitHubMcpReadNoteTest extends TestCase
{
    use InteractsWithFakeGitHub;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jotter.auth_bypass' => false, 'jotter.auth_provider' => 'local']);
        $this->setUpFakeGitHub();
    }

    public function test_read_note_on_a_github_workspace_returns_the_text_in_structured_content(): void
    {
        $markdown = "# Agents\n\nRead 00-contexto/estado-atual.md first.\n";
        $this->github->createRepo('acme/brain', ['AGENTS.md' => $markdown]);
        $tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme']);
        $store = $this->patStore($tenant, 'acme/brain');
        $workspace = $this->workspaceOn($store, 'brain');
        $this->assertSame('pulled', app(GitHubSync::class)->pull($store)['status']);

        $user = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        Membership::create(['tenant_id' => $tenant->id, 'workspace_id' => $workspace->id, 'subject_id' => (string) $user->id, 'role' => 'editor']);
        MachineToken::create([
            'tenant_id' => $tenant->id,
            'subject_id' => (string) $user->id,
            'name' => 'Brain agent',
            'token_hash' => MachineToken::hashToken('mcp_token_brain'),
        ]);

        $response = $this->withHeader('Authorization', 'Bearer mcp_token_brain')->postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'method' => 'tools/call',
            'params' => ['name' => 'read_note', 'arguments' => ['workspace_id' => $workspace->id, 'path' => 'AGENTS.md']],
            'id' => 1,
        ]);

        $response->assertOk();
        $response->assertJsonPath('result.content.0.text', $markdown);
        $response->assertJsonPath('result.structuredContent.content', $markdown);
        $response->assertJsonPath('result.structuredContent.sha256', hash('sha256', $markdown));

        $schema = collect(McpToolCatalog::definitions())->firstWhere('name', 'read_note')['outputSchema'];
        foreach ($schema['required'] as $field) {
            $this->assertArrayHasKey($field, $response->json('result.structuredContent'));
        }
    }
}
