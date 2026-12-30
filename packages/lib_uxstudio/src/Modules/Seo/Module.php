<?php

namespace Ux1\UxStudio\Modules\Seo;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Uri\Uri;
use Joomla\Event\Event;
use Joomla\Event\Priority;
use Ux1\UxStudio\Core\BaseModule;
use Ux1\UxStudio\Core\ModuleContext;
use Ux1\UxStudio\Modules\Seo\Social\Refresh;

\defined('_JEXEC') or die;

/**
 * SEO (WP edition: the "SEO" module): head output, sitemaps, IndexNow, robots.txt, schema, sharing images, editor tab.
 * Public output is off until it is switched on; parts that are off register nothing.
 */
final class Module extends BaseModule
{
    private ?Config $config = null;

    private ?Editor $editor = null;

    private string $sitemap = '';

    private function config(): Config
    {
        return $this->config ??= new Config($this->ctx()->settings());
    }

    private function editor(): Editor
    {
        return $this->editor ??= new Editor($this->ctx(), fn () => $this->config());
    }

    public function boot(ModuleContext $ctx): void
    {
        $config = $this->config();
        // Keeping the stored data and the caches right is needed wherever content changes.
        foreach (['onContentAfterSave', 'onContentAfterDelete', 'onContentChangeState'] as $event) {
            $ctx->on($event, [$this, 'onContentChange']);
        }
        if ($ctx->isAdmin()) {
            $ctx->on('onContentPrepareForm', [$this->editor(), 'onContentPrepareForm']);
            $ctx->on('onContentPrepareData', [$this->editor(), 'onContentPrepareData']);
            $ctx->on('onBeforeCompileHead', [$this->editor(), 'onBeforeCompileHead']);

            return;
        }
        if (!$ctx->isSite() || !$config->on('output_enabled')) {
            return;
        }
        if ($config->on('sitemap_enabled', true)) {
            $this->catchSitemap($ctx);
        }
        // After Joomla's schema.org plugin, so that nothing is printed twice.
        $ctx->on('onBeforeCompileHead', [$this, 'onBeforeCompileHead'], Priority::LOW);
        if ($config->on('links_enabled') || $config->on('images_enabled')) {
            $ctx->on('onContentPrepare', [$this, 'onContentPrepare'], Priority::LOW);
        }
    }

    public function onBeforeCompileHead(Event $event): void
    {
        $app = $this->ctx()->app();
        $doc = $app->getDocument();
        if (!$doc instanceof \Joomla\CMS\Document\HtmlDocument) {
            return;
        }
        try {
            (new Head($this->config(), $this->ctx()->db()))->apply($doc, $app);
        } catch (\Throwable $e) {
            // A problem of the SEO tags must never break the page.
            Log::add('seo head: ' . $e->getMessage(), Log::ERROR, 'uxstudio');
        }
    }

    public function onContentPrepare(Event $event): void
    {
        $context = (string) ($event->getArgument('context') ?? $event->getArgument(0));
        $item    = $event->getArgument('subject') ?? $event->getArgument(1);
        if (str_starts_with($context, 'com_content.') && \is_object($item) && isset($item->text)) {
            $item->text = ContentOutput::forSite($this->config())->apply((string) $item->text, (string) ($item->title ?? ''));
        }
    }

    // ---- Sitemaps -------------------------------------------------------------------------------------------------

    /**
     * Recognises /sitemap_index.xml and friends (or ?uxs_sitemap=) before routing and answers after it, when the router
     * and the language filter are ready to build addresses.
     */
    private function catchSitemap(ModuleContext $ctx): void
    {
        $uri  = Uri::getInstance();
        $base = Uri::base(true);
        $path = (string) $uri->getPath();
        $rel  = trim(str_starts_with($path, $base . '/') ? substr($path, \strlen($base)) : $path, '/');
        if (str_starts_with($rel, 'index.php')) {
            $rel = trim(substr($rel, 9), '/');
        }
        $name = (string) $ctx->app()->getInput()->getString('uxs_sitemap', '');
        if ($name === '' && $rel === 'sitemap.xml') {
            $ctx->app()->redirect(Sitemap::address('sitemap_index.xml'), 301);
        }
        if ($name === '') {
            $name = $rel;
        }
        if (!Sitemap::isName($name)) {
            return;
        }
        $this->sitemap = $name;
        $uri->setPath($base . '/index.php');
        // Keeps the language filter from redirecting the file to a language prefix.
        $ctx->app()->getInput()->set('nolangfilter', 1);
        $ctx->on('onAfterRoute', [$this, 'serveSitemap'], Priority::MAX);
    }

