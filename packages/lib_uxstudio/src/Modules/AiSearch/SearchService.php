<?php

namespace Ux1\UxStudio\Modules\AiSearch;

use Joomla\CMS\Access\Access;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Database\QueryInterface;

\defined('_JEXEC') or die;

/**
 * Keyword search directly over the Joomla articles (no own index, no AI call).
 *
 * Only what an anonymous visitor may read is searched: all conditions are part of the SQL (so hidden articles take no
 * place among the candidates), whoever is logged in. SQL LIKE sees the stored HTML, therefore every candidate is then
 * verified against its visible text: a word that only occurs in markup, a comment or a restricted block is no hit.
 */
final class SearchService
{
    public const MAX_ITEMS = 40;

    /** Candidates looked at, in ranking order, and how many are loaded at once. */
    private const MAX_CANDIDATES = 200;
    private const BATCH = 40;

    private const SUGGEST_TERMS = 3;
    private const SUGGEST_STEMS = 6;

    private const MAX_INTRO = 30000;
    private const MAX_FULL  = 60000;

    /**
     * @param ?string             $language language code to restrict to (multilingual site), null = all
     * @param array<int,string[]> $synonyms
     */
    public function __construct(private DatabaseInterface $db, private ?string $language = null, private array $synonyms = [])
    {
    }

    /**
     * @return array{items:array<int,array<string,mixed>>,more:bool,ids:int[]} best first; items are raw article rows with
     *         "text" (visible plain text), ids are the same articles for a later load()
     */
    public function search(string $q, int $limit = self::MAX_ITEMS): array
    {
        return $this->find($q, max(1, min(self::MAX_ITEMS, $limit)), QueryPlanner::MAX_TERMS, QueryPlanner::MAX_STEMS);
    }

    /** As you type: the first words only, so a long query stays cheap on every key stroke. */
    public function suggest(string $q, int $limit): array
    {
        return $this->find($q, max(1, min(12, $limit)), self::SUGGEST_TERMS, self::SUGGEST_STEMS);
    }

    /**
     * The articles of an earlier search (short cache). Visibility and text are checked again, so nothing that was hidden
     * in the meantime comes back.
     *
     * @param int[] $ids
     * @return array<int,array<string,mixed>>
     */
    public function load(string $q, array $ids, bool $suggest = false): array
    {
        $q     = PublicText::cleanQuery($q);
        $terms = $suggest ? QueryPlanner::terms($q, $this->synonyms, self::SUGGEST_TERMS, self::SUGGEST_STEMS) : QueryPlanner::terms($q, $this->synonyms);
        $items = [];
        $this->verify(array_slice(array_map('intval', $ids), 0, self::MAX_ITEMS), $q, $terms, self::MAX_ITEMS, $items);

        return $this->sort($items);
    }

    /**
     * Title matches first; article texts (expensive) are searched only when the titles did not give enough. Neither the
     * order of the candidates nor of the results depends on anything but the title, the visible text and the date.
     */
    private function find(string $q, int $limit, int $maxTerms, int $maxStems): array
    {
        $q = PublicText::cleanQuery($q);
        if (mb_strlen($q) < 2) {
            return ['items' => [], 'more' => false, 'ids' => []];
        }
        $terms = QueryPlanner::terms($q, $this->synonyms, $maxTerms, $maxStems);
        $items = [];
        $ids   = $this->candidates($q, $terms, true, self::MAX_CANDIDATES);
        $more  = $this->verify($ids, $q, $terms, $limit, $items);
        if (!$more && \count($ids) < self::MAX_CANDIDATES) {
            $more = $this->verify($this->candidates($q, $terms, false, self::MAX_CANDIDATES - \count($ids)), $q, $terms, $limit, $items);
        }
        $items = $this->sort($items);

        return ['items' => $items, 'more' => $more, 'ids' => array_map(static fn (array $i): int => (int) $i['id'], $items)];
    }

    /**
     * Adds the candidates whose title or visible text holds a term, up to $limit items.
     *
     * @return bool true when there is at least one more
     */
    private function verify(array $ids, string $q, array $terms, int $limit, array &$items): bool
    {
        $phrase = QueryPlanner::fold($q);
        // A small first batch: the dropdown needs only a few articles; the rest only when too many did not verify.
        $first  = min(self::BATCH, $limit + 6);
        $chunks = array_merge([\array_slice($ids, 0, $first)], array_chunk(\array_slice($ids, $first), self::BATCH));
        foreach (array_filter($chunks) as $chunk) {
            $rows = $this->rows($chunk);
            foreach ($chunk as $id) {
                $row = $rows[$id] ?? null;
                if ($row === null) {
                    continue;
                }
                $cut = mb_strlen((string) $row['introtext']) >= self::MAX_INTRO || mb_strlen((string) $row['fulltext']) >= self::MAX_FULL;
                $row['text'] = PublicText::clean($row['introtext'] . ' ' . $row['fulltext'], $cut);
                unset($row['introtext'], $row['fulltext']);
                $title = QueryPlanner::fold((string) $row['title']);
                $held  = QueryPlanner::matched($terms, $title . ' ' . QueryPlanner::fold($row['text']));
                if ($held === 0) {
                    continue;
                }
                if (\count($items) >= $limit) {
                    return true;
                }
                $row['rank'] = [str_contains($title, $phrase) ? 1 : 0, $held + QueryPlanner::matched($terms, $title) / 2, (string) $row['published'], (int) $row['id']];
                $items[]     = $row;
            }
        }

        return false;
    }

