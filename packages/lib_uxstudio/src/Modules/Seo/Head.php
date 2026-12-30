<?php

namespace Ux1\UxStudio\Modules\Seo;

use Joomla\CMS\Application\CMSWebApplicationInterface;
use Joomla\CMS\Application\SiteApplication;
use Joomla\CMS\Document\HtmlDocument;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;

\defined('_JEXEC') or die;

/**
 * The head of a public page. At most one query (the object's row); everything else comes from the saved settings, the
 * active menu item and the input.
 */
final class Head
{
    public function __construct(private Config $config, private DatabaseInterface $db)
    {
    }

    public function apply(HtmlDocument $doc, CMSWebApplicationInterface $app): void
    {
        $input = $app->getInput();
        // Joomla's own author meta tag appears on every article view: also with tmpl=component and when a single
        // article is the home page, so it is handled by the request, not by the page type.
        $articleId = $input->getCmd('option') === 'com_content' && $input->getCmd('view') === 'article' ? $input->getInt('id') : 0;
        if ($input->getCmd('tmpl') === 'component') {
            $this->author($doc, $articleId, null);
            return;
        }
        $page = $this->detect($app);
        $this->author($doc, $articleId, $page);
        if ($page === null) {
            return;
        }
        if ($page->kind === 'home') {
            $this->verification($doc);
        }
        if ($page->kind === 'other') {
            return;
        }
        $resolver = new Resolver($this->config, $page);

        $title = $resolver->title();
        if ($title !== '') {
            $doc->setTitle($title);
        }
        $description = $resolver->description();
        if ($description !== '') {
            $doc->setDescription($description);
        }
        // A noindex set by a component (print view, page break) stays unless the object asks to be indexed.
        $current = (string) $doc->getMetaData('robots');
        $forced  = ($page->nativeRobots['index'] ?? $page->meta['robots']['index'] ?? null) === true;
        if (!str_contains($current, 'noindex') || $forced) {
            $doc->setMetaData('robots', $resolver->robotsString());
        }
        $this->canonical($doc, $page, $resolver);
        if ($this->config->on('social_enabled', true)) {
            $this->social($doc, $page, $resolver);
        }
        if ($this->config->on('schema_enabled', true) && $resolver->robots()['index']) {
            (new Schema($this->config))->add($doc, $app, $page, $resolver);
        }
    }

    /**
     * Replaces what com_content sets from its "Show Author Meta Tag" option. An author typed into the article's
     * metadata always stays; an empty value is not printed.
     */
    private function author(HtmlDocument $doc, int $articleId, ?Page $page): void
    {
        if ($articleId <= 0) {
            return;
        }
        $public = $this->config->authorPublic();
        if ($page !== null && $page->kind === 'article') {
            $doc->setMetaData('author', $page->typedAuthor !== '' ? $page->typedAuthor : ($public ? $page->author : ''));
        } elseif (!$public) {
            $doc->setMetaData('author', (new Loader($this->db))->typedAuthor($articleId));
        }
    }

    private function detect(CMSWebApplicationInterface $app): ?Page
    {
        $input  = $app->getInput();
        $option = (string) $input->getCmd('option');
        $view   = (string) $input->getCmd('view');
        $id     = $input->getInt('id');
        $active = $app->getMenu()->getActive();
        $loader = new Loader($this->db);

        $matches = false;
        if ($active) {
            $query   = $active->query;
            $matches = ($query['option'] ?? '') === $option && ($query['view'] ?? '') === $view
                && array_values(array_map('intval', (array) ($query['id'] ?? 0))) === array_values(array_map('intval', (array) $input->get('id', 0, 'raw')));
        }
        $menuId = $matches ? (int) $active->id : 0;
        $home   = $matches && $active->home;

        if ($option === 'com_finder' || $option === 'com_search') {
            $page         = new Page();
            $page->kind   = 'search';
            $page->search = Clean::line($input->getString('q', $input->getString('searchword', '')), 100);
        } elseif (!$home && $option === 'com_content' && ($view === 'article' || $view === 'category') && $id > 0) {
            $page = $view === 'article' ? $loader->article($id, $menuId) : $loader->category($id, $menuId);
            if ($page === null || !$this->readable($app, $page)) {
                return null;
            }
            if ($matches) {
                // Joomla's precedence: what the menu item says about its own page wins for the title.
                $params = $active->getParams();
                if (trim((string) $params->get('page_title', '')) !== '') {
                    $page->nativeTitle = trim((string) $params->get('page_title'));
                }
                if ($page->nativeDescription === '') {
                    $page->nativeDescription = trim((string) $params->get('menu-meta_description', ''));
                }
                $page->nativeRobots = $page->nativeRobots ?: Clean::nativeRobots($params->get('robots', ''));
            }
        } elseif ($matches) {
            [$meta, $image] = (new MetaStore($this->db))->row('menu', $menuId);
            $page = $loader->fromMenu($menuId, (string) $active->title, $active->getParams(), $meta, $home, (string) $active->language);
            $page->imageCache = $image;
        } else {
            $page = new Page();
        }

        $start = max(0, $input->getInt('start', $input->getInt('limitstart', 0)));
        if ($start > 0 && $page->kind !== 'article') {
            $page->start  = $start;
            $page->number = intdiv($start, $this->perPage($app, $option, $view)) + 1;
        }

        return $page;
    }