    public function serveSitemap(Event $event): void
    {
        $app = $this->ctx()->app();
        if ($app->get('offline')) {
            return;
        }
        $xml = (new Sitemap($this->config(), $this->ctx()->db()))->get($this->sitemap);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if ($xml === null) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Not found';
            $app->close();
        }
        $etag = '"' . md5((string) $xml) . '"';
        header('Content-Type: application/xml; charset=utf-8');
        header('X-Robots-Tag: noindex, follow');
        header('ETag: ' . $etag);
        header('Cache-Control: public, max-age=3600');
        if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
            http_response_code(304);
            $app->close();
        }
        echo $xml;
        $app->close();
    }

    // ---- Changes --------------------------------------------------------------------------------------------------

    public function onContentChange(Event $event): void
    {
        try {
            $context = (string) ($event->getArgument('context') ?? $event->getArgument(0));
            $type    = [
                'com_content.article' => 'article', 'com_content.form' => 'article',
                'com_categories.category' => 'category', 'com_menus.item' => 'menu',
            ][$context] ?? '';
            if ($type === '') {
                return;
            }
            $config  = $this->config();
            $db      = $this->ctx()->db();
            $sitemap = new Sitemap($config, $db);
            $name    = $event->getName();
            $queue   = $config->queueWanted();

            if ($name === 'onContentChangeState') {
                $ids = array_map('intval', (array) ($event->getArgument('subject') ?? $event->getArgument('pks') ?? []));
                $sitemap->invalidate();
                foreach ($queue ? \array_slice($ids, 0, 50) : [] as $id) {
                    $this->enqueue($type, $id, (new Refresh($config, $db, $this->ctx()->store()))->status($type, $id));
                }

                return;
            }
            $item = $event->getArgument('subject') ?? $event->getArgument('item') ?? $event->getArgument(1);
            if (!\is_object($item) || empty($item->id)) {
                return;
            }
            $id = (int) $item->id;
            // A category decides whether its articles are public, a menu item whether its page may be indexed.
            $type === 'article' ? $sitemap->invalidate($type, $id) : $sitemap->invalidate();
            if ($type === 'article' && $config->on('noindex_empty_categories', true)) {
                // The article may have filled or emptied a category.
                $sitemap->invalidateType('category');
            }

            if ($name === 'onContentAfterDelete') {
                $refresh = new Refresh($config, $db, $this->ctx()->store());
                $state   = $refresh->status($type, $id);
                if ($queue && !empty($state['url'])) {
                    $refresh->push($type, $id, (string) $state['url'], 'removed');
                    $this->ctx()->runJobSoon('social', 120);
                }
                (new MetaStore($db))->delete($type, $id);

                return;
            }
            if ($this->ctx()->isAdmin()) {
                $this->editor()->save($type, $item, $event->getArgument('data') ?? $event->getArgument(3));
                $this->warnVariables($type, $id);
            }
            if ($queue) {
                $this->enqueue($type, $id, (new Refresh($config, $db, $this->ctx()->store()))->status($type, $id));
            }
        } catch (\Throwable $e) {
            // Never block a save.
            Log::add('seo save: ' . $e->getMessage(), Log::WARNING, 'uxstudio');
        }
    }

    /** Joomla prints its own title and description fields as they are while the SEO output is off. */
    private function warnVariables(string $type, int $id): void
    {
        if ($this->config()->on('output_enabled')) {
            return;
        }
        $loader = new Loader($this->ctx()->db());
        $page   = match ($type) {
            'article'  => $loader->article($id),
            'category' => $loader->category($id),
            default    => $loader->menu($id),
        };
        if ($page !== null && Variables::used($page->nativeTitle . ' ' . $page->nativeDescription)) {
            $this->ctx()->app()->enqueueMessage(Text::_('UXS_SEO_WARN_VARIABLES'), 'warning');
        }
    }

    /** @param array<string,mixed> $state last refresh status, its address is used when the object stopped being public */
    private function enqueue(string $type, int $id, array $state): void
    {
        $loader = new Loader($this->ctx()->db());
        $page   = match ($type) {
            'article'  => $loader->article($id),
            'category' => $loader->category($id),
            default    => $loader->menu($id),
        };
        $public = $page !== null && $page->public;
        $url    = $public ? (new Resolver($this->config(), $page))->permalink() : (string) ($state['url'] ?? '');
        if ($url === '') {
            return;
        }
        (new Refresh($this->config(), $this->ctx()->db(), $this->ctx()->store()))->push($type, $id, $url, $public ? 'save' : 'removed');
        $this->ctx()->runJobSoon('social', 120);
    }

    public function tasks(): array
    {
        return ['social' => ['label' => 'UXS_SEO_JOB_SOCIAL', 'callable' => [$this, 'runQueue'], 'interval' => 'PT15M']];
    }

    public function runQueue(): string
    {
        $config = $this->config();
        if (!$config->on('output_enabled')) {
            return 'SEO output is off';
        }

        return (new Refresh($config, $this->ctx()->db(), $this->ctx()->store()))->run();
    }

    public function onDisable(): void
    {
        (new IndexNow($this->ctx()->store()))->removeKeyFile();
        try {
            $robots = RobotsFile::site();
            if ($robots->block() !== '') {
                $robots->write('');
            }
            (new Sitemap($this->config(), $this->ctx()->db()))->invalidate();
        } catch (\Throwable $e) {
            Log::add('seo disable: ' . $e->getMessage(), Log::WARNING, 'uxstudio');
        }
    }

    public function migrations(): array
    {
        return [
            1 => ['CREATE TABLE IF NOT EXISTS `#__uxstudio_seo_meta` ('
                . '`object_type` varchar(16) NOT NULL, `object_id` int unsigned NOT NULL, `data` mediumtext NULL, `image_cache` text NULL, `updated_at` datetime NOT NULL, '
                . 'PRIMARY KEY (`object_type`, `object_id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci'],
        ];
    }

    public function routes(): array
    {
        $a = new Api($this->ctx());

        return [
            'GET status'             => [$a, 'status'],
            'GET items'              => [$a, 'items'],
            'POST items/{type}/{id}' => [$a, 'saveItem'],
            'POST refresh'           => [$a, 'refresh'],
            'POST refresh-all'       => [$a, 'refreshAll'],
            'POST sitemap/clear'     => [$a, 'clearSitemap'],
            'GET robots'             => [$a, 'robots'],
            // Writes a file in the site root.
            'POST robots'            => ['handler' => [$a, 'saveRobots'], 'acl' => 'core.admin'],
        ];
    }

    // ---- Settings -------------------------------------------------------------------------------------------------

    public function settingsSchema(): array
    {
        $fields = [];
        $add    = static function (string $section, string $key, string $type, mixed $default = '', array $extra = []) use (&$fields): void {
            $label    = 'UXS_SEO_F_' . strtoupper($key);
            $fields[] = ['key' => $key, 'section' => 'UXS_SEO_SEC_' . $section, 'type' => $type, 'label' => $label, 'default' => $default] + $extra;
        };
        $toggle = static fn (string $section, string $key, bool $default, array $extra = []) => $add($section, $key, 'toggle', $default, $extra);

        $toggle('GENERAL', 'output_enabled', false, ['help' => 'UXS_SEO_F_OUTPUT_ENABLED_HELP']);
        $toggle('GENERAL', 'social_enabled', true);
        $toggle('GENERAL', 'sitemap_enabled', true);
        $toggle('GENERAL', 'schema_enabled', true, ['help' => 'UXS_SEO_F_SCHEMA_ENABLED_HELP']);
        $toggle('GENERAL', 'indexnow_enabled', false, ['help' => 'UXS_SEO_F_INDEXNOW_ENABLED_HELP']);

        $add('TITLES', 'separator', 'text', '-', ['maxlength' => 5]);
        $toggle('TITLES', 'capitalize', false);
        foreach (Config::KINDS as $kind) {
            $add('TITLES', 'title_' . $kind, 'text', '', ['maxlength' => 300, 'placeholder' => Config::defaultTemplate($kind, 'title'), 'help' => 'UXS_SEO_F_TEMPLATE_HELP']);
            if ($kind !== 'search') {
                $add('TITLES', 'desc_' . $kind, 'text', '', ['maxlength' => 600, 'placeholder' => Config::defaultTemplate($kind, 'description')]);
            }
        }
        $toggle('TITLES', 'noindex_search', true);
        $toggle('TITLES', 'noindex_paged', false);
        $toggle('TITLES', 'noindex_empty_categories', true);
        $toggle('TITLES', 'show_author', false, ['help' => 'UXS_SEO_F_SHOW_AUTHOR_HELP']);

        $add('SOCIAL', 'default_image', 'media');
        $add('SOCIAL', 'twitter_card', 'select', 'summary_large_image', ['options' => ['summary_large_image' => 'UXS_SEO_CARD_LARGE', 'summary' => 'UXS_SEO_CARD_SMALL']]);
        $add('SOCIAL', 'twitter_site', 'text', '', ['maxlength' => 100]);
        $toggle('SOCIAL', 'refresh_enabled', true, ['help' => 'UXS_SEO_F_REFRESH_ENABLED_HELP']);
        $add('SOCIAL', 'facebook_app_id', 'text', '', ['maxlength' => 30]);
        $add('SOCIAL', 'facebook_app_secret', 'password');
        $add('SOCIAL', 'og_template', 'select', 'off', ['help' => 'UXS_SEO_F_OG_TEMPLATE_HELP', 'options' => [
            'off' => 'UXS_SEO_TPL_OFF', 'crop' => 'UXS_SEO_TPL_CROP', 'photo' => 'UXS_SEO_TPL_PHOTO', 'strip' => 'UXS_SEO_TPL_STRIP', 'split' => 'UXS_SEO_TPL_SPLIT', 'plain' => 'UXS_SEO_TPL_PLAIN']]);
        $add('SOCIAL', 'og_bg', 'color', '#1f2937');
        $add('SOCIAL', 'og_fg', 'color', '#ffffff');
        $add('SOCIAL', 'og_accent', 'color', '#2563eb');
        $add('SOCIAL', 'og_overlay', 'number', 55, ['min' => 0, 'max' => 100]);
        $toggle('SOCIAL', 'og_show_site', true);
        $add('SOCIAL', 'og_logo', 'media');
        $add('SOCIAL', 'og_font', 'text', '', ['maxlength' => 300, 'help' => 'UXS_SEO_F_OG_FONT_HELP']);

        $add('SITEMAP', 'sitemap_per_page', 'number', 1000, ['min' => 10, 'max' => 5000]);
        $toggle('SITEMAP', 'sitemap_images', true);
        $toggle('SITEMAP', 'sitemap_menu', true);
        $add('SITEMAP', 'sitemap_exclude_categories', 'text', '', ['maxlength' => 1000, 'help' => 'UXS_SEO_F_IDS_HELP']);
        $add('SITEMAP', 'sitemap_exclude_ids', 'text', '', ['maxlength' => 2000, 'help' => 'UXS_SEO_F_IDS_HELP']);

        foreach (['google', 'bing', 'yandex', 'baidu', 'pinterest', 'norton'] as $engine) {
            $add('VERIFY', 'verify_' . $engine, 'text', '', ['maxlength' => 300]);
        }
        $add('VERIFY', 'verify_custom', 'textarea', '', ['maxlength' => 2000, 'help' => 'UXS_SEO_F_VERIFY_CUSTOM_HELP']);

        $add('ENTITY', 'entity_type', 'select', 'organization', ['options' => ['organization' => 'UXS_SEO_ORGANIZATION', 'person' => 'UXS_SEO_PERSON']]);
        foreach (['entity_name', 'entity_url', 'entity_email', 'entity_phone'] as $key) {
            $add('ENTITY', $key, 'text', '', ['maxlength' => 300]);
        }
        $add('ENTITY', 'entity_logo', 'media');
        foreach (['street', 'city', 'region', 'zip', 'country', 'lat', 'lng', 'price_range'] as $key) {
            $add('ENTITY', $key, 'text', '', ['maxlength' => 200]);
        }
        $add('ENTITY', 'business_type', 'text', '', ['maxlength' => 60, 'help' => 'UXS_SEO_F_BUSINESS_TYPE_HELP']);
        $add('ENTITY', 'profiles', 'textarea', '', ['maxlength' => 2000, 'help' => 'UXS_SEO_F_PROFILES_HELP']);

        $toggle('LINKS', 'links_enabled', false);
        $toggle('LINKS', 'links_nofollow', false);
        $toggle('LINKS', 'links_blank', true);
        $add('LINKS', 'links_exclude', 'textarea', '', ['maxlength' => 2000]);
        $toggle('LINKS', 'images_enabled', false);
        $add('LINKS', 'images_alt', 'text', '%title%', ['maxlength' => 100, 'help' => 'UXS_SEO_F_IMAGES_ALT_HELP']);

        return $fields;
    }
}
