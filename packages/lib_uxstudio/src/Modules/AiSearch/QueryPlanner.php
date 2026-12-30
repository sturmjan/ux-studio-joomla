<?php

namespace Ux1\UxStudio\Modules\AiSearch;

\defined('_JEXEC') or die;

/**
 * Turns a query into keywords (no stop words), each with the synonyms of the site's own vocabulary, as word stems.
 * Pure logic, port of the WordPress AiAssistant\QueryPlanner; tested in tests/e2e/ai-search-units.php.
 */
final class QueryPlanner
{
    public const MAX_TERMS = 6;
    public const MAX_STEMS = 16;

    /** Words that say nothing about the topic (compared without diacritics). */
    private const STOP = [
        'a', 'ale', 'aby', 'ani', 'ano', 'ne', 'co', 'coz', 'jak', 'jaka', 'jake', 'jaky', 'jaci', 'ktery', 'ktera', 'ktere', 'kde', 'kdy', 'kam', 'proc',
        'kolik', 'kolika', 'do', 'od', 'na', 'po', 'pro', 'pri', 'pod', 'nad', 'za', 'ze', 'se', 'si', 's', 'v', 've', 'z', 'k', 'ke', 'o', 'u', 'i',
        'je', 'jsou', 'jsem', 'jsme', 'jste', 'byl', 'byla', 'bylo', 'byt', 'bude', 'budou', 'neni', 'nejsou', 'ma', 'maji', 'mam', 'mate', 'muze', 'muzu',
        'mohu', 'to', 'ten', 'ta', 'te', 'tom', 'tomto', 'tato', 'tento', 'toto', 'tam', 'tady', 'zda', 'nebo', 'jestli', 'neco', 'nejaky', 'nejaka',
        'nejake', 'mi', 'me', 'prosim', 'ahoj', 'dobry', 'dekuji', 'rad', 'rada', 'chci', 'chtel', 'chtela', 'potrebuji', 'zajima', 'zjistit', 'vedet',
        'the', 'and', 'for', 'with', 'how', 'what', 'where', 'when', 'are', 'you', 'can',
    ];

    /** Accent-insensitive form (the database collation is too, the PHP side has to be as well). */
    public static function fold(string $text): string
    {
        return strtr(mb_strtolower($text), [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ą' => 'a', 'č' => 'c', 'ć' => 'c', 'ç' => 'c', 'ď' => 'd', 'é' => 'e', 'è' => 'e', 'ê' => 'e',
            'ě' => 'e', 'ë' => 'e', 'ę' => 'e', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ĺ' => 'l', 'ľ' => 'l', 'ń' => 'n', 'ň' => 'n', 'ñ' => 'n', 'ó' => 'o',
            'ô' => 'o', 'ö' => 'o', 'ő' => 'o', 'ŕ' => 'r', 'ř' => 'r', 'š' => 's', 'ś' => 's', 'ť' => 't', 'ú' => 'u', 'ů' => 'u', 'ü' => 'u', 'ű' => 'u',
            'ý' => 'y', 'ž' => 'z', 'ź' => 'z', 'ż' => 'z',
        ]);
    }

    /** @return string[] */
    private static function words(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Stop words and 1-2 letter words removed (numbers stay). When nothing is left, the words of 3+ letters stay.
     *
     * @return string[]
     */
    public static function keywords(string $query): array
    {
        $all  = self::words($query);
        $keep = array_filter($all, static fn (string $w): bool => ctype_digit($w) || (mb_strlen($w) >= 3 && !\in_array(self::fold($w), self::STOP, true)));
        if (!$keep) {
            $keep = array_filter($all, static fn (string $w): bool => mb_strlen($w) >= 3);
        }

        return array_values(array_unique($keep));
    }

    /** Declension tolerant, accent-insensitive stem. */
    public static function stem(string $word): string
    {
        $word = self::fold($word);
        $len  = mb_strlen($word);
        if (ctype_digit($word)) {
            return $word;
        }
        if ($len >= 6) {
            return mb_substr($word, 0, $len - 2);
        }

        return $len >= 4 ? mb_substr($word, 0, $len - 1) : $word;
    }

    /** One group of comma separated words per line. @return array<int,string[]> */
    public static function parseSynonyms(string $text): array
    {
        $groups = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $members = array_values(array_filter(array_map('trim', explode(',', $line)), static fn (string $m): bool => $m !== ''));
            if (\count($members) >= 2) {
                $groups[] = $members;
            }
        }

        return $groups;
    }

    private static function sameRoot(string $a, string $b): bool
    {
        [$short, $long] = mb_strlen($a) <= mb_strlen($b) ? [$a, $b] : [$b, $a];

        return mb_strlen($short) >= 3 && str_starts_with($long, $short);
    }

    /**
     * One entry per keyword (at most MAX_TERMS), each a list of alternative stems: its own and those of its synonyms
     * (MAX_STEMS in total, so the query stays bounded). Empty only for an empty query.
     *
     * @param array<int,string[]> $groups
     * @return array<int,string[]>
     */
    public static function terms(string $query, array $groups = [], int $maxTerms = self::MAX_TERMS, int $maxStems = self::MAX_STEMS): array
    {
        $terms = [];
        $left  = $maxStems;
        foreach (\array_slice(self::keywords($query), 0, $maxTerms) as $word) {
            $own  = self::stem($word);
            $alts = [$own];
            foreach ($groups as $members) {
                $stems = [];
                foreach ($members as $member) {
                    foreach (self::words($member) as $w) {
                        if (mb_strlen($w) >= 3) {
                            $stems[] = self::stem($w);
                        }
                    }
                }
                foreach ($stems as $stem) {
                    if (self::sameRoot($own, $stem)) {
                        $alts = array_merge($alts, $stems);
                        break;
                    }
                }
            }
            $alts = \array_slice(array_values(array_unique($alts)), 0, max(1, $left));
            $left -= \count($alts);
            $terms[] = $alts;
        }
        if (!$terms && trim($query) !== '') {
            $terms[] = [self::fold(trim($query))];
        }

        return $terms;
    }

    /** Number of terms the already folded text holds. @param array<int,string[]> $terms */
    public static function matched(array $terms, string $folded): int
    {
        $count = 0;
        foreach ($terms as $alts) {
            foreach ($alts as $stem) {
                if ($stem !== '' && str_contains($folded, $stem)) {
                    ++$count;
                    break;
                }
            }
        }

        return $count;
    }
}
