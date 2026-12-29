<?php

namespace Ux1\UxStudio\Modules\Seo;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\ParameterType;
use Joomla\Registry\Registry;
use Ux1\UxStudio\Core\ApiException;
use Ux1\UxStudio\Core\ApiRequest;
use Ux1\UxStudio\Core\ModuleContext;
use Ux1\UxStudio\Core\RateLimiter;
use Ux1\UxStudio\Modules\Seo\Social\Generator;
use Ux1\UxStudio\Modules\Seo\Social\Refresh;
use Ux1\UxStudio\Modules\Seo\Social\Template;

\defined('_JEXEC') or die;

/** Admin routes: overview, bulk editor, sharing image refresh, sitemaps, robots.txt. */
final class Api
{
    private const PER_PAGE = 25;

    public function __construct(private ModuleContext $ctx)
    {
    }

    private function config(): Config
    {
        return new Config($this->ctx->settings());
    }

    private function refresher(): Refresh
    {
        return new Refresh($this->config(), $this->ctx->db(), $this->ctx->store());
    }

    public function status(ApiRequest $r): array
    {
        $config  = $this->config();
        $sitemap = new Sitemap($config, $this->ctx->db());
        $app     = Factory::getApplication();

        return [
            'output'           => $config->on('output_enabled'),
            'sitemapEnabled'   => $config->on('sitemap_enabled', true),
            'sitemapUrl'       => Sitemap::address('sitemap_index.xml'),
            'rewrite'          => (bool) $app->get('sef_rewrite'),
            'physicalSitemap'  => is_file(JPATH_ROOT . '/sitemap.xml'),
            'subfolder'        => RobotsFile::inSubfolder(),
            'gd'               => Template::hasGd(),
            'font'             => basename(Template::font((string) $config->get('og_font'))),
            'imageTemplate'    => Generator::layout($config),
            'facebook'         => $config->get('facebook_app_id') !== '' && $config->get('facebook_app_secret') !== '',
            'indexnow'         => $config->on('indexnow_enabled'),
            'queue'            => $this->refresher()->pending(),
            'siteUrl'          => Uri::root(),
            'siteName'         => (string) $app->get('sitename'),
            'separator'        => $config->separator(),
        ];
    }

    private static function type(mixed $value): string
    {
        if (!\is_string($value) || !\in_array($value, MetaStore::TYPES, true)) {
            throw new ApiException('Unknown object type.', 422, 'invalid_value');
        }

        return $value;
    }

