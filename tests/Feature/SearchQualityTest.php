<?php

namespace Tests\Feature;

use App\Domain\Search\SearchCriteria;
use App\Domain\Search\WorkspaceSearch;
use App\Domain\Vault\VaultStorage;
use App\Models\Tenant;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Measures the full-text search on a fixed set of fictional Portuguese notes
 * and questions (tests/Fixtures/search-eval), so a ranking change shows its
 * effect. The minimums are what the search reaches today: raise them when it
 * improves, and never lower one without saying why in the pull request.
 *
 * The full table goes to storage/logs/search-quality.txt on every run.
 */
final class SearchQualityTest extends TestCase
{
    // InnoDB full-text rows are only visible after commit, so no RefreshDatabase.
    use DatabaseMigrations;

    private const TOP = 5;

    /** Questions whose note is the first result. */
    private const MIN_FIRST = 21;

    /** Questions whose note is among the first five results. */
    private const MIN_TOP = 26;

    /** Questions found in the first five whose snippet shows the answer. */
    private const MIN_ANSWER = 26;

    private string $vaultRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->vaultRoot = sys_get_temp_dir().'/jotter-search-quality-'.uniqid('', true);
        File::makeDirectory($this->vaultRoot, 0755, true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->vaultRoot);
        parent::tearDown();
    }

    public function test_portuguese_questions_find_the_expected_notes(): void
    {
        $workspace = $this->workspaceWithFixtureNotes();
        $questions = json_decode(File::get(base_path('tests/Fixtures/search-eval/questions.json')), true, 512, JSON_THROW_ON_ERROR);

        $first = $top = $answers = 0;
        $lines = [];
        foreach ($questions as ['kind' => $kind, 'question' => $question, 'notes' => $expected, 'answer' => $answer]) {
            $results = app(WorkspaceSearch::class)->search($workspace, new SearchCriteria(query: $question, perPage: 20));
            $rank = null;
            foreach ($results as $index => $result) {
                if (in_array($result['path'], $expected, true)) {
                    $rank = $index + 1;
                    break;
                }
            }

            $inTop = $rank !== null && $rank <= self::TOP;
            $answered = $inTop && str_contains($results[$rank - 1]['snippet'], $answer);
            $first += (int) ($rank === 1);
            $top += (int) $inTop;
            $answers += (int) $answered;
            $lines[] = sprintf('%-4s %-7s [%s] %s', $rank ?? '-', $answered ? 'answer' : '', $kind, $question);
        }

        $report = sprintf("first: %d, top %d: %d, answer in snippet: %d, of %d questions\n\nrank\n", $first, self::TOP, $top, $answers, count($questions))
            .implode("\n", $lines)."\n";
        File::put(storage_path('logs/search-quality.txt'), $report);

        $this->assertGreaterThanOrEqual(self::MIN_FIRST, $first, $report);
        $this->assertGreaterThanOrEqual(self::MIN_TOP, $top, $report);
        $this->assertGreaterThanOrEqual(self::MIN_ANSWER, $answers, $report);
    }

    private function workspaceWithFixtureNotes(): Workspace
    {
        $tenant = Tenant::create(['slug' => 'quality', 'name' => 'Quality']);
        $workspace = Workspace::create(['tenant_id' => $tenant->id, 'slug' => 'quality', 'name' => 'Quality', 'vault_path' => $this->vaultRoot]);

        $root = base_path('tests/Fixtures/search-eval/notes');
        foreach (File::allFiles($root) as $file) {
            app(VaultStorage::class)->write($workspace, str_replace('\\', '/', $file->getRelativePathname()), $file->getContents());
        }

        return $workspace;
    }
}
