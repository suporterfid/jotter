<?php

namespace Tests\Feature;

use App\Domain\Auth\AuthenticatedSubject;
use App\Domain\Search\SearchCriteria;
use App\Domain\Search\WorkspaceSearch;
use App\Domain\Semantic\Contracts\EmbeddingProvider;
use App\Domain\Semantic\EmbeddingFailed;
use App\Domain\Semantic\OpenAiCompatibleEmbeddings;
use App\Domain\Semantic\SemanticIndexer;
use App\Domain\Semantic\SemanticSearch;
use App\Domain\Vault\VaultStorage;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Measures the full-text and the hybrid search on a fixed set of fictional Portuguese notes
 * and questions (tests/Fixtures/search-eval), so a ranking change shows its
 * effect. The minimums are what the search reaches today: raise them when it
 * improves, and never lower one without saying why in the pull request.
 *
 * The full tables go to storage/logs/search-quality.txt and
 * search-quality-hybrid.txt on every run.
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

    /** The same three for the hybrid search, with the recorded vectors. */
    private const MIN_HYBRID_FIRST = 24;

    private const MIN_HYBRID_TOP = 29;

    private const MIN_HYBRID_ANSWER = 29;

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

        [$first, $top, $answers, $report] = $this->measure('search-quality.txt', static fn (string $question): array => app(WorkspaceSearch::class)
            ->search($workspace, new SearchCriteria(query: $question, perPage: 20)));

        $this->assertGreaterThanOrEqual(self::MIN_FIRST, $first, $report);
        $this->assertGreaterThanOrEqual(self::MIN_TOP, $top, $report);
        $this->assertGreaterThanOrEqual(self::MIN_ANSWER, $answers, $report);
    }

    public function test_hybrid_search_finds_what_the_words_alone_miss(): void
    {
        $vectors = new RecordedEmbeddings(base_path('tests/Fixtures/search-eval/embeddings.json'));
        $this->app->instance(EmbeddingProvider::class, $vectors);
        config(['jotter.semantic.enabled' => true]);

        $workspace = $this->workspaceWithFixtureNotes();
        $workspace->forceFill(['semantic_search' => true])->save();
        $stats = app(SemanticIndexer::class)->run(1000);
        $this->assertNull($stats['error']);
        $subject = $this->admin();

        [$first, $top, $answers, $report] = $this->measure('search-quality-hybrid.txt', function (string $question) use ($workspace, $subject): array {
            $response = app(SemanticSearch::class)->search($subject, $workspace, $question, 20);
            $this->assertSame('hybrid', $response['mode'], (string) $response['reason']);

            return $response['results'];
        });
        $vectors->save();

        $this->assertGreaterThanOrEqual(self::MIN_HYBRID_FIRST, $first, $report);
        $this->assertGreaterThanOrEqual(self::MIN_HYBRID_TOP, $top, $report);
        $this->assertGreaterThanOrEqual(self::MIN_HYBRID_ANSWER, $answers, $report);
    }

    /**
     * @param callable(string): list<array<string, mixed>> $search
     * @return array{0: int, 1: int, 2: int, 3: string} first, top, answers, report
     */
    private function measure(string $file, callable $search): array
    {
        $questions = json_decode(File::get(base_path('tests/Fixtures/search-eval/questions.json')), true, 512, JSON_THROW_ON_ERROR);

        $first = $top = $answers = 0;
        $lines = [];
        foreach ($questions as ['kind' => $kind, 'question' => $question, 'notes' => $expected, 'answer' => $answer]) {
            $results = $search($question);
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
        File::put(storage_path('logs/'.$file), $report);

        return [$first, $top, $answers, $report];
    }

    private function admin(): AuthenticatedSubject
    {
        $user = User::factory()->create(['is_admin' => true]);

        return new AuthenticatedSubject((string) $user->id, (string) $user->email, (string) $user->name, isAdmin: true, user: $user);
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

/**
 * Vectors of a real multilingual model for the fixture texts, so the hybrid
 * search is measured without a provider. They are looked up by text: after a
 * change to the notes, the questions or the Chunker, record them again (see
 * tests/Fixtures/search-eval/README.md).
 */
final class RecordedEmbeddings implements EmbeddingProvider
{
    /** @var array<string, string> base64 of one signed byte per dimension, by text hash */
    private array $vectors = [];

    private readonly bool $recording;

    public function __construct(private readonly string $file)
    {
        $url = (string) getenv('SEARCH_EVAL_EMBEDDINGS_URL');
        $this->recording = $url !== '';
        if ($this->recording) {
            config(['jotter.semantic.base_url' => $url, 'jotter.semantic.model' => (string) getenv('SEARCH_EVAL_EMBEDDINGS_MODEL'), 'jotter.semantic.api_key' => '', 'jotter.semantic.dimensions' => 0]);
        } else {
            $this->vectors = json_decode(File::get($file), true, 512, JSON_THROW_ON_ERROR)['vectors'];
        }
    }

    public function embed(array $inputs, int $timeoutSeconds): array
    {
        if ($this->recording) {
            foreach ((new OpenAiCompatibleEmbeddings)->embed($inputs, 60) as $index => $vector) {
                $scale = 127 / max(array_map('abs', $vector));
                $this->vectors[sha1($inputs[$index])] = base64_encode(pack('c*', ...array_map(static fn (float $value): int => (int) round($value * $scale), $vector)));
            }
        }

        return array_map(function (string $input): array {
            $vector = $this->vectors[sha1($input)] ?? throw new EmbeddingFailed('No recorded vector for: '.mb_substr($input, 0, 60).'. Record them again: tests/Fixtures/search-eval/README.md.');

            return array_map('floatval', array_values((array) unpack('c*', (string) base64_decode($vector, true))));
        }, $inputs);
    }

    public function model(): string
    {
        return 'recorded';
    }

    public function save(): void
    {
        if ($this->recording) {
            ksort($this->vectors);
            File::put($this->file, json_encode(['model' => (string) getenv('SEARCH_EVAL_EMBEDDINGS_MODEL'), 'vectors' => $this->vectors], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."
");
        }
    }
}
