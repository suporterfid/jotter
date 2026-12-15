<?php

namespace Tests\Feature;

use App\Domain\Audit\AuditEvent;
use App\Domain\Auth\MachineTokenIssuer;
use App\Domain\Auth\MachineTokenOptions;
use App\Domain\Vault\Store\GitHub\GitHubSync;
use App\Domain\Vault\VaultStorage;
use App\Models\AuditLog;
use App\Models\Membership;
use App\Models\Note;
use App\Models\Tenant;
use App\Models\User;
use App\Models\VaultJournalEntry;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Tests\Support\InteractsWithFakeGitHub;
use Tests\TestCase;
use ZipArchive;

/**
 * Every Markdown write path refuses plaintext credentials (#473), without
 * echoing the value, and GitHub pulls are left alone.
 */
final class SecretScanOnWriteTest extends TestCase
{
    use InteractsWithFakeGitHub;
    use RefreshDatabase;

    /** Built at runtime so this file itself does not trip secret scanners. */
    private string $key;

    private string $vault;

    private Tenant $tenant;

    private Workspace $workspace;

    private User $admin;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jotter.auth_bypass' => false, 'jotter.auth_provider' => 'local']);
        $this->key = 'AKIA'.'ABCDEFGHIJKLMNOP';
        $this->vault = sys_get_temp_dir().'/jotter-secret-scan-'.uniqid('', true);
        File::ensureDirectoryExists($this->vault);
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme']);
        $this->workspace = Workspace::create(['tenant_id' => $this->tenant->id, 'slug' => 'brain', 'name' => 'Brain', 'vault_path' => $this->vault]);
        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->editor = User::factory()->create(['is_admin' => false, 'name' => 'Joe']);
        Membership::create(['tenant_id' => $this->tenant->id, 'workspace_id' => $this->workspace->id, 'subject_id' => (string) $this->editor->id, 'role' => 'editor']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->vault);
        parent::tearDown();
    }

    private function token(): string
    {
        $options = MachineTokenOptions::fromInput($this->editor, $this->tenant, ['mcp:read', 'mcp:write'], null, ['inbox/**:create,append,update'], 'hermes');

        return app(MachineTokenIssuer::class)->issue($this->editor, $this->tenant, 'Hermes', $options)['plain'];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function tool(string $name, array $arguments): TestResponse
    {
        $response = $this->withToken($this->token())->postJson('/api/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => ['workspace_id' => $this->workspace->id] + $arguments],
        ]);
        $this->flushHeaders();

        return $response;
    }

    private function assertRefusedWithoutValue(TestResponse $response, string $text): void
    {
        $this->assertStringContainsString('aws-access-key-id', $text);
        $this->assertStringNotContainsString($this->key, (string) $response->getContent());
    }

    public function test_mcp_create_with_a_key_is_refused_and_nothing_is_written(): void
    {
        $response = $this->tool('create_note', ['path' => 'inbox/leak.md', 'content' => "# Leak\n\nkey: {$this->key}\n"]);

        $response->assertOk()->assertJsonPath('result.isError', true);
        $text = (string) $response->json('result.content.0.text');
        $this->assertRefusedWithoutValue($response, $text);
        $this->assertStringContainsString('line 3', $text);
        $this->assertFileDoesNotExist($this->vault.'/inbox/leak.md');
        $this->assertSame(0, Note::query()->where('path', 'inbox/leak.md')->count());
        $this->assertSame(0, VaultJournalEntry::query()->count());

        $audit = AuditLog::query()->where('event', AuditEvent::VAULT_SECRET_WRITE_REFUSED->value)->firstOrFail();
        $this->assertStringNotContainsString($this->key, json_encode($audit->toArray()));
    }

    public function test_mcp_append_and_update_are_refused(): void
    {
        $this->tool('create_note', ['path' => 'inbox/ok.md', 'content' => "# Ok\n"])->assertJsonMissingPath('result.isError');

        $append = $this->tool('append_to_note', ['path' => 'inbox/ok.md', 'content' => "token {$this->key}"]);
        $append->assertJsonPath('result.isError', true);
        $this->assertRefusedWithoutValue($append, (string) $append->json('result.content.0.text'));

        $sha = hash('sha256', (string) file_get_contents($this->vault.'/inbox/ok.md'));
        $update = $this->tool('update_note', ['path' => 'inbox/ok.md', 'content' => "# Ok\n{$this->key}\n", 'expected_sha256' => $sha]);
        $update->assertJsonPath('result.isError', true);
        $this->assertSame("# Ok\n", file_get_contents($this->vault.'/inbox/ok.md'));
    }

    public function test_placeholders_are_not_secrets(): void
    {
        $content = "# Setup\n\n`JOTTER_TEST_S3_SECRET=<placeholder>`, `KEY=...`, `DB_PASSWORD=\${DB_PASSWORD}`\n";

        $this->tool('create_note', ['path' => 'inbox/setup.md', 'content' => $content])->assertJsonMissingPath('result.isError');
        $this->assertFileExists($this->vault.'/inbox/setup.md');
    }

    public function test_the_editor_api_refuses_create_and_update(): void
    {
        $this->actingAs($this->admin);
        $create = $this->postJson("/api/workspaces/{$this->workspace->id}/notes", ['path' => 'leak.md', 'content' => $this->key]);
        $create->assertStatus(422)->assertJsonValidationErrors('content');
        $this->assertRefusedWithoutValue($create, (string) json_encode($create->json('errors.content')));
        $this->assertFileDoesNotExist($this->vault.'/leak.md');

        $note = $this->postJson("/api/workspaces/{$this->workspace->id}/notes", ['path' => 'ok.md', 'content' => "# Ok\n"])->assertCreated()->json('data.id');
        $this->putJson("/api/workspaces/{$this->workspace->id}/notes/{$note}", ['content' => "# Ok\n{$this->key}\n"])->assertStatus(422);
        $this->assertSame("# Ok\n", file_get_contents($this->vault.'/ok.md'));
    }

    public function test_webdav_put_of_markdown_is_refused(): void
    {
        $response = $this->actingAs($this->admin)->call('PUT', "/api/webdav/{$this->workspace->id}/leak.md", [], [], [], [], "x {$this->key}");

        $response->assertStatus(422);
        $this->assertRefusedWithoutValue($response, (string) $response->getContent());
        $this->assertFileDoesNotExist($this->vault.'/leak.md');
    }

    public function test_zip_import_skips_the_note_with_a_key_and_keeps_the_others(): void
    {
        $zipPath = sys_get_temp_dir().'/secret_import_'.uniqid().'.zip';
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('clean.md', "# Clean\n");
        $zip->addFromString('leak.md', "# Leak\n{$this->key}\n");
        $zip->close();

        $response = $this->actingAs($this->admin)->postJson("/api/workspaces/{$this->workspace->id}/import", [
            'archive' => new UploadedFile($zipPath, 'archive.zip', 'application/zip', null, true),
        ]);

        $response->assertOk()->assertJsonPath('extracted_count', 1)->assertJsonPath('skipped_count', 1);
        $this->assertRefusedWithoutValue($response, (string) json_encode($response->json('errors')));
        $this->assertFileExists($this->vault.'/clean.md');
        $this->assertFileDoesNotExist($this->vault.'/leak.md');
    }

    public function test_the_check_can_be_disabled(): void
    {
        config(['jotter.secret_scan.enabled' => false]);

        $this->tool('create_note', ['path' => 'inbox/leak.md', 'content' => $this->key])->assertJsonMissingPath('result.isError');
        $this->assertFileExists($this->vault.'/inbox/leak.md');
    }

    public function test_a_github_pull_of_a_file_with_a_key_is_still_applied(): void
    {
        $this->setUpFakeGitHub();
        $this->github->createRepo('acme/brain', ['old.md' => "# Old\n{$this->key}\n"]);
        $store = $this->patStore($this->tenant, 'acme/brain');
        $github = $this->workspaceOn($store, 'gh');

        $this->assertSame('pulled', app(GitHubSync::class)->pull($store)['status']);
        $this->assertStringContainsString($this->key, app(VaultStorage::class)->readContents($github, 'old.md'));
    }
}
