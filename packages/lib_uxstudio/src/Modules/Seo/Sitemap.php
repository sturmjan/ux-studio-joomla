<?php

namespace Ux1\UxStudio\Modules\Seo;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Multilanguage;
use Joomla\CMS\Uri\Uri;
use Joomla\Component\Content\Site\Helper\RouteHelper;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Registry\Registry;

\defined('_JEXEC') or die;

/**
 * XML sitemaps of articles, categories and menu items with images and hreflang from language associations. A chunk is a
 * fixed range of ids ((n-1)*per_page, n*per_page], so paging is keyset and a change drops only its own file. Files are
 * cached below administrator/cache.
 */
final class Sitemap
{
    public const TYPES = ['article', 'category', 'menu'];

    private const TTL = 43200;

    private const TABLES = ['article' => '#__content', 'category' => '#__categories', 'menu' => '#__menu'];

    public function __construct(private Config $config, private DatabaseInterface $db)
    {
    }

    public static function dir(): string
    {
        return JPATH_ADMINISTRATOR . '/cache/uxs-sitemap';
    }

    /** Address of a sitemap file; without URL rewriting it goes through index.php, which works on every server. */
    public static function address(string $name): string
    {
        return Factory::getApplication()->get('sef_rewrite') ? Uri::root() . $name : Uri::root() . 'index.php?uxs_sitemap=' . rawurlencode($name);
    }

    public static function isName(string $name): bool
    {
        return (bool) preg_match('/^(sitemap_index|(article|category|menu)-sitemap[1-9]\d{0,6})\.xml$/', $name);
    }

    public function perPage(): int
    {
        return max(10, min(5000, (int) $this->config->get('sitemap_per_page', 1000)));
    }

    /** XML of one file, null when it does not exist. */
    public function get(string $name): ?string
    {
        if (!self::isName($name)) {
            return null;
        }
        // The host is part of the key: cached addresses must never come from another host name.
        $key  = substr(sha1(Uri::root() . '|' . $this->perPage() . '|' . json_encode([$this->config->get('sitemap_images'), $this->config->get('sitemap_exclude_categories'), $this->config->get('sitemap_exclude_ids'), $this->config->get('noindex_empty_categories'), $this->config->get('sitemap_menu'), Factory::getApplication()->get('sef_rewrite'), Factory::getApplication()->get('sef')])), 0, 16);
        $dir  = self::dir() . '/' . $key;
        $file = $dir . '/' . $name;
        if (is_file($file) && filemtime($file) > time() - self::TTL) {
            return (string) file_get_contents($file);
        }
        $xml = $this->build($name);
        if ($xml !== null && (is_dir($dir) || (\count(glob(self::dir() . '/*', GLOB_ONLYDIR) ?: []) < 8 && @mkdir($dir, 0755, true)))) {
            $tmp = $dir . '/.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($tmp, $xml) !== false && !@rename($tmp, $file)) {
                @unlink($tmp);
            }
        }

