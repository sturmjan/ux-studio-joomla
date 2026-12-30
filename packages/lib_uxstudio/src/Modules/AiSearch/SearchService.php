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

    /**
     * @param ?string             $language language code to restrict to (multilingual site), null = all
     * @param array<int,string[]> $synonyms
     */
    public function __construct(private DatabaseInterface $db, private ?string $language = null, private array $synonyms = [])
    {
    }

    /**
     * @return array{items:array<int,array<string,mixed>>,more:bool} best first; items are raw article rows with "text" (visible plain text)
     */
    public function search(string $q, int $limit = self::MAX_ITEMS): array
    {
        $empty = ['items' => [], 'more' => false];
        $q     = PublicText::cleanQuery($q);
        if (mb_strlen($q) < 2) {
            return $empty;
        }
        $limit = max(1, min(self::MAX_ITEMS, $limit));
        $terms = QueryPlanner::terms($q, $this->synonyms);
        $ids   = $this->candidates($q, $terms);

        $phrase = QueryPlanner::fold($q);
        $items  = [];
        $more   = false;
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
                $row['text'] = PublicText::clean($row['introtext'] . ' ' . $row['fulltext']);
                unset($row['introtext'], $row['fulltext']);
                $title = QueryPlanner::fold((string) $row['title']);
                $held  = QueryPlanner::matched($terms, $title . ' ' . QueryPlanner::fold($row['text']));
                if ($held === 0) {
                    continue;
                }
                if (\count($items) >= $limit) {
                    $more = true;
                    break 2;
                }
                $row['rank'] = [str_contains($title, $phrase) ? 1 : 0, $held + QueryPlanner::matched($terms, $title) / 2];
                $items[]     = $row;
            }
        }
        usort($items, static fn (array $a, array $b): int => $b['rank'] <=> $a['rank']); // stable: ties keep the SQL order

        return ['items' => $items, 'more' => $more];
    }

    /** @param array<int,string[]> $terms @return int[] */
    private function candidates(string $q, array $terms): array
    {
        $db    = $this->db;
        $query = $db->createQuery();
        $like  = static fn (string $s): string => '%' . addcslashes($s, '\%_') . '%';
        $binds = [':phrase' => $like($q)];
        $any   = [];
        $score = [];
        $n     = 0;
        foreach ($terms as $alts) {
            $inTitle = [];
            $inText  = [];
            foreach ($alts as $stem) {
                $p         = ':s' . $n++;
                $binds[$p] = $like($stem);
                $inTitle[] = 'a.title LIKE ' . $p;
                $inText[]  = 'a.introtext LIKE ' . $p . ' OR a.' . $db->quoteName('fulltext') . ' LIKE ' . $p;
            }
            $title   = implode(' OR ', $inTitle);
            $all     = $title . ' OR ' . implode(' OR ', $inText);
            $any[]   = '(' . $all . ')';
            $score[] = 'IF(' . $title . ', 3, IF(' . $all . ', 2, 0))';
        }
        foreach ($binds as $name => &$value) {
            $query->bind($name, $value);
        }
        unset($value);

        $query->select('a.id')
            ->from($db->quoteName('#__content', 'a'))
            ->join('INNER', $db->quoteName('#__categories', 'c') . ' ON c.id = a.catid')
            ->where('(' . implode(' OR ', $any) . ')')
            ->order('(a.title LIKE :phrase) DESC, (' . implode(' + ', $score) . ') DESC, COALESCE(a.publish_up, a.created) DESC, a.id DESC');
        $this->restrict($query);

        return array_map('intval', $db->setQuery($query, 0, self::MAX_CANDIDATES)->loadColumn() ?: []);
    }

    /** @param int[] $ids @return array<int,array<string,mixed>> keyed by id */
    private function rows(array $ids): array
    {
        $db    = $this->db;
        $query = $db->createQuery()
            ->select($db->quoteName(['a.id', 'a.title', 'a.alias', 'a.catid', 'a.language', 'a.images']))
            ->select($db->quoteName('c.title', 'cat_title'))
            // Bounded: one huge article must not exhaust the memory of a public request.
            ->select('SUBSTRING(a.introtext, 1, 30000) AS ' . $db->quoteName('introtext'))
            ->select('SUBSTRING(a.' . $db->quoteName('fulltext') . ', 1, 60000) AS ' . $db->quoteName('fulltext'))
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