    private function sort(array $items): array
    {
        usort($items, static fn (array $a, array $b): int => $b['rank'] <=> $a['rank']);

        return $items;
    }

    /**
     * @param array<int,string[]> $terms
     * @param bool                $titles title matches, or matches of the texts only
     * @return int[]
     */
    private function candidates(string $q, array $terms, bool $titles, int $max): array
    {
        $db    = $this->db;
        $query = $db->createQuery();
        $like  = static fn (string $s): string => '%' . addcslashes($s, '\%_') . '%';
        // The general collation is accent insensitive too and compares long texts several times faster.
        $col   = static fn (string $name): string => 'a.' . $db->quoteName($name) . ' COLLATE utf8mb4_general_ci LIKE ';
        $binds = [];
        $title = [];
        $text  = [];
        $score = [];
        $n     = 0;
        foreach ($terms as $alts) {
            $own = [];
            foreach ($alts as $stem) {
                $p         = ':s' . $n++;
                $binds[$p] = $like($stem);
                $own[]     = 'a.title LIKE ' . $p;
                if (!$titles) {
                    $text[] = $col('introtext') . $p . ' OR ' . $col('fulltext') . $p;
                }
            }
            $title[] = implode(' OR ', $own);
            $score[] = '(' . implode(' OR ', $own) . ')';
        }
        $anyTitle = '(' . implode(' OR ', $title) . ')';
        if ($titles) {
            $binds[':phrase'] = $like($q);
            $query->where($anyTitle)->order('(a.title LIKE :phrase) DESC, (' . implode(' + ', $score) . ') DESC');
        } else {
            $query->where('NOT ' . $anyTitle)->where('(' . implode(' OR ', $text) . ')');
        }
        foreach ($binds as $name => &$value) {
            $query->bind($name, $value);
        }
        unset($value);

        $query->select('a.id')
            ->from($db->quoteName('#__content', 'a'))
            ->join('INNER', $db->quoteName('#__categories', 'c') . ' ON c.id = a.catid')
            ->order('COALESCE(a.publish_up, a.created) DESC, a.id DESC');
        $this->restrict($query);

        return array_map('intval', $db->setQuery($query, 0, $max)->loadColumn() ?: []);
    }

    /** @param int[] $ids @return array<int,array<string,mixed>> keyed by id */
    private function rows(array $ids): array
    {
        $db    = $this->db;
        $query = $db->createQuery()
            ->select($db->quoteName(['a.id', 'a.title', 'a.alias', 'a.catid', 'a.language', 'a.images']))
            ->select($db->quoteName('c.title', 'cat_title'))
            ->select('COALESCE(a.publish_up, a.created) AS ' . $db->quoteName('published'))
            // Bounded: one huge article must not exhaust the memory of a public request.
            ->select('SUBSTRING(a.introtext, 1, ' . self::MAX_INTRO . ') AS ' . $db->quoteName('introtext'))
            ->select('SUBSTRING(a.' . $db->quoteName('fulltext') . ', 1, ' . self::MAX_FULL . ') AS ' . $db->quoteName('fulltext'))
            ->from($db->quoteName('#__content', 'a'))
            ->join('INNER', $db->quoteName('#__categories', 'c') . ' ON c.id = a.catid')
            ->whereIn($db->quoteName('a.id'), $ids, ParameterType::INTEGER);
        $this->restrict($query);

        return $db->setQuery($query)->loadAssocList('id') ?: [];
    }

    /** "An anonymous visitor can read it": article, its category and every parent category. */
    private function restrict(QueryInterface $query): void
    {
        $db     = $this->db;
        $now    = Factory::getDate()->toSql();
        $levels = implode(',', array_map('intval', Access::getAuthorisedViewLevels(0)) ?: [1]);
        $com    = $db->quote('com_content');
        $query->bind(':now1', $now)->bind(':now2', $now);
        $query->where('a.state = 1')
            ->where("a.access IN ($levels)")
            ->where('(a.publish_up IS NULL OR a.publish_up <= :now1)')
            ->where('(a.publish_down IS NULL OR a.publish_down >= :now2)')
            ->where('c.published = 1')
            ->where("c.access IN ($levels)")
            ->where("c.extension = $com")
            ->where('NOT EXISTS (SELECT 1 FROM ' . $db->quoteName('#__categories', 'p') . " WHERE p.lft < c.lft AND p.rgt > c.rgt AND p.extension = $com"
                . " AND (p.published <> 1 OR p.access NOT IN ($levels)))");
        if ($this->language !== null) {
            $language = $this->language;
            $query->where("a.language IN ('*', :lang1)")->where("c.language IN ('*', :lang2)")->bind(':lang1', $language)->bind(':lang2', $language);
        }
    }
}
