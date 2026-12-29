<?php

namespace App\Domain\Search;

use App\Domain\Auth\AuthenticatedSubject;
use App\Domain\Auth\NoteAccess;
use App\Models\Note;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;

final class WorkspaceSearch
{
    private const RESULT_LIMIT = 50;

    private const SNIPPET_LENGTH = 240;

    /** Text kept before the first match of a snippet. */
    private const SNIPPET_LEAD = 80;

    private const MAX_POSITIONS_PER_TERM = 200;

    /** What an unindexed term is worth next to FULLTEXT scores: about one uncommon word. */
    private const UNINDEXED_BODY_SCORE = 3;

    private const UNINDEXED_TITLE_SCORE = 4;

    /**
     * @return list<array{id: int, path: string, title: string, snippet: string, relevance: float, updated_at: string|null}>
     */
    public function search(Workspace $workspace, SearchCriteria|string $criteria, ?AuthenticatedSubject $subject = null): array
    {
        if (is_string($criteria)) {
            $criteria = new SearchCriteria(query: $criteria);
        }

        $builder = Note::query()->where('notes.workspace_id', $workspace->id);
        if ($subject !== null) {
            $builder = app(NoteAccess::class)->scopeVisible($builder, $subject, $workspace->id);
        }

        if ($criteria->query !== null && $criteria->query !== '') {
            $this->matchQuery($builder, $criteria->query, SearchTerms::parse($criteria->query)->unindexed);
        } else {
            $builder->select(['notes.id', 'notes.path', 'notes.title', 'notes.search_content', 'notes.updated_at'])
                ->selectRaw('0.0 AS relevance')
                ->orderByDesc('notes.updated_at')
                ->orderBy('notes.id');
        }

        if ($criteria->title !== null && $criteria->title !== '') {
            $builder->where('notes.title', 'LIKE', '%'.$criteria->title.'%');
        }

        if (! empty($criteria->tags)) {
            foreach ($criteria->tags as $tag) {
                $cleanTag = ltrim($tag, '#');
                $builder->whereHas('tags', function ($q) use ($cleanTag) {
                    $q->where('name', $cleanTag);
                });
            }
        }

        if ($criteria->modifiedAfter !== null && $criteria->modifiedAfter !== '') {
            $builder->where('notes.updated_at', '>=', $criteria->modifiedAfter);
        }

        if ($criteria->modifiedBefore !== null && $criteria->modifiedBefore !== '') {
            $builder->where('notes.updated_at', '<=', $criteria->modifiedBefore);
        }

        $perPage = min(max(1, $criteria->perPage), self::RESULT_LIMIT);
        $terms = SearchTerms::parse($criteria->query ?? '')->snippet;
        $offset = (max(1, $criteria->page) - 1) * $perPage;

        return $builder
            ->offset($offset)
            ->limit($perPage)
            ->get()
            ->map(fn (Note $note): array => [
                'id' => $note->id,
                'path' => $note->path,
                'title' => $note->title,
                'snippet' => $this->snippet($note->title, $note->search_content ?? '', $terms),
                'relevance' => (float) ($note->relevance ?? 0.0),
                'updated_at' => $note->updated_at?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * FULLTEXT, plus a lookup in the text for the terms its index leaves out
     * (SearchTerms). LIKE discards most notes before the word-boundary REGEXP.
     *
     * @param Builder<Note> $builder
     * @param list<string> $unindexed
     */
    private function matchQuery(Builder $builder, string $query, array $unindexed): void
    {
        $match = 'MATCH(notes.title, notes.search_content) AGAINST (? IN NATURAL LANGUAGE MODE)';
        $where = [$match];
        $score = [$match];
        $whereBindings = [$query];
        $scoreBindings = [$query];

        foreach ($unindexed as $term) {
            $bindings = ['%'.addcslashes($term, '\\%_').'%', '(?<![\p{L}\p{N}_])'.preg_quote($term).'(?![\p{L}\p{N}_])'];
            $title = '(notes.title LIKE ? AND notes.title REGEXP ?)';
            $body = '(notes.search_content LIKE ? AND notes.search_content REGEXP ?)';
            $where[] = $title;
            $where[] = $body;
            $score[] = sprintf('CASE WHEN %s THEN %d WHEN %s THEN %d ELSE 0 END', $title, self::UNINDEXED_TITLE_SCORE, $body, self::UNINDEXED_BODY_SCORE);
            array_push($whereBindings, ...$bindings, ...$bindings);
            array_push($scoreBindings, ...$bindings, ...$bindings);
        }

        $builder->whereRaw('('.implode(' OR ', $where).')', $whereBindings)
            ->select(['notes.id', 'notes.path', 'notes.title', 'notes.search_content', 'notes.updated_at'])
            ->selectRaw('('.implode(' + ', $score).') AS relevance', $scoreBindings)
            ->orderByDesc('relevance')
            ->orderBy('notes.id');
    }

    /** The part of a text that best shows what the query asks for. */
    public function snippetFor(string $query, string $title, string $content): string
    {
        return $this->snippet($title, $content, SearchTerms::parse($query)->snippet);
    }

    /**
     * The passage holding the most query terms. The title is a separate field of
     * the result, so it is the snippet only when the body matches nothing.
     *
     * @param list<string> $terms
     */
    private function snippet(string $title, string $content, array $terms): string
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', $title));
        $content = trim((string) preg_replace('/\s+/u', ' ', $content));

        foreach ([$content, $title] as $text) {
            $position = $this->bestPosition($text, $terms);
            if ($position !== null) {
                return $this->excerpt($text, $position);
            }
        }

        return mb_strimwidth($content !== '' ? $content : $title, 0, self::SNIPPET_LENGTH, '…');
    }

    /**
     * Start of the first window with the most distinct terms, or null without a match.
     *
     * @param list<string> $terms
     */
    private function bestPosition(string $text, array $terms): ?int
    {
        $folded = SearchTerms::fold($text);
        $hits = [];
        foreach ($terms as $term) {
            foreach ($this->positions($folded, $term) as $position) {
                $hits[] = [$position, $term];
            }
        }
        sort($hits);

        $best = null;
        $bestCount = 0;
        $inWindow = [];
        $end = 0;
        foreach ($hits as [$start, $term]) {
            for (; $end < count($hits) && $hits[$end][0] < $start + self::SNIPPET_LENGTH - self::SNIPPET_LEAD - mb_strlen($hits[$end][1]); $end++) {
                $inWindow[$hits[$end][1]] = ($inWindow[$hits[$end][1]] ?? 0) + 1;
            }
            $count = count(array_filter($inWindow));
            if ($best === null || $count > $bestCount) {
                $best = $start;
                $bestCount = $count;
            }
            $inWindow[$term] = ($inWindow[$term] ?? 0) - 1;
        }

        return $best;
    }

    /**
     * Character positions of a term as a whole word, or inside longer words when
     * it never stands alone.
     *
     * @return list<int>
     */
    private function positions(string $folded, string $term): array
    {
        $quoted = preg_quote($term, '/');
        foreach (['(?<![\p{L}\p{N}_])'.$quoted.'(?![\p{L}\p{N}_])', $quoted] as $pattern) {
            if (! preg_match_all('/'.$pattern.'/u', $folded, $matches, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            $positions = [];
            $byte = 0;
            $character = 0;
            foreach (array_slice($matches[0], 0, self::MAX_POSITIONS_PER_TERM) as [, $offset]) {
                $character += mb_strlen(substr($folded, $byte, $offset - $byte));
                $byte = $offset;
                $positions[] = $character;
            }

            return $positions;
        }

        return [];
    }

    private function excerpt(string $value, int $position): string
    {
        $start = max(0, $position - self::SNIPPET_LEAD);
        $prefix = $start > 0 ? '…' : '';
        $length = self::SNIPPET_LENGTH - mb_strlen($prefix);
        $snippet = mb_strimwidth(mb_substr($value, $start), 0, $length, '…');

        return $prefix.$snippet;
    }
}
