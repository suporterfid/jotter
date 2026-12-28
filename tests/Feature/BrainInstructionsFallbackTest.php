<?php

namespace Tests\Feature;

use App\Domain\Auth\MachineTokenIssuer;
use App\Domain\Auth\MachineTokenOptions;
use App\Domain\Vault\VaultStorage;
use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Brains adopted from existing repositories keep their instructions in
 * AGENTS.md and README.md; get_brain_context, initialize and list_workspaces
 * find them, and get_brain_context tells the credential where it may write (#472).
 */
final class BrainInstructionsFallbackTest extends TestCase
{
    use RefreshDatabase;

    private string $vaultRoot;

    private Tenant $tenant;

    private Workspace $workspace;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jotter.auth_bypass' => false, 'jotter.auth_provider' => 'local']);

        $this->vaultRoot = sys_get_temp_dir().'/jotter-brain-fallback-'.uniqid('', true);
        File::ensureDirectoryExists($this->vaultRoot);
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme']);
        $this->workspace = Workspace::create(['tenant_id' => $this->tenant->id, 'slug' => 'dev-vps', 'name' => 'dev-vps-brain', 'vault_path' => $this->vaultRoot]);
        $this->user = User::factory()->create(['is_admin' => false, 'name' => 'Joe']);
        Membership::create(['tenant_id' => $this->tenant->id, 'workspace_id' => $this->workspace->id, 'subject_id' => (string) $this->user->id, 'role' => 'editor']);

        $storage = app(VaultStorage::class);
        $storage->write($this->workspace, 'AGENTS.md', "# AGENTS.md\n\nRead 00-contexto/estado-atual.md first.\n", (string) $this->user->id);
        $storage->write($this->workspace, 'README.md', "---\ntitle: x\n---\n# dev-vps brain\n\n> Badge line\n\nMemory of the **dev environment** and the `tailnet`, for agents.\n\nSecond paragraph.\n", (string) $this->user->id);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->vaultRoot);
        parent::tearDown();
    }

    /**
     * @param list<string> $writePaths
     */
    private function token(array $scopes = ['mcp:read'], array $writePaths = []): string
    {
        $options = MachineTokenOptions::fromInput($this->user, $this->tenant, $scopes, null, $writePaths, 'hermes');

        return app(MachineTokenIssuer::class)->issue($this->user, $this->tenant, 'brain', $options)['plain'];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function mcp(string $plain, array $payload): TestResponse
    {
        $response = $this->withToken($plain)->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1] + $payload);
        $this->flushHeaders();

        return $response;
    }

    private function context(string $plain): array
    {
        return $this->mcp($plain, ['method' => 'tools/call', 'params' => ['name' => 'get_brain_context', 'arguments' => []]])
            ->assertOk()->json('result.structuredContent');
    }

    public function test_context_falls_back_to_agents_md_and_readme_md(): void
    {
        $context = $this->context($this->token());

        $this->assertSame('AGENTS.md', $context['instructions_path']);
        $this->assertStringContainsString('estado-atual.md first', $context['instructions']);
        $this->assertSame('README.md', $context['readme_path']);
        $this->assertStringContainsString('dev environment', $context['readme']);
    }

    public function test_the_brain_folder_wins_over_the_root_files(): void
    {
        app(VaultStorage::class)->write($this->workspace, '_brain/instructions.md', "# Rules\n\nJotter layout.\n", (string) $this->user->id);
        app(VaultStorage::class)->write($this->workspace, '_brain/README.md', "# Start\n\nJotter readme.\n", (string) $this->user->id);

        $context = $this->context($this->token());

        $this->assertSame('_brain/instructions.md', $context['instructions_path']);
        $this->assertStringContainsString('Jotter layout', $context['instructions']);
        $this->assertSame('_brain/README.md', $context['readme_path']);
    }

    public function test_write_access_lists_the_token_write_paths(): void
    {
        $writer = $this->context($this->token(['mcp:read', 'mcp:write'], ['inbox/{client}/**:create,append']));
        $this->assertTrue($writer['write_access']['can_write']);
        $this->assertSame([['glob' => 'inbox/hermes/**', 'ops' => ['create', 'append']]], $writer['write_access']['write_paths']);
        $this->assertContains('_brain/', $writer['write_access']['protected_folders']);
        $this->assertSame(['AGENTS.md', 'README.md'], $writer['write_access']['protected_files']);

        $reader = $this->context($this->token());
        $this->assertFalse($reader['write_access']['can_write']);
        $this->assertSame([], $reader['write_access']['write_paths']);
    }

    public function test_initialize_uses_agents_md(): void
    {
        $instructions = $this->mcp($this->token(), ['method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 't', 'version' => '1']]])
            ->assertOk()->json('result.instructions');

        $this->assertStringContainsString('--- Workspace instructions (AGENTS.md) ---', $instructions);
        $this->assertStringContainsString('estado-atual.md first', $instructions);
    }

    public function test_list_workspaces_describes_each_brain_with_its_readme(): void
    {
        $text = $this->mcp($this->token(), ['method' => 'tools/call', 'params' => ['name' => 'list_workspaces', 'arguments' => []]])
            ->assertOk()->json('result.content.0.text');
        $workspaces = json_decode($text, true);

        $this->assertSame('Memory of the dev environment and the tailnet, for agents.', $workspaces[0]['description']);
    }

    public function test_description_is_bounded(): void
    {
        app(VaultStorage::class)->write($this->workspace, 'README.md', "# Long\n\n".str_repeat('word ', 100)."\n", (string) $this->user->id);

        $text = $this->mcp($this->token(), ['method' => 'tools/call', 'params' => ['name' => 'list_workspaces', 'arguments' => []]])->json('result.content.0.text');

        $this->assertLessThanOrEqual(200, mb_strlen(json_decode($text, true)[0]['description']));
    }
}
