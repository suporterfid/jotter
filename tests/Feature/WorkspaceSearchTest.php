<?php

namespace Tests\Feature;

use App\Domain\Vault\VaultStorage;
use App\Models\Tenant;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WorkspaceSearchTest extends TestCase
{
    use DatabaseMigrations;

    private string $vaultRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->vaultRoot = sys_get_temp_dir().'/jotter-search-'.uniqid('', true);
        mkdir($this->vaultRoot, 0755, true);

        $admin = \App\Models\User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin);
    }

    protected function tearDown(): void
    {
        $this->deleteTree($this->vaultRoot);

        parent::tearDown();
    }

    public function test_notes_have_a_fulltext_index_for_the_rebuildable_title_and_search_projection(): void
    {
        $this->assertTrue(
            Schema::hasIndex('notes', 'notes_title_search_content_fulltext', 'fulltext'),
        );
    }

    public function test_search_returns_ranked_workspace_scoped_matches_with_snippets(): void
    {
        $workspace = $this->makeWorkspace('primary');
        $otherWorkspace = $this->makeWorkspace('other');
        $storage = new VaultStorage;

        $titleMatch = $storage->write($workspace, 'rare-title.md', "# Zephyrneedle\nA short body.\n");
        $storage->write($workspace, 'body-match.md', "# Body match\nZephyrneedle appears only in this projected body.\n");
        $storage->write($otherWorkspace, 'private.md', "# Zephyrneedle\nThis must not cross workspace boundaries.\n");
        foreach (range(1, 4) as $number) {
            $storage->write($workspace, "filler-{$number}.md", "# Filler {$number}\nUnrelated notebook material.\n");
        }

        $response = $this->getJson("/api/workspaces/{$workspace->id}/search?q=Zephyrneedle");

        $response
            ->assertOk()
            ->assertJsonPath('data.0.id', $titleMatch->id)
            ->assertJsonPath('data.0.path', 'rare-title.md')
            ->assertJsonPath('data.0.title', 'Zephyrneedle')
            ->assertJsonMissing(['path' => 'private.md']);

        $results = $response->json('data');
        $this->assertCount(2, $results);
        $this->assertIsFloat($results[0]['relevance']);
        $this->assertGreaterThanOrEqual($results[1]['relevance'], $results[0]['relevance']);
        $this->assertStringContainsString('Zephyrneedle', $results[0]['snippet']);
        $this->assertLessThanOrEqual(240, mb_strlen($results[0]['snippet']));
        $this->assertArrayNotHasKey('search_content', $results[0]);
    }

    public function test_search_requires_a_non_blank_bounded_query_or_filters(): void
    {
        $workspace = $this->makeWorkspace('validation');

        $this->getJson("/api/workspaces/{$workspace->id}/search")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('q');

        $this->getJson("/api/workspaces/{$workspace->id}/search?q=%20%20%20")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('q');

        $this->getJson('/api/workspaces/'.$workspace->id.'/search?q='.str_repeat('a', 201))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('q');
    }

    public function test_search_snippets_include_a_matched_title_or_query_term(): void
    {
        $workspace = $this->makeWorkspace('snippets');
        $storage = new VaultStorage;

        $storage->write($workspace, 'title-only.md', "---\ntitle: Auroracrown\n---\nBody without the title token.\n");

        $titleOnly = $this->getJson("/api/workspaces/{$workspace->id}/search?q=Auroracrown");
        $titleOnly
            ->assertOk()
            ->assertJsonPath('data.0.title', 'Auroracrown');
        $this->assertStringContainsString('Auroracrown', $titleOnly->json('data.0.snippet'));

        $workspace = $this->makeWorkspace('multi-term');
        $storage->write(
            $workspace,
            'multi-term.md',
            "---\ntitle: Nebulaquartz\n---\n".str_repeat('filler ', 80).'Cometfrost appears after the excerpt boundary.',
        );

        $multiTerm = $this->getJson("/api/workspaces/{$workspace->id}/search?q=Nebulaquartz%20Cometfrost");
        $multiTerm->assertOk()->assertJsonPath('data.0.title', 'Nebulaquartz');

        $snippet = $multiTerm->json('data.0.snippet');
        $this->assertTrue(
            str_contains($snippet, 'Nebulaquartz') || str_contains($snippet, 'Cometfrost'),
            "Expected a snippet around one of the matched query terms, got [{$snippet}].",
        );
    }

    public function test_filtered_search_by_title_tags_and_date_range(): void
    {
        $workspace = $this->makeWorkspace('filtered');
        $storage = new VaultStorage;

        $note1 = $storage->write($workspace, 'project-a.md', "---\ntitle: Project Alpha\ntags: [project, active]\n---\nAlpha notes.\n");
        $note2 = $storage->write($workspace, 'project-b.md', "---\ntitle: Project Beta\ntags: [project, archived]\n---\nBeta notes.\n");
        $note3 = $storage->write($workspace, 'task-a.md', "---\ntitle: Task Alpha\ntags: [task]\n---\nTask notes.\n");

        // Filter by title
        $responseTitle = $this->getJson("/api/workspaces/{$workspace->id}/search?title=Alpha");
        $responseTitle->assertOk();
        $this->assertCount(2, $responseTitle->json('data'));

        // Filter by tag
        $responseTag = $this->getJson("/api/workspaces/{$workspace->id}/search?tags[]=project");
        $responseTag->assertOk();
        $this->assertCount(2, $responseTag->json('data'));

        // Filter by tag AND title
        $responseCombo = $this->getJson("/api/workspaces/{$workspace->id}/search?tags[]=project&title=Alpha");
        $responseCombo->assertOk();
        $this->assertCount(1, $responseCombo->json('data'));
        $this->assertEquals($note1->id, $responseCombo->json('data.0.id'));
    }

    public function test_search_finds_terms_the_fulltext_index_leaves_out(): void
    {
        $workspace = $this->makeWorkspace('short-terms');
        $storage = new VaultStorage;
        $storage->write($workspace, 'r2.md', "# Vault\nValidar no R2 antes de anunciar.\n");
        $storage->write($workspace, 'ia.md', "# Regras\nA IA grava somente no inbox.\n");
        $storage->write($workspace, 'versao.md', "# Entrega\nPublicada a v1.9 hoje.\n");
        $storage->write($workspace, 'outros.md', "# Dia social\nCR2032, v1.95 e v1x9 na farmacia.\n");

        foreach (['R2' => 'r2.md', 'IA' => 'ia.md', 'ia' => 'ia.md', 'v1.9' => 'versao.md', '(R2)?' => 'r2.md'] as $query => $path) {
            $this->assertSame([$path], $this->searchPaths($workspace, $query), $query);
        }

        // Mixed with indexed words, and function words alone retrieve nothing extra.
        $this->assertSame('r2.md', $this->searchPaths($workspace, 'validar o R2')[0]);
        $this->assertSame(['ia.md'], $this->searchPaths($workspace, 'o que a IA faz'));
        $this->assertSame([], $this->searchPaths($workspace, '100% _ \\'));
    }

    public function test_short_term_search_survives_a_large_note_and_respects_the_workspace(): void
    {
        $workspace = $this->makeWorkspace('large');
        $other = $this->makeWorkspace('large-other');
        $storage = new VaultStorage;
        $storage->write($workspace, 'grande.md', "# Grande\n".str_repeat('dia social com varias linhas de texto ', 25000)."\nFim com IA.\n");
        $storage->write($other, 'alheia.md', "# Alheia\nOutra IA.\n");

        $this->assertSame(['grande.md'], $this->searchPaths($workspace, 'IA'));
    }

    public function test_snippet_shows_the_passage_that_answers_a_long_question(): void
    {
        $workspace = $this->makeWorkspace('question');
        $storage = new VaultStorage;
        $storage->write(
            $workspace,
            'plano.md',
            "---\ntitle: Plano comercial\n---\n".'A cobrança aparece aqui. '.str_repeat('Texto de abertura sem relação com o assunto. ', 12).'Foi decidido: a cobrança será mensal, por empresa.',
        );

        foreach (['o que foi decidido sobre a cobrança', 'o que foi decidido sobre a cobranca'] as $question) {
            $response = $this->getJson("/api/workspaces/{$workspace->id}/search?q=".urlencode($question))->assertOk();
            $this->assertStringContainsString('cobrança será mensal', $response->json('data.0.snippet'));
            $this->assertNotNull($response->json('data.0.updated_at'));
        }
    }

    /**
     * @return list<string>
     */
    private function searchPaths(Workspace $workspace, string $query): array
    {
        return array_column($this->getJson("/api/workspaces/{$workspace->id}/search?q=".urlencode($query))->assertOk()->json('data'), 'path');
    }

    private function makeWorkspace(string $suffix): Workspace
    {
        $tenant = Tenant::query()->create([
            'slug' => "search-tenant-{$suffix}-".uniqid(),
            'name' => 'Search Tenant',
        ]);

        return Workspace::query()->create([
            'tenant_id' => $tenant->id,
            'slug' => "search-ws-{$suffix}-".uniqid(),
            'name' => 'Search Workspace',
            'vault_path' => $this->vaultRoot.'/'.$suffix,
        ]);
    }

    private function deleteTree(string $path): void
    {
        if (! is_dir($path) && ! is_file($path)) {
            return;
        }

        if (is_file($path)) {
            @unlink($path);

            return;
        }

        foreach (scandir($path) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $this->deleteTree($path.DIRECTORY_SEPARATOR.$item);
        }

        @rmdir($path);
    }
}