    public function items(ApiRequest $r): array
    {
        $type   = self::type($r->query('type', 'article'));
        $page   = max(1, (int) $r->query('page', 1));
        $search = trim((string) $r->query('search', ''));
        $db     = $this->ctx->db();
        $table  = ['article' => '#__content', 'category' => '#__categories', 'menu' => '#__menu'][$type];
        $q      = $db->createQuery()->from($db->quoteName($table, 'a'));
        match ($type) {
            'article'  => $q->where($db->quoteName('a.state') . ' IN (0, 1)'),
            'category' => $q->where($db->quoteName('a.extension') . " = 'com_content'")->where($db->quoteName('a.published') . ' IN (0, 1)'),
            default    => $q->where($db->quoteName('a.client_id') . ' = 0')->where($db->quoteName('a.published') . ' IN (0, 1)')->where($db->quoteName('a.type') . " = 'component'"),
        };
        if ($search !== '') {
            $like = '%' . addcslashes(mb_substr($search, 0, 100), '\\%_') . '%';
            $q->where($db->quoteName('a.title') . ' LIKE :s')->bind(':s', $like);
        }
        if ($r->query('filter') === 'missing') {
            $column = $type === 'menu' ? $db->quoteName('a.params') . " NOT REGEXP '\"menu-meta_description\":\"[^\"]'" : "COALESCE(" . $db->quoteName('a.metadesc') . ", '') = ''";
            $q->where($column);
        }
        $count = clone $q;
        $total = (int) $db->setQuery($count->select('COUNT(*)'))->loadResult();
        $q->select($db->quoteName('a.id'))->order($db->quoteName('a.id') . ' DESC');
        $ids = $db->setQuery($q, ($page - 1) * self::PER_PAGE, self::PER_PAGE)->loadColumn();

        $config = $this->config();
        $loader = new Loader($db);
        $user   = $r->user();
        $rows   = [];
        foreach ($ids as $id) {
            $p = match ($type) {
                'article'  => $loader->article((int) $id),
                'category' => $loader->category((int) $id),
                default    => $loader->menu((int) $id),
            };
            if ($p === null) {
                continue;
            }
            $resolver = new Resolver($config, $p);
            $canEdit  = Access::canEdit($user, $db, $type, $p->id);
            $rows[]   = [
                'id'                  => $p->id,
                'name'                => $p->title,
                'title'               => $p->nativeTitle !== '' ? $p->nativeTitle : (string) ($p->meta['title'] ?? ''),
                'description'         => $p->nativeDescription,
                'resolvedTitle'       => $resolver->title(),
                'resolvedDescription' => $resolver->description(),
                'noindex'             => !$resolver->robots()['index'],
                'keywords'            => implode(', ', $p->meta['keywords'] ?? []),
                // Only who may edit the item gets its text.
                'content'             => $canEdit ? mb_substr(Variables::plain($p->content), 0, 4000) : '',
                'url'                 => $resolver->permalink(),
                'public'              => $p->public,
                'canEdit'             => $canEdit,
                'refresh'             => $this->refresher()->status($type, $p->id) ?: null,
            ];
        }

        return ['items' => $rows, 'total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / self::PER_PAGE))];
    }

    private function editable(ApiRequest $r, string $type, int $id): void
    {
        if (!Access::canEdit($r->user(), $this->ctx->db(), $type, $id)) {
            throw new ApiException('You may not edit this item (or somebody else is editing it).', 403, 'forbidden');
        }
    }

    public function saveItem(ApiRequest $r): array
    {
        $type = self::type($r->param('type'));
        $id   = (int) $r->param('id');
        $this->editable($r, $type, $id);
        $body  = $r->body();
        $db    = $this->ctx->db();
        $table = ['article' => '#__content', 'category' => '#__categories', 'menu' => '#__menu'][$type];
        $cols  = ['article' => ['metadesc', 'metadata', 'attribs'], 'category' => ['metadesc', 'metadata'], 'menu' => ['params']][$type];
        $row   = $db->setQuery(
            $db->createQuery()->select($db->quoteName($cols))->from($db->quoteName($table))->where($db->quoteName('id') . ' = :id')->bind(':id', $id, ParameterType::INTEGER)
        )->loadAssoc();

        $title       = \array_key_exists('title', $body) ? Clean::line($body['title'], 300) : null;
        $description = \array_key_exists('description', $body) ? Clean::line($body['description'], 600) : null;
        $robots      = null;
        if (\array_key_exists('noindex', $body)) {
            $current = (string) (new Registry($type === 'menu' ? $row['params'] : $row['metadata']))->get('robots', '');
            $follow  = str_contains($current, 'nofollow') ? 'nofollow' : 'follow';
            $robots  = filter_var($body['noindex'], FILTER_VALIDATE_BOOLEAN) ? 'noindex, ' . $follow : ($follow === 'nofollow' ? 'index, nofollow' : '');
            // "Inherit" would keep an empty category noindex: unticking it has to say index.
            if ($robots === '' && $type === 'category' && $this->config()->on('noindex_empty_categories', true) && (new Loader($db))->category($id)?->empty) {
                $robots = 'index, follow';
            }
        }

        // Joomla's own fields.
        $set = [];
        if ($type === 'menu') {
            $params = new Registry($row['params']);
            foreach (['page_title' => $title, 'menu-meta_description' => $description, 'robots' => $robots] as $key => $value) {
                if ($value !== null) {
                    $params->set($key, $value);
                }
            }
            $set['params'] = $params->toString();
        } else {
            if ($description !== null) {
                $set['metadesc'] = $description;
            }
            if ($robots !== null) {
                $metadata = new Registry($row['metadata']);
                $metadata->set('robots', $robots);
                $set['metadata'] = $metadata->toString();
            }
            if ($title !== null && $type === 'article') {
                $attribs = new Registry($row['attribs']);
                $attribs->set('article_page_title', $title);
                $set['attribs'] = $attribs->toString();
            }
        }
        if ($set) {
            $q      = $db->createQuery()->update($db->quoteName($table))->where($db->quoteName('id') . ' = :id')->bind(':id', $id, ParameterType::INTEGER);
            $values = array_values($set);
            foreach (array_keys($set) as $i => $column) {
                $q->set($db->quoteName($column) . ' = :v' . $i)->bind(':v' . $i, $values[$i]);
            }
            $db->setQuery($q)->execute();
        }

        // What Joomla has no field for.
        $store = new MetaStore($db);
        $meta  = $store->get($type, $id);
        if ($title !== null && $type === 'category') {
            $meta['title'] = $title;
        }
        if (\array_key_exists('keywords', $body)) {
            $meta['keywords'] = Clean::keywords($body['keywords']);
        }
        if (\array_key_exists('score', $body)) {
            $meta['score'] = (int) $body['score'];
        }
        $store->save($type, $id, Clean::row($meta));

        $this->changed($type, $id);

        return ['saved' => true];
    }

    private function changed(string $type, int $id): void
    {
        $config = $this->config();
        $sitemap = new Sitemap($config, $this->ctx->db());
        // A menu item or a category also decides about other addresses.
        $type === 'article' ? $sitemap->invalidate($type, $id) : $sitemap->invalidate();
        foreach (['com_content', 'com_menus'] as $group) {
            try {
                Factory::getContainer()->get(\Joomla\CMS\Cache\CacheControllerFactoryInterface::class)
                    ->createCacheController('', ['defaultgroup' => $group, 'cachebase' => JPATH_ROOT . '/cache', 'caching' => true])->cache->clean($group);
            } catch (\Throwable) {
                // A cache that cannot be cleaned expires by itself.
            }
        }
        if ($config->queueWanted()) {
            $this->enqueue($type, $id, 'save');
        }
    }

    private function enqueue(string $type, int $id, string $reason): void
    {
        $loader = new Loader($this->ctx->db());
        $page   = match ($type) {
            'article'  => $loader->article($id),
            'category' => $loader->category($id),
            default    => $loader->menu($id),
        };
        if ($page !== null && $page->public) {
            $this->refresher()->push($type, $id, (new Resolver($this->config(), $page))->permalink(), $reason);
            $this->ctx->runJobSoon('social', 120);
        }
    }

    private function throttle(ApiRequest $r, string $name, int $limit, int $seconds): void
    {
        $retry = (new RateLimiter($this->ctx->db()))->hit('seo-' . $name . ':' . $r->user()->id, $limit, $seconds);
        if ($retry > 0) {
            throw new ApiException(Text::_('UXS_CORE_ERR_RATE_LIMIT'), 429, 'rate_limited', null, ['Retry-After' => (string) $retry]);
        }
    }

    /** "Refresh now": image, cache and networks of one object at once. */
    public function refresh(ApiRequest $r): array
    {
        $type = self::type($r->input('type'));
        $id   = $r->int('id');
        $this->editable($r, $type, $id);
        $config = $this->config();
        if (!$config->on('output_enabled')) {
            throw new ApiException('Switch on SEO output first.', 409, 'output_off');
        }
        // Draws an image and calls the networks.
        $this->throttle($r, 'refresh', 20, 60);
        $loader = new Loader($this->ctx->db());
        $page   = match ($type) {
            'article'  => $loader->article($id),
            'category' => $loader->category($id),
            default    => $loader->menu($id),
        };
        if ($page === null) {
            throw new ApiException('Not found.', 404, 'not_found');
        }

        return $this->refresher()->process($type, $id, (new Resolver($config, $page))->permalink(), 'manual');
    }

    /** Queues every public article or category; pages never tracked before only get their image and are recorded. */
    public function refreshAll(ApiRequest $r): array
    {
        $type      = self::type($r->input('type', 'article'));
        $component = $type === 'menu' ? 'com_menus' : 'com_content';
        if (!$r->user()->authorise('core.manage', $component) || !$r->user()->authorise('core.edit', $component)) {
            throw new ApiException('You may not edit these items.', 403, 'forbidden');
        }
        if (!$this->config()->on('output_enabled')) {
            throw new ApiException('Switch on SEO output first.', 409, 'output_off');
        }
        // One click walks up to 50 batches.
        $this->throttle($r, 'refresh-all', 150, 600);
        $db = $this->ctx->db();
        [$table, $column] = $type === 'article' ? ['#__content', 'state'] : [$type === 'category' ? '#__categories' : '#__menu', 'published'];
        $after = max(0, $r->int('after'));
        $q     = $db->createQuery()->select($db->quoteName('id'))->from($db->quoteName($table))
            ->where($db->quoteName($column) . ' = 1')->where($db->quoteName('id') . ' > :a')->bind(':a', $after, ParameterType::INTEGER)->order($db->quoteName('id'));
        if ($type === 'category') {
            $q->where($db->quoteName('extension') . " = 'com_content'");
        } elseif ($type === 'menu') {
            $q->where($db->quoteName('client_id') . ' = 0')->where($db->quoteName('type') . " = 'component'");
        }
        $ids = $db->setQuery($q, 0, 100)->loadColumn();
        foreach ($ids as $id) {
            $this->enqueue($type, (int) $id, 'bulk');
        }

        return ['queued' => \count($ids), 'next' => \count($ids) === 100 ? (int) end($ids) : 0];
    }

    public function clearSitemap(ApiRequest $r): array
    {
        (new Sitemap($this->config(), $this->ctx->db()))->invalidate();

        return ['cleared' => true];
    }

    public function robots(ApiRequest $r): array
    {
        $file = RobotsFile::site();

        return [
            'content'   => $file->content(),
            'block'     => $file->block(),
            'sitemap'   => Sitemap::address('sitemap_index.xml'),
            'subfolder' => RobotsFile::inSubfolder(),
        ];
    }

    public function saveRobots(ApiRequest $r): array
    {
        RobotsFile::site()->write($r->string('rules'));

        return $this->robots($r);
    }
}