        return $xml;
    }

    /** Drops the files a change of one object can touch; without arguments everything. */
    public function invalidate(string $type = '', int $id = 0): void
    {
        foreach (glob(self::dir() . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $files = $type === '' ? (glob($dir . '/*.xml') ?: []) : [
                $dir . '/sitemap_index.xml',
                $dir . '/' . $type . '-sitemap' . (int) ceil(max(1, $id) / $this->perPage()) . '.xml',
            ];
            foreach ($files as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }
    }

    /** Drops all files of one object type. */
    public function invalidateType(string $type): void
    {
        foreach (array_merge(glob(self::dir() . '/*/' . $type . '-sitemap*.xml') ?: [], glob(self::dir() . '/*/sitemap_index.xml') ?: []) as $file) {
            @unlink($file);
        }
    }

    private function build(string $name): ?string
    {
        if ($name === 'sitemap_index.xml') {
            $out = '';
            foreach (self::TYPES as $type) {
                if (!$this->enabled($type)) {
                    continue;
                }
                foreach ($this->chunks($type) as $chunk => $modified) {
                    $out .= "<sitemap><loc>" . self::x(self::address($type . '-sitemap' . $chunk . '.xml')) . '</loc>'
                        . ($modified ? '<lastmod>' . self::date($modified) . '</lastmod>' : '') . "</sitemap>\n";
                }
            }

            return '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n" . $out . '</sitemapindex>';
        }
        preg_match('/^(article|category|menu)-sitemap(\d+)\.xml$/', $name, $m);
        $entries = $this->enabled($m[1]) ? $this->entries($m[1], (int) $m[2]) : [];

        return $entries ? self::urlset($entries) : null;
    }

    private function enabled(string $type): bool
    {
        return $type !== 'menu' || $this->config->on('sitemap_menu', true);
    }

    /** @return array<int,string> chunk number => newest modification */
    private function chunks(string $type): array
    {
        $db   = $this->db;
        $per  = $this->perPage();
        $col  = ['article' => 'modified', 'category' => 'modified_time', 'menu' => 'id'][$type];
        $q    = $db->createQuery()
            ->select('FLOOR((' . $db->quoteName('a.id') . ' - 1) / ' . $per . ') + 1 AS ' . $db->quoteName('chunk'))
            ->select('MAX(' . $db->quoteName('a.' . $col) . ') AS ' . $db->quoteName('modified'))
            ->from($db->quoteName(self::TABLES[$type], 'a'))->group($db->quoteName('chunk'))->order($db->quoteName('chunk'));
        $this->filter($q, $type);
        $out = [];
        foreach ($db->setQuery($q)->loadObjectList() as $row) {
            $out[(int) $row->chunk] = $type === 'menu' ? '' : (string) $row->modified;
        }

        return $out;
    }

    /** Public objects only. */
    private function filter(object $q, string $type): void
    {
        $db     = $this->db;
        $levels = \Joomla\CMS\Access\Access::getAuthorisedViewLevels(0);
        $q->whereIn($db->quoteName('a.access'), $levels);
        if ($type === 'article') {
            $now = gmdate('Y-m-d H:i:s');
            $q->join('INNER', $db->quoteName('#__categories', 'c'), $db->quoteName('c.id') . ' = ' . $db->quoteName('a.catid'))
                ->where($db->quoteName('a.state') . ' = 1')->where($db->quoteName('c.published') . ' = 1')
                ->where($db->quoteName('c.access') . ' IN (' . implode(',', array_map('intval', $levels)) . ')')
                ->where('(' . $db->quoteName('a.publish_up') . ' IS NULL OR ' . $db->quoteName('a.publish_up') . ' <= :up)')
                ->where('(' . $db->quoteName('a.publish_down') . ' IS NULL OR ' . $db->quoteName('a.publish_down') . ' > :down)')
                ->where('NOT EXISTS (SELECT 1 FROM ' . $db->quoteName('#__categories', 'p') . ' WHERE ' . $db->quoteName('p.lft') . ' < ' . $db->quoteName('c.lft')
                    . ' AND ' . $db->quoteName('p.rgt') . ' > ' . $db->quoteName('c.rgt') . ' AND ' . $db->quoteName('p.level') . ' > 0 AND ' . $db->quoteName('p.published') . ' <> 1)')
                ->bind(':up', $now)->bind(':down', $now);
        } elseif ($type === 'category') {
            $q->where($db->quoteName('a.extension') . " = 'com_content'")->where($db->quoteName('a.published') . ' = 1');
            if ($this->config->on('noindex_empty_categories', true)) {
                // Same rule as the head: a category with neither an article nor a subcategory is noindex, unless it asks for index.
                $q->where('(' . $db->quoteName('a.rgt') . ' - ' . $db->quoteName('a.lft') . ' > 1 OR EXISTS (SELECT 1 FROM ' . $db->quoteName('#__content', 'x')
                    . ' WHERE ' . $db->quoteName('x.catid') . ' = ' . $db->quoteName('a.id') . ' AND ' . $db->quoteName('x.state') . ' = 1) OR ' . $db->quoteName('a.metadata') . ' LIKE ' . $db->quote('%"robots":"index%') . ')');
            }
        } else {
            $q->where($db->quoteName('a.client_id') . ' = 0')->where($db->quoteName('a.published') . ' = 1')->where($db->quoteName('a.type') . " = 'component'")
                // Articles and categories have their own files; account, search and similar pages are not for search engines.
                ->where($db->quoteName('a.link') . " NOT LIKE '%option=com_users%'")
                ->where($db->quoteName('a.link') . " NOT LIKE '%option=com_finder%'")
                ->where($db->quoteName('a.link') . " NOT LIKE '%option=com_search%'")
                ->where($db->quoteName('a.link') . " NOT LIKE '%view=form%'")
                ->where('(' . $db->quoteName('a.home') . ' = 1 OR (' . $db->quoteName('a.link') . " NOT LIKE '%option=com_content&view=article&%' AND " . $db->quoteName('a.link') . " NOT LIKE '%option=com_content&view=category&%'))");
        }
    }

    /** @return array<int,array{loc:string,lastmod:string,images:string[],alternates:array<string,string>}> */
    private function entries(string $type, int $chunk): array
    {
        $db   = $this->db;
        $per  = $this->perPage();
        $from = ($chunk - 1) * $per;
        $to   = $chunk * $per;
        $cols = [
            'article'  => ['a.id', 'a.alias', 'a.catid', 'a.language', 'a.modified', 'a.publish_up', 'a.metadata', 'a.images', 'a.introtext', 'a.fulltext'],
            'category' => ['a.id', 'a.language', 'a.modified_time', 'a.metadata', 'a.params'],
            'menu'     => ['a.id', 'a.language', 'a.params', 'a.home'],
        ][$type];
        $q = $db->createQuery()->select($db->quoteName($cols))->select($db->quoteName('m.data', 'seo'))
            ->from($db->quoteName(self::TABLES[$type], 'a'))
            ->join('LEFT', $db->quoteName(MetaStore::TABLE, 'm'), $db->quoteName('m.object_type') . ' = ' . $db->quote($type) . ' AND ' . $db->quoteName('m.object_id') . ' = ' . $db->quoteName('a.id'))
            ->where($db->quoteName('a.id') . ' > :from')->where($db->quoteName('a.id') . ' <= :to')
            ->bind(':from', $from, ParameterType::INTEGER)->bind(':to', $to, ParameterType::INTEGER)
            ->order($db->quoteName('a.id'));
        $this->filter($q, $type);

        $excludedIds  = self::ids((string) $this->config->get('sitemap_exclude_ids'));
        $excludedCats = self::ids((string) $this->config->get('sitemap_exclude_categories'));
        $rows         = [];
        foreach ($db->setQuery($q)->loadObjectList() as $row) {
            $seo    = MetaStore::decode($row->seo);
            $native = $type === 'menu' ? (new Registry($row->params))->get('robots', '') : (new Registry($row->metadata))->get('robots', '');
            $robots = array_merge(Clean::robots($seo['robots'] ?? []), Clean::nativeRobots($native));
            if (($robots['index'] ?? true) === false || Clean::url($seo['canonical'] ?? '') !== ''
                || ($type === 'article' && (\in_array((int) $row->id, $excludedIds, true) || \in_array((int) $row->catid, $excludedCats, true)))
                || ($type === 'category' && \in_array((int) $row->id, $excludedCats, true))
                // On a multilingual site the root only redirects to the home page of a language.
                || ($type === 'menu' && $row->home && $row->language === '*' && Multilanguage::isEnabled())) {
                continue;
            }
            $rows[(int) $row->id] = $row;
        }
        if (!$rows) {
            return [];
        }
        $alternates = $this->alternates($type, array_keys($rows));
        $hidden     = $type === 'menu' ? [] : $this->hiddenByMenu($type);
        $out        = [];
        foreach ($rows as $id => $row) {
            $loc = $this->location($type, $row);
            // Menu rows carry no metadata column (and nothing hides them by menu).
            $native = $type === 'menu' ? null : (Clean::nativeRobots((new Registry($row->metadata))->get('robots', ''))['index'] ?? null);
            if ($loc === '' || (isset($hidden[$loc]) && $native !== true)) {
                continue;
            }
            $images = [];
            if ($type === 'article' && $this->config->on('sitemap_images', true)) {
                $fields = new Registry($row->images);
                preg_match_all('/<img\b[^>]*?\ssrc=["\']([^"\']+)["\']/i', $row->introtext . $row->fulltext, $found);
                $values = array_merge(
                    [(string) $fields->get('image_intro', ''), (string) $fields->get('image_fulltext', '')],
                    array_map(static fn (string $src): string => Images::first('<img src="' . $src . '">'), $found[1])
                );
                $images = \array_slice(array_values(array_unique(array_filter(array_map([Images::class, 'url'], $values)))), 0, 100);
            }
            $out[] = [
                'loc'        => $loc,
                'lastmod'    => (string) match ($type) {
                    'article'  => $row->modified ?: $row->publish_up,
                    'category' => $row->modified_time,
                    default    => '',
                },
                'images'     => $images,
                'alternates' => $alternates[$id] ?? [],
            ];
        }

        return $out;
    }

    /**
     * Addresses of articles or categories whose own menu item says noindex or points its canonical elsewhere: the head
     * of those pages follows the menu item.
     *
     * @return array<string,true>
     */
    private function hiddenByMenu(string $type): array
    {
        $db   = $this->db;
        $like = '%option=com_content&view=' . $type . '&%';
        $q    = $db->createQuery()->select($db->quoteName(['a.id', 'a.language', 'a.params', 'm.data']))->from($db->quoteName('#__menu', 'a'))
            ->join('LEFT', $db->quoteName(MetaStore::TABLE, 'm'), $db->quoteName('m.object_type') . " = 'menu' AND " . $db->quoteName('m.object_id') . ' = ' . $db->quoteName('a.id'))
            ->where($db->quoteName('a.client_id') . ' = 0')->where($db->quoteName('a.published') . ' = 1')
            ->where($db->quoteName('a.link') . ' LIKE :link')->bind(':link', $like);
        $out = [];
        foreach ($db->setQuery($q)->loadObjectList() as $row) {
            $seo    = MetaStore::decode($row->data);
            $robots = array_merge(Clean::robots($seo['robots'] ?? []), Clean::nativeRobots((new Registry($row->params))->get('robots', '')));
            if (($robots['index'] ?? true) === false || Clean::url($seo['canonical'] ?? '') !== '') {
                $out[Urls::route('index.php?Itemid=' . (int) $row->id . ($row->language !== '*' ? '&lang=' . $row->language : ''))] = true;
            }
        }

        return $out;
    }

    private function location(string $type, object $row): string
    {
        if ($type === 'article') {
            return Urls::route(RouteHelper::getArticleRoute($row->id . ':' . $row->alias, (int) $row->catid, $row->language));
        }
        if ($type === 'category') {
            return Urls::route(RouteHelper::getCategoryRoute((int) $row->id, $row->language));
        }
        $lang = $row->language !== '*' ? '&lang=' . $row->language : '';

        return $row->home && $lang === '' ? Uri::root() : Urls::route('index.php?Itemid=' . (int) $row->id . $lang);
    }

    /**
     * hreflang of associated objects (only public ones), each entry listing all languages including its own.
     *
     * @param int[] $ids
     * @return array<int,array<string,string>>
     */
    private function alternates(string $type, array $ids): array
    {
        $db      = $this->db;
        $context = ['article' => 'com_content.item', 'category' => 'com_categories.item', 'menu' => 'com_menus.item'][$type];
        $cols    = [
            'article'  => ['a.id', 'a.alias', 'a.catid', 'a.language'],
            'category' => ['a.id', 'a.language'],
            'menu'     => ['a.id', 'a.language', 'a.home'],
        ][$type];
        $q = $db->createQuery()->select($db->quoteName('s.id', 'source'))->select($db->quoteName($cols))
            ->from($db->quoteName('#__associations', 's'))
            ->join('INNER', $db->quoteName('#__associations', 'o'), $db->quoteName('o.key') . ' = ' . $db->quoteName('s.key') . ' AND ' . $db->quoteName('o.context') . ' = ' . $db->quoteName('s.context'))
            ->join('INNER', $db->quoteName(self::TABLES[$type], 'a'), $db->quoteName('a.id') . ' = ' . $db->quoteName('o.id'))
            ->where($db->quoteName('s.context') . ' = :context')
            ->where($db->quoteName('s.id') . ' IN (' . implode(',', array_map('intval', $ids)) . ')')
            ->bind(':context', $context);
        $this->filter($q, $type);
        $out = [];
        foreach ($db->setQuery($q)->loadObjectList() as $row) {
            if ($row->language !== '*') {
                $out[(int) $row->source][$row->language] = $this->location($type, $row);
            }
        }

        return array_filter($out, static fn (array $set): bool => \count($set) > 1);
    }

    /** @return int[] */
    private static function ids(string $value): array
    {
        return array_values(array_filter(array_map('intval', preg_split('/[\s,;]+/', $value) ?: [])));
    }

    private static function x(string $value): string
    {
        return htmlspecialchars((string) preg_replace('/[^\P{C}]+/u', '', $value), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private static function date(string $value): string
    {
        return str_replace(' ', 'T', $value) . '+00:00';
    }

    /** @param array<int,array{loc:string,lastmod:string,images:string[],alternates:array<string,string>}> $entries */
    public static function urlset(array $entries): string
    {
        $out = '';
        foreach ($entries as $e) {
            $out .= '<url><loc>' . self::x($e['loc']) . '</loc>';
            if ($e['lastmod'] !== '' && !str_starts_with($e['lastmod'], '0000')) {
                $out .= '<lastmod>' . self::date($e['lastmod']) . '</lastmod>';
            }
            foreach ($e['alternates'] as $lang => $href) {
                $out .= '<xhtml:link rel="alternate" hreflang="' . self::x($lang) . '" href="' . self::x($href) . '"/>';
            }
            foreach ($e['images'] as $image) {
                $out .= '<image:image><image:loc>' . self::x($image) . '</image:loc></image:image>';
            }
            $out .= "</url>\n";
        }

        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1" xmlns:xhtml="http://www.w3.org/1999/xhtml">'
            . "\n" . $out . '</urlset>';
    }
}
