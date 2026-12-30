<?php

namespace Ux1\UxStudio\Modules\Seo;

use Joomla\Component\Content\Site\Helper\RouteHelper;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Registry\Registry;

\defined('_JEXEC') or die;

/**
 * Builds a Page from the database with exactly one query per object.
 */
final class Loader
{
    public function __construct(private DatabaseInterface $db)
    {
    }

    /** @param int $menuId also read the SEO row of this menu item (object values beat it) */
    /** The author typed into the metadata of an article, or an empty string. */
    public function typedAuthor(int $id): string
    {
        $db = $this->db;
        $q  = $db->createQuery()->select($db->quoteName('metadata'))->from($db->quoteName('#__content'))->where($db->quoteName('id') . ' = ' . $id);

        return trim((string) (new Registry((string) $db->setQuery($q)->loadResult()))->get('author', ''));
    }

    public function article(int $id, int $menuId = 0): ?Page
    {
        $db = $this->db;
        $q  = $db->createQuery()
            ->select($db->quoteName(['a.id', 'a.title', 'a.alias', 'a.introtext', 'a.fulltext', 'a.metadesc', 'a.metadata', 'a.attribs', 'a.images', 'a.catid', 'a.language', 'a.created', 'a.publish_up', 'a.publish_down', 'a.modified', 'a.state', 'a.access', 'a.created_by', 'a.created_by_alias']))
            ->select($db->quoteName(['c.title', 'c.published', 'c.access', 'u.name', 'm.data', 'm.image_cache', 'mm.data'], ['cat_title', 'cat_published', 'cat_access', 'author_name', 'seo', 'image_cache', 'menu_seo']))
            ->from($db->quoteName('#__content', 'a'))
            ->join('LEFT', $db->quoteName('#__categories', 'c'), $db->quoteName('c.id') . ' = ' . $db->quoteName('a.catid'))
            ->join('LEFT', $db->quoteName('#__users', 'u'), $db->quoteName('u.id') . ' = ' . $db->quoteName('a.created_by'))
            ->join('LEFT', $db->quoteName(MetaStore::TABLE, 'm'), $db->quoteName('m.object_type') . " = 'article' AND " . $db->quoteName('m.object_id') . ' = ' . $db->quoteName('a.id'))
            ->join('LEFT', $db->quoteName(MetaStore::TABLE, 'mm'), $db->quoteName('mm.object_type') . " = 'menu' AND " . $db->quoteName('mm.object_id') . ' = :menu')
            ->where($db->quoteName('a.id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER)->bind(':menu', $menuId, ParameterType::INTEGER);
        $row = $db->setQuery($q)->loadObject();
        if (!$row) {
            return null;
        }

        $attribs = new Registry($row->attribs);
        $images  = new Registry($row->images);
        $meta    = new Registry($row->metadata);
        $p       = new Page();
        $p->kind              = 'article';
        $p->type              = 'article';
        $p->id                = (int) $row->id;
        $p->title             = (string) $row->title;
        $p->nativeTitle       = trim((string) $attribs->get('article_page_title', ''));
        $p->nativeDescription = trim((string) $row->metadesc);
        $p->nativeRobots      = Clean::nativeRobots($meta->get('robots', ''));
        $p->content           = $row->introtext . ' ' . $row->fulltext;
        $p->excerptSource     = (string) ($row->introtext ?: $row->fulltext);
        $p->category          = (string) $row->cat_title;
        $p->authorId          = (int) $row->created_by;
        $p->author            = (string) ($row->created_by_alias ?: $row->author_name);
        $p->typedAuthor       = trim((string) $meta->get('author', ''));
        $p->created           = (string) ($row->publish_up ?: $row->created);
        $p->modified          = (string) $row->modified;
        $p->image             = (string) ($images->get('image_fulltext') ?: $images->get('image_intro', ''));
        $p->imageAlt          = (string) ($images->get('image_fulltext') ? $images->get('image_fulltext_alt', '') : $images->get('image_intro_alt', ''));
        $p->language          = (string) $row->language;
        $p->route             = RouteHelper::getArticleRoute($row->id . ':' . $row->alias, (int) $row->catid, $row->language);
        $now                  = gmdate('Y-m-d H:i:s');
        $p->public            = (int) $row->state === 1 && (int) $row->cat_published === 1
            && self::guest((int) $row->access) && self::guest((int) $row->cat_access)
            && (!$row->publish_up || $row->publish_up <= $now) && (!$row->publish_down || $row->publish_down > $now);
        $p->meta              = self::merge(MetaStore::decode($row->menu_seo), MetaStore::decode($row->seo));
        $p->imageCache        = MetaStore::decode($row->image_cache);

        return $p;
    }

    public function category(int $id, int $menuId = 0): ?Page
    {
        $db = $this->db;
        $q  = $db->createQuery()
            ->select($db->quoteName(['c.id', 'c.title', 'c.alias', 'c.description', 'c.metadesc', 'c.metadata', 'c.params', 'c.language', 'c.published', 'c.access', 'c.created_time', 'c.modified_time', 'c.extension']))
            ->select($db->quoteName(['m.data', 'm.image_cache', 'mm.data'], ['seo', 'image_cache', 'menu_seo']))
            ->select('(SELECT COUNT(*) FROM ' . $db->quoteName('#__content', 'a') . ' WHERE ' . $db->quoteName('a.catid') . ' = ' . $db->quoteName('c.id') . ' AND ' . $db->quoteName('a.state') . ' = 1) AS ' . $db->quoteName('articles'))
            ->select('(' . $db->quoteName('c.rgt') . ' - ' . $db->quoteName('c.lft') . ') AS ' . $db->quoteName('span'))
            ->from($db->quoteName('#__categories', 'c'))
            ->join('LEFT', $db->quoteName(MetaStore::TABLE, 'm'), $db->quoteName('m.object_type') . " = 'category' AND " . $db->quoteName('m.object_id') . ' = ' . $db->quoteName('c.id'))
            ->join('LEFT', $db->quoteName(MetaStore::TABLE, 'mm'), $db->quoteName('mm.object_type') . " = 'menu' AND " . $db->quoteName('mm.object_id') . ' = :menu')
            ->where($db->quoteName('c.id') . ' = :id')->where($db->quoteName('c.extension') . " = 'com_content'")
            ->bind(':id', $id, ParameterType::INTEGER)->bind(':menu', $menuId, ParameterType::INTEGER);
        $row = $db->setQuery($q)->loadObject();
        if (!$row) {
            return null;
        }
        $params = new Registry($row->params);
        $meta   = new Registry($row->metadata);
        $p      = new Page();
        $p->kind              = 'category';
        $p->type              = 'category';
        $p->id                = (int) $row->id;
        $p->title             = (string) $row->title;
        $p->nativeDescription = trim((string) $row->metadesc);
        $p->nativeRobots      = Clean::nativeRobots($meta->get('robots', ''));
        $p->content           = (string) $row->description;
        $p->excerptSource     = (string) $row->description;
        $p->category          = (string) $row->title;
        $p->created           = (string) $row->created_time;
        $p->modified          = (string) $row->modified_time;
        $p->image             = (string) $params->get('image', '');
        $p->imageAlt          = (string) $params->get('image_alt', '');
        $p->language          = (string) $row->language;
        $p->route             = RouteHelper::getCategoryRoute((int) $row->id, $row->language);
        $p->public            = (int) $row->published === 1 && self::guest((int) $row->access);
        $p->empty             = (int) $row->articles === 0 && (int) $row->span === 1;
        $p->meta              = self::merge(MetaStore::decode($row->menu_seo), MetaStore::decode($row->seo));
        $p->imageCache        = MetaStore::decode($row->image_cache);

        return $p;
    }

    /** A menu item as its own page (title, params already known). */
    public function menu(int $id): ?Page
    {
        $db = $this->db;
        $q  = $db->createQuery()
            ->select($db->quoteName(['n.id', 'n.title', 'n.link', 'n.params', 'n.language', 'n.published', 'n.access', 'n.home', 'n.type', 'm.data', 'm.image_cache']))
            ->from($db->quoteName('#__menu', 'n'))
            ->join('LEFT', $db->quoteName(MetaStore::TABLE, 'm'), $db->quoteName('m.object_type') . " = 'menu' AND " . $db->quoteName('m.object_id') . ' = ' . $db->quoteName('n.id'))
            ->where($db->quoteName('n.id') . ' = :id')->where($db->quoteName('n.client_id') . ' = 0')
            ->bind(':id', $id, ParameterType::INTEGER);
        $row = $db->setQuery($q)->loadObject();
        if (!$row) {
            return null;
        }
        $p = $this->fromMenu((int) $row->id, (string) $row->title, new Registry($row->params), MetaStore::decode($row->data), (bool) $row->home, (string) $row->language);
        $p->public     = (int) $row->published === 1 && self::guest((int) $row->access) && $row->type === 'component';
        $p->imageCache = MetaStore::decode($row->image_cache);

        return $p;
    }

    public function fromMenu(int $id, string $title, Registry $params, array $meta, bool $home, string $language = '*'): Page
    {
        $p = new Page();
        $p->kind              = $home ? 'home' : 'page';
        $p->type              = 'menu';
        $p->id                = $id;
        $p->title             = (string) ($params->get('page_heading') ?: $title);
        $p->nativeTitle       = trim((string) $params->get('page_title', ''));
        $p->nativeDescription = trim((string) $params->get('menu-meta_description', ''));
        $p->nativeRobots      = Clean::nativeRobots($params->get('robots', ''));
        $p->image             = (string) $params->get('menu_image', '');
        $p->language          = $language;
        // Without the language the router would use the one of the current request (wrong in the administration).
        $p->route             = 'index.php?Itemid=' . $id . ($language !== '*' && $language !== '' ? '&lang=' . $language : '');
        $p->meta              = $meta;

        return $p;
    }

    /** Readable without logging in: the public (1) and guest (5) view levels of a standard installation. */
    public static function guest(int $access): bool
    {
        static $levels = null;
        $levels ??= \Joomla\CMS\Access\Access::getAuthorisedViewLevels(0);

        return \in_array($access, $levels, true);
    }

    private static function merge(array $menu, array $own): array
    {
        return $own ? array_replace_recursive($menu, $own) : $menu;
    }
}
