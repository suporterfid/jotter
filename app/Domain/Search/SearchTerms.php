<?php

namespace App\Domain\Search;

/**
 * Splits a search query into the terms worth looking at.
 *
 * MySQL's FULLTEXT index skips words shorter than three characters and splits
 * on punctuation, so "R2", "IA" and "v1.9" never match there: `unindexed` lists
 * those terms for WorkspaceSearch to look up in the text itself. `snippet`
 * lists the terms that say what the query is about, without the function words
 * of a question ("o que foi decidido sobre…").
 */
final class SearchTerms
{
    /** Each unindexed term reads the text of every note in scope, so a query gets a few. */
    public const MAX_UNINDEXED = 5;

    private const MAX_SNIPPET = 12;

    /** innodb_ft_min_token_size, fixed at its default on shared hosting. */
    private const MIN_INDEXED_LENGTH = 3;

    /** Portuguese and English function words, already folded. */
    private const STOPWORDS = 'a o e as os um uma uns umas de da do das dos em no na nos nas ao aos se ou eu tu ele ela eles elas nos me te lhe ja so ha la que foi foram ser sao era para por pra pelo pela pelos pelas com sem sobre como qual quais quando onde quem porque isso este esta esse essa mais mas nao sim ter tem '
        .'the an and or of in on at to is it its by be we he she if my up us i was were are for from with without about what which when where who why how did do does has have this that these those not you your our';

    private const FOLD = [
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'ç' => 'c',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
        'ñ' => 'n', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y',
    ];

    /**
     * @param list<string> $unindexed as typed
     * @param list<string> $snippet folded
     */
    private function __construct(
        public readonly array $unindexed,
        public readonly array $snippet,
    ) {}

    public static function parse(string $query): self
    {
        $words = [];
        foreach (preg_split('/\s+/u', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $word = (string) preg_replace('/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', $word);
            if ($word !== '') {
                $words[self::fold($word)] ??= $word;
            }
        }

        // "OS" or "SE" is an acronym inside a normal sentence, not in an all-caps query.
        $capsMeanAcronym = preg_match('/\p{Ll}/u', $query) === 1;
        $stopwords = array_flip(explode(' ', self::STOPWORDS));
        $unindexed = [];
        $snippet = [];
        foreach ($words as $folded => $word) {
            $folded = (string) $folded;
            $length = mb_strlen($word);
            $acronym = $capsMeanAcronym && $length > 1 && preg_match('/^\p{Lu}+$/u', $word) === 1;
            if (count($words) > 1 && ($length === 1 || (isset($stopwords[$folded]) && ! $acronym))) {
                continue;
            }
            $snippet[] = $folded;
            if (self::isUnindexed($word)) {
                $unindexed[] = $word;
            }
        }

        return new self(
            array_slice($unindexed, 0, self::MAX_UNINDEXED),
            array_slice($snippet !== [] ? $snippet : array_map('strval', array_keys($words)), 0, self::MAX_SNIPPET),
        );
    }

    /**
     * Lower case without accents. Every replacement is one character for one
     * character, so positions in the folded text are positions in the original.
     */
    public static function fold(string $value): string
    {
        return strtr(mb_strtolower($value), self::FOLD);
    }

    /** True when no part of the word is long enough for the FULLTEXT index. */
    private static function isUnindexed(string $word): bool
    {
        foreach (preg_split('/[^\p{L}\p{N}_]+/u', $word) ?: [] as $part) {
            if (mb_strlen($part) >= self::MIN_INDEXED_LENGTH) {
                return false;
            }
        }

        return true;
    }
}
