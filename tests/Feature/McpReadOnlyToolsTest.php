<?php

namespace Tests\Feature;

use App\Domain\Vault\VaultStorage;
use App\Models\MachineToken;
use App\Models\Membership;
use App\Models\Note;
use App\Models\NoteAclEntry;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class McpReadOnlyToolsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jotter.auth_bypass' => false]);
        config(['jotter.auth_provider' => 'local']);
    }

    public function test_read_only_mcp_tools_and_cross_workspace_denial(): void
    {
        $tenant = Tenant::create(['slug' => 'default', 'name' => 'Default']);
        
        $workspaceA = Workspace::create([
            'tenant_id' => $tenant->id,
            'slug' => 'ws-a',
            'name' => 'Workspace A',
            'vault_path' => storage_path('app/vaults/mcp_a_'.uniqid()),
        ]);

        $workspaceB = Workspace::create([
            'tenant_id' => $tenant->id,
            'slug' => 'ws-b',
            'name' => 'Workspace B',
            'vault_path' => storage_path('app/vaults/mcp_b_'.uniqid()),
        ]);

        $user = User::factory()->create(['is_admin' => false, 'is_active' => true]);

        // User is member ONLY of Workspace A
        Membership::create([
            'tenant_id' => $tenant->id,
            'workspace_id' => $workspaceA->id,
            'subject_id' => (string) $user->id,
            'role' => 'editor',
        ]);

        $plainToken = 'mcp_token_ws_a';
        MachineToken::create([
            'tenant_id' => $tenant->id,
            'subject_id' => (string) $user->id,
            'name' => 'WS-A Agent',
            'token_hash' => MachineToken::hashToken($plainToken),
        ]);

        // 1. Authorized call on Workspace A succeeds
        $listRes = $this->withHeader('Authorization', 'Bearer '.$plainToken)
            ->postJson('/api/mcp', [
                'jsonrpc' => '2.0',
                'method' => 'tools/call',
                'params' => [
                    'name' => 'list_notes',
                    'arguments' => ['workspace_id' => $workspaceA->id],
                ],
                'id' => 1,
            ]);
        $listRes->assertOk();

        // 2. Unauthorized call on Workspace B is denied (403 / error -32003) per tool
        $tools = ['list_notes', 'read_note', 'search_notes', 'get_backlinks'];
        foreach ($tools as $tool) {
            $deniedRes = $this->withHeader('Authorization', 'Bearer '.$plainToken)
                ->postJson('/api/mcp', [
                    'jsonrpc' => '2.0',
                    'method' => 'tools/call',
                    'params' => [
                        'name' => $tool,
                        'arguments' => ['workspace_id' => $workspaceB->id],
                    ],
                    'id' => 1,
                ]);
            $deniedRes->assertStatus(403);
            $deniedRes->assertJsonPath('error.code', -32003);
        }

        // 3. read_note on an existing, authorized note returns its actual content
        $storage = $this->app->make(VaultStorage::class);
        $storage->write($workspaceA, 'mcp-read-note.md', "# MCP Read Note\nActual content.");

        $readRes = $this->withHeader('Authorization', 'Bearer '.$plainToken)
            ->postJson('/api/mcp', [
                'jsonrpc' => '2.0',
                'method' => 'tools/call',
                'params' => [
                    'name' => 'read_note',
                    'arguments' => ['workspace_id' => $workspaceA->id, 'path' => 'mcp-read-note.md'],
                ],
                'id' => 1,
            ]);
        $readRes->assertOk();
        $readRes->assertJsonPath('result.content.0.text', "# MCP Read Note\nActual content.");
        // Clients that honour outputSchema read only structuredContent (#470).
        $readRes->assertJsonPath('result.structuredContent.content', "# MCP Read Note\nActual content.");
        $readRes->assertJsonPath('result.structuredContent.path', 'mcp-read-note.md');
        $readRes->assertJsonPath('result.structuredContent.sha256', hash('sha256', "# MCP Read Note\nActual content."));
    }

    public function test_list_notes_pages_through_a_folder_and_search_notes_takes_a_limit(): void
    {
        $tenant = Tenant::create(['slug' => 'default', 'name' => 'Default']);
        $workspace = Workspace::create([
            'tenant_id' => $tenant->id,
            'slug' => 'ws-pages',
            'name' => 'Pages',
            'vault_path' => storage_path('app/vaults/mcp_pages_'.uniqid()),
        ]);
        $user = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        Membership::create(['tenant_id' => $tenant->id, 'workspace_id' => $workspace->id, 'subject_id' => (string) $user->id, 'role' => 'editor']);
        MachineToken::create(['tenant_id' => $tenant->id, 'subject_id' => (string) $user->id, 'name' => 'Pages', 'token_hash' => MachineToken::hashToken('mcp_token_pages')]);

        $storage = $this->app->make(VaultStorage::class);
        foreach (['a_b/1.md', 'a_b/sub/2.md', 'a_b/3.md', 'axb/4.md', '5.md'] as $path) {
            $storage->write($workspace, $path, "# Nota\nUsa R2.\n");
        }

        $first = $this->callTool('list_notes', ['limit' => 2, 'folder' => '/a_b/']);
        $this->assertSame(['a_b/1.md', 'a_b/sub/2.md'], array_column($first, 'path'));
        $next = $this->callTool('list_notes', ['limit' => 2, 'folder' => 'a_b', 'after_id' => $first[1]['id']]);
        $this->assertSame(['a_b/3.md'], array_column($next, 'path'));
        $this->assertCount(5, $this->callTool('list_notes', []));

        $found = $this->callTool('search_notes', ['query' => 'R2', 'limit' => 3]);
        $this->assertCount(3, $found);
        $this->assertNotNull($found[0]['updated_at']);

        // A note granted to someone else stays hidden from the short-term lookup and the listing.
        $hidden = Note::query()->where('path', '5.md')->firstOrFail();
        $group = WorkspaceGroup::create(['workspace_id' => $workspace->id, 'name' => 'Others']);
        $group->members()->attach(User::factory()->create()->id);
        NoteAclEntry::create(['note_id' => $hidden->id, 'principal_type' => 'group', 'principal_id' => $group->id, 'permission' => 'view']);
        $this->assertNotContains('5.md', array_column($this->callTool('search_notes', ['query' => 'R2']), 'path'));
        $this->assertNotContains('5.md', array_column($this->callTool('list_notes', ['after_id' => $hidden->id - 1]), 'path'));
    }

    /**
     * @param array<string, mixed> $arguments
     * @return list<array<string, mixed>>
     */
    private function callTool(string $name, array $arguments): array
    {
        $response = $this->withHeader('Authorization', 'Bearer mcp_token_pages')->postJson('/api/mcp', [
            'jsonrpc' => '2.0', 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments], 'id' => 1,
        ])->assertOk();

        return json_decode((string) $response->json('result.content.0.text'), true);
    }
}
