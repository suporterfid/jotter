<?php

namespace App\Domain\Semantic;

use App\Domain\Auth\AuthenticatedSubject;
use App\Domain\Auth\NoteAccess;
use App\Domain\Search\SearchCriteria;
use App\Domain\Search\WorkspaceSearch;
use App\Domain\Semantic\Contracts\EmbeddingProvider;
use App\Models\Note;
use App\Models\NoteEmbedding;
use App\Models\Workspace;

/**
 * Hybrid search over one workspace: the full-text ranking and the ranking by
 * meaning become one list, so a note found by its words and one found by its
 * meaning both show up. Limited to the notes the subject may see (NoteAccess;
 * the credential's workspace list was checked by the caller).
 *
 * Similarity is a dot product of normalised vectors computed in PHP (MySQL 8
 * has no vector index), read in batches so memory does not grow with the
 * vault. `max_chunks_scanned` bounds the time; when it leaves passages out,
 * `reason` says so, and those notes still take part through their words.
 *
 * Falls back to full text alone, and says so in `mode`, when semantic search
 * is off, the workspace has not opted in or has no index yet, or the
 * embedding call for the query fails.
 */
final class SemanticSearch
{
    public const MAX_LIMIT = 25;

    /** Notes taken from each ranking. */
    private const CANDIDATES = 50;

    /** Reciprocal rank fusion: the usual constant, so no single first place decides alone. */
    private const FUSION_K = 60;

    private const BATCH = 500;

    public function __construct(
        private readonly EmbeddingProvider $provider,
        private readonly NoteAccess $noteAccess,
        private readonly WorkspaceSearch $fullText,
    ) {}

    /**
     * @return array{mode: string, reason: string|null, results: list<array<string, mixed>>}
     */
    public function search(AuthenticatedSubject $subject, Workspace $workspace, string $query, int $limit = 10): array
    {
        $limit = max(1, min($limit, self::MAX_LIMIT));
        $query = trim($query);

        if (! SemanticIndexer::enabled()) {
            return $this->fallback($subject, $workspace, $query, $limit, 'Semantic search is not enabled on this server.');
        }
        if (! $workspace->semantic_search) {
            return $this->fallback($subject, $workspace, $query, $limit, 'Semantic search is not enabled for this workspace.');
        }
        // Newest rows first: a note is indexed again when it changes.
        $max = max(1, (int) config('jotter.semantic.max_chunks_scanned', 20000));
        $ids = NoteEmbedding::query()
            ->where('workspace_id', $workspace->id)
            ->where('model', $this->provider->model())
            ->whereIn('note_id', $this->noteAccess->scopeVisible(Note::query(), $subject, $workspace->id)->select('notes.id'))
            ->orderByDesc('id')
            ->limit($max + 1)
            ->pluck('id')
            ->all();
        if ($ids === []) {
            return $this->fallback($subject, $workspace, $query, $limit, 'The semantic index of this workspace is empty or still being built.');
        }

        try {
            $vectors = $this->provider->embed([$query], (int) config('jotter.semantic.query_timeout_seconds', 5));
        } catch (EmbeddingFailed $failure) {
            return $this->fallback($subject, $workspace, $query, $limit, $failure->getMessage());
        }

        $byMeaning = $this->rankByMeaning(array_slice($ids, 0, $max), VectorCodec::normalize($vectors[0] ?? []));
        $byText = [];
        foreach ($this->fullText->search($workspace, new SearchCriteria(query: $query, perPage: self::CANDIDATES), $subject) as $result) {
            $byText[$result['id']] = $result;
        }

        return [
            'mode' => 'hybrid',
            'reason' => count($ids) <= $max ? null : sprintf('Only the %d most recently indexed passages were compared by meaning; older notes were searched by their words only.', $max),
            'results' => $this->merge($query, $byText, $byMeaning, $limit),
        ];
    }

    /**
     * The best passage of each note, best note first.
     *
     * @param list<int> $ids embeddings to compare
     * @param list<float> $needle
     * @return array<int, int> embedding id by note id
     */
    private function rankByMeaning(array $ids, array $needle): array
    {
        $scores = [];
        $passages = [];
        foreach (array_chunk($ids, self::BATCH) as $batch) {
            foreach (NoteEmbedding::query()->whereIntegerInRaw('id', $batch)->toBase()->get(['id', 'note_id', 'vector']) as $row) {
                $score = VectorCodec::dot($needle, VectorCodec::unpack((string) $row->vector));
                if (! isset($scores[$row->note_id]) || $score > $scores[$row->note_id]) {
                    $scores[$row->note_id] = $score;
                    $passages[$row->note_id] = (int) $row->id;
                }
            }
        }
        arsort($scores);
        $best = array_slice($scores, 0, self::CANDIDATES, true);

        return array_replace($best, array_intersect_key($passages, $best));
    }

    /**
     * Reciprocal rank fusion. The two scores have no common scale, but the
     * positions do. `score` is 1.0 for a note that is first in both rankings.
     *
     * @param array<int, array<string, mixed>> $byText full-text results by note id
     * @param array<int, int> $byMeaning embedding id by note id
     * @return list<array<string, mixed>>
     */
    private function merge(string $query, array $byText, array $byMeaning, int $limit): array
    {
        $scores = [];
        foreach ([$byText, $byMeaning] as $ranking) {
            foreach (array_keys($ranking) as $position => $noteId) {
                $scores[$noteId] = ($scores[$noteId] ?? 0.0) + (self::FUSION_K + 1) / (self::FUSION_K + 1 + $position) / 2;
            }
        }
        arsort($scores);
        $scores = array_slice($scores, 0, $limit, true);

        $notes = Note::query()->whereIn('id', array_keys($scores))->get(['id', 'path', 'title', 'updated_at'])->keyBy('id');
        $chunks = NoteEmbedding::query()->whereIn('id', array_intersect_key($byMeaning, $scores))->pluck('chunk_text', 'note_id');
        $results = [];
        foreach ($scores as $noteId => $score) {
            $note = $notes->get($noteId);
            if ($note === null) {
                continue;
            }
            $results[] = [
                'id' => $note->id,
                'path' => $note->path,
                'title' => $note->title,
                'snippet' => $byText[$noteId]['snippet'] ?? $this->fullText->snippetFor($query, (string) $note->title, $this->passage((string) $note->title, (string) $chunks->get($noteId))),
                'score' => round($score, 4),
                'matched' => array_values(array_filter([isset($byText[$noteId]) ? 'text' : null, isset($byMeaning[$noteId]) ? 'meaning' : null])),
                'updated_at' => $note->updated_at?->toIso8601String(),
            ];
        }

        return $results;
    }

    /** The chunk without the title that Chunker puts before it. */
    private function passage(string $title, string $chunk): string
    {
        $prefix = trim($title)."\n\n";

        return str_starts_with($chunk, $prefix) ? substr($chunk, strlen($prefix)) : $chunk;
    }

    /**
     * @return array{mode: string, reason: string|null, results: list<array<string, mixed>>}
     */
    private function fallback(AuthenticatedSubject $subject, Workspace $workspace, string $query, int $limit, string $reason): array
    {
        $results = array_slice($this->fullText->search($workspace, $query, $subject), 0, $limit);

        return ['mode' => 'fulltext', 'reason' => $reason, 'results' => array_values($results)];
    }
}