    /** How many items one page of this listing holds, the way com_content counts it. */
    private function perPage(CMSWebApplicationInterface $app, string $option, string $view): int
    {
        $limit = 0;
        if ($option === 'com_content' && $app instanceof SiteApplication) {
            $params = $app->getParams('com_content');
            $blog   = $view === 'featured' || $app->getInput()->getCmd('layout') === 'blog' || $params->get('layout_type') === 'blog';
            $limit  = $blog
                ? (int) $params->get('num_leading_articles') + (int) $params->get('num_intro_articles') + (int) $params->get('num_links')
                : $app->getInput()->getInt('limit', (int) $params->get('display_num'));
        }

        return max(1, $limit ?: (int) $app->get('list_limit', 20));
    }

    /** Joomla shows an error page for what the visitor may not read; nothing of the object may leak into it. */
    private function readable(CMSWebApplicationInterface $app, Page $page): bool
    {
        if ($page->public) {
            return true;
        }
        $user = $app->getIdentity();

        return $user && !$user->guest && $user->authorise('core.edit', 'com_content');
    }

    private function canonical(HtmlDocument $doc, Page $page, Resolver $resolver): void
    {
        $own   = Clean::url($page->meta['canonical'] ?? '');
        $links = $doc->_links;
        $found = array_keys(array_filter($links, static fn (array $link): bool => ($link['relation'] ?? '') === 'canonical'));
        if ($own !== '' && $page->number < 2) {
            foreach ($found as $href) {
                unset($doc->_links[$href]);
            }
        } elseif ($found || !$resolver->robots()['index']) {
            // Joomla's SEF plugin (site domain) or a component already chose one.
            return;
        }
        $url = $resolver->canonical();
        if ($url !== '') {
            $doc->addHeadLink(htmlspecialchars($url, ENT_QUOTES, 'UTF-8'), 'canonical');
        }
    }

    private function social(HtmlDocument $doc, Page $page, Resolver $resolver): void
    {
        $og = $resolver->og();
        $x  = $resolver->x();
        // The document escapes meta values when it renders them.
        $property = static function (string $name, string $value) use ($doc): void {
            if ($value !== '') {
                $doc->setMetaData($name, $value, 'property');
            }
        };
        foreach (['locale', 'type', 'title', 'description', 'url', 'site_name'] as $key) {
            $property('og:' . $key, (string) $og[$key]);
        }
        if ($og['image']) {
            $property('og:image', $og['image']['url']);
            $property('og:image:width', $og['image']['width'] ? (string) $og['image']['width'] : '');
            $property('og:image:height', $og['image']['height'] ? (string) $og['image']['height'] : '');
            $property('og:image:alt', $og['image']['alt']);
        }
        if ($page->kind === 'article' && $page->created !== '') {
            $property('article:published_time', str_replace(' ', 'T', $page->created) . '+00:00');
            if ($page->modified !== '') {
                $property('article:modified_time', str_replace(' ', 'T', $page->modified) . '+00:00');
            }
        }
        $property('fb:app_id', preg_replace('/\D/', '', (string) $this->config->get('facebook_app_id')) ?? '');
        foreach (['card' => $x['card'], 'title' => $x['title'], 'description' => $x['description'], 'image' => $x['image']['url'] ?? '', 'site' => $x['site']] as $key => $value) {
            if ((string) $value !== '') {
                $doc->setMetaData('twitter:' . $key, (string) $value);
            }
        }
        // "Written by" in Slack previews.
        if ($page->kind === 'article' && $page->author !== '' && $this->config->authorPublic()) {
            $doc->setMetaData('twitter:label1', Text::_('UXS_SEO_WRITTEN_BY'));
            $doc->setMetaData('twitter:data1', $page->author);
        }
    }

    private function verification(HtmlDocument $doc): void
    {
        foreach ([
            'google' => 'google-site-verification', 'bing' => 'msvalidate.01', 'yandex' => 'yandex-verification',
            'baidu' => 'baidu-site-verification', 'pinterest' => 'p:domain_verify', 'norton' => 'norton-safeweb-site-verification',
        ] as $key => $name) {
            $code = self::code((string) $this->config->get('verify_' . $key));
            if ($code !== '') {
                $doc->setMetaData($name, $code);
            }
        }
        foreach (\array_slice(preg_split('/\R/', (string) $this->config->get('verify_custom')) ?: [], 0, 20) as $line) {
            [$name, $content] = array_pad(explode('=', $line, 2), 2, '');
            $name = trim($name);
            if (preg_match('/^[A-Za-z][A-Za-z0-9_.:-]{0,80}$/', $name) && !\in_array(strtolower($name), ['robots', 'viewport', 'description', 'refresh'], true) && trim($content) !== '') {
                $doc->setMetaData($name, mb_substr(trim($content), 0, 300));
            }
        }
    }

    /** A verification code; a whole pasted tag is reduced to its content. */
    public static function code(string $value): string
    {
        if (preg_match('/content\s*=\s*["\']([^"\']*)["\']/i', $value, $m)) {
            $value = $m[1];
        }

        return mb_substr((string) preg_replace('/[^A-Za-z0-9_\-=.:+\/]/', '', trim($value)), 0, 200);
    }
}
