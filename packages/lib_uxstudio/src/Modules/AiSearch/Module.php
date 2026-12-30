<?php

namespace Ux1\UxStudio\Modules\AiSearch;

use Joomla\CMS\Document\HtmlDocument;
use Joomla\CMS\Language\Language;
use Joomla\CMS\Language\LanguageFactoryInterface;
use Joomla\CMS\Factory;
use Joomla\Event\Event;
use Ux1\UxStudio\Core\ApiRequest;
use Ux1\UxStudio\Core\BaseModule;
use Ux1\UxStudio\Core\ModuleContext;
use Ux1\UxStudio\Core\Shortcodes;

\defined('_JEXEC') or die;

/**
 * Live article search: field with suggestions and a results page. Embedding: {uxssearch design=pill},
 * {uxssearchresults layout=cards} and the mod_uxstudio_search module. Despite the name of the WordPress feature it
 * calls no AI provider: it is a keyword search with word stems and synonyms.
 */
final class Module extends BaseModule
{
    public const DESIGNS = ['classic', 'minimal', 'pill', 'command', 'overlay', 'hero'];
    public const LAYOUTS = ['list', 'cards', 'compact'];

    /** Requests per minute and visitor. */
    public const SUGGEST_LIMIT = 60;
    public const SEARCH_LIMIT  = 30;

    public const MAX_PAGE = 20;

    private ?Renderer $renderer = null;

    private bool $noindex = false;

    /** @var array<int|string,string>|null */
    private ?array $menuOptions = null;

    public static function design(string $requested, string $default): string
    {
        return \in_array($requested, self::DESIGNS, true) ? $requested : (\in_array($default, self::DESIGNS, true) ? $default : 'classic');
    }

    public static function layout(string $requested, string $default): string
    {
        return \in_array($requested, self::LAYOUTS, true) ? $requested : (\in_array($default, self::LAYOUTS, true) ? $default : 'list');
    }

    public function boot(ModuleContext $ctx): void
    {
        if ($ctx->isSite()) {
            $ctx->on('onAfterRoute', [$this, 'route']);
            $ctx->on('onContentPrepare', [$this, 'shortcode']);
            $ctx->on('onPageCacheSetCaching', [$this, 'pageCacheAllowed']);
            $ctx->on('onPageCacheIsExcluded', [$this, 'pageCacheExcluded']);
            $ctx->on('onBeforeCompileHead', [$this, 'robots']);
        }
    }

    public function route(Event $event): void
    {
        $app   = $this->ctx()->app();
        $input = $app->getInput();
        if (!$this->hasQuery()) {
            return;
        }
        // Joomla's view and module caches do not know the "q" parameter: a cached page would show another search.
        $app->set('caching', 0);

        if (!\in_array($input->getMethod(), ['GET', 'HEAD'], true) || !$this->ctx()->setting('replace_finder', false)
            || $input->getCmd('option') !== 'com_finder' || $input->getCmd('view', 'search') !== 'search' || $input->getCmd('format', 'html') !== 'html') {
            return;
        }
        $site = new Site($this->ctx());
        $item = $site->resultsItem();
        if ($item && ($item->query['option'] ?? '') !== 'com_finder') {
            $app->redirect($site->resultsUrl(PublicText::cleanQuery($input->get->get('q', '', 'raw')), $app->getLanguage()->getTag()), 302);
        }
    }

    private function hasQuery(): bool
    {
        return $this->ctx()->app()->getInput()->get->exists('q');
    }

    /** System - Page Cache: a search is neither served from it nor stored in it (limit and error messages included). */
    public function pageCacheAllowed(Event $event): void
    {
        if ($this->hasQuery()) {
            $event->addResult(false);
        }
    }

    public function pageCacheExcluded(Event $event): void
    {
        if ($this->hasQuery()) {
            $event->addResult(true);
        }
    }

    /** Late, so the robots value of the menu item or the site settings cannot replace it. */
    public function robots(Event $event): void
    {
        $document = $this->ctx()->app()->getDocument();
        if ($this->noindex && $document instanceof HtmlDocument) {
            $document->setMetaData('robots', 'noindex, follow');
        }
    }

    /** Replaces {uxssearch ...} and {uxssearchresults ...} in articles, custom modules and other content. */
    public function shortcode(Event $event): void
    {
        $context = (string) ($event->getArgument('context') ?? $event->getArgument(0) ?? '');
        $item    = $event->getArgument('subject') ?? $event->getArgument(1);
        if ($context === 'com_finder.indexer' || !\is_object($item)) {
            return;
        }
        foreach (['text', 'introtext', 'fulltext'] as $prop) {
            if (!isset($item->$prop) || !\is_string($item->$prop) || stripos($item->$prop, '{uxssearch') === false) {
                continue;
            }
            $item->$prop = Shortcodes::replace(
                $item->$prop,
                '(<p>\s*)?\{uxssearch(results)?((?:\s|&nbsp;)[^{}<>]*)?\}(\s*</p>)?',
                function (array $m): string {
                    $atts = self::attributes(html_entity_decode((string) ($m[3] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                    $html = ($m[2] ?? '') !== '' ? $this->results($atts) : $this->renderer()->field($atts);

                    return Shortcodes::block($html, $m[1] ?? '', $m[4] ?? '');
                }
            );
        }
    }

    /** name=value, name="two words" @return array<string,string> */
    private static function attributes(string $text): array
    {
        preg_match_all('/([a-z]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\']+))/iu', str_replace("\u{a0}", ' ', $text), $found, PREG_SET_ORDER);
        $out = [];
        foreach ($found as $m) {
            $name = strtolower($m[1]);
            if (\in_array($name, ['design', 'layout', 'placeholder'], true)) {
                $out[$name] = mb_substr($m[4] ?? ($m[3] ?? '') ?: $m[2], 0, 150);
            }
        }

        return $out;
    }

    /** Results block of the current page: reads ?q= and ?type=. Only result blocks do, fields elsewhere stay empty. */
    public function results(array $atts): string
    {
        $app   = $this->ctx()->app();
        $input = $app->getInput();
        $q     = PublicText::cleanQuery($input->get->get('q', '', 'raw'));
        // Result pages are thin, endless URL space: keep them out of search engines.
        $this->noindex = $this->noindex || $q !== '';

        return $this->renderer()->resultsPage($atts + ['q' => $q, 'category' => $input->get->getInt('type', 0)]);
    }

    public function renderer(): Renderer
    {
        return $this->renderer ??= new Renderer($this->ctx(), $this->ctx()->app()->getLanguage(), new Site($this->ctx()));
    }

    /* ---- public endpoint ---- */

    public function publicRoutes(): array
    {
        return [
            'GET suggest' => ['handler' => [$this, 'suggest'], 'limit' => [self::SUGGEST_LIMIT, 60]],
            'GET search'  => ['handler' => [$this, 'search'], 'limit' => [self::SEARCH_LIMIT, 60]],
        ];
    }

    public function suggest(ApiRequest $r): array
    {
        return $this->endpointRenderer($r)->suggestions($this->requestQuery($r));
    }

    public function search(ApiRequest $r): array
    {
        $type = $r->query('type');
        $page = $r->query('page');

        return [
            'html' => $this->endpointRenderer($r)->resultsBody(
                $this->requestQuery($r),
                max(1, min(self::MAX_PAGE, is_numeric($page) ? (int) $page : 1)),
                is_numeric($type) ? (int) $type : 0,
                self::layout(\is_string($r->query('layout')) ? $r->query('layout') : '', (string) $this->ctx()->setting('results_layout', 'list'))
            ),
        ];
    }

    private function requestQuery(ApiRequest $r): string
    {
        return PublicText::cleanQuery($r->query('q'));
    }

    /** Texts and results in the language of the page that asks. The limit was counted by the public endpoint. */
    private function endpointRenderer(ApiRequest $r): Renderer
    {
        $this->ctx()->app()->allowCache(false);
        $site = new Site($this->ctx(), false);
        $tag  = $site->language(\is_string($r->query('uxslang')) ? $r->query('uxslang') : '');

        return new Renderer($this->ctx(), $this->language($tag), $site);
    }

    private function language(string $tag): Language
    {
        $current = $this->ctx()->app()->getLanguage();
        if ($current->getTag() === $tag) {
            return $current;
        }
        $language = Factory::getContainer()->get(LanguageFactoryInterface::class)->createLanguage($tag);
        $language->load('uxs_ai-search', __DIR__, $tag, true);

        return $language;
    }

    /* ---- settings ---- */

    public function settingsSchema(): array
    {
        $look   = 'UXS_AI_SEARCH_SECTION_LOOK';
        $search = 'UXS_AI_SEARCH_SECTION_SEARCH';
        $joomla = 'UXS_AI_SEARCH_SECTION_JOOMLA';
        $field  = static fn (string $key, string $type, string $section, mixed $default, array $extra = []): array => [
            'key' => $key, 'type' => $type, 'section' => $section, 'default' => $default,
            'label' => 'UXS_AI_SEARCH_' . strtoupper($key), 'help' => 'UXS_AI_SEARCH_' . strtoupper($key) . '_HELP',
        ] + $extra;
        $options = static fn (string $prefix, array $values): array => array_combine($values, array_map(static fn (string $v): string => $prefix . strtoupper($v), $values));

        return [
            $field('default_design', 'select', $look, 'classic', ['options' => $options('UXS_AI_SEARCH_DESIGN_', self::DESIGNS)]),
            $field('results_layout', 'select', $look, 'list', ['options' => $options('UXS_AI_SEARCH_LAYOUT_', self::LAYOUTS)]),
            $field('accent_color', 'color', $look, '#2271b1'),
            $field('placeholder', 'text', $look, '', ['maxlength' => 150]),
            $field('show_images', 'toggle', $look, true),
            $field('popular_searches', 'text', $search, '', ['maxlength' => 300]),
            $field('synonyms', 'textarea', $search, '', ['maxlength' => 3000]),
            $field('min_chars', 'number', $search, 2, ['min' => 1, 'max' => 5]),
            $field('suggest_limit', 'number', $search, 6, ['min' => 1, 'max' => 12]),
            $field('per_page', 'number', $search, 10, ['min' => 3, 'max' => 30]),
            $field('results_menu_id', 'select', $joomla, '', ['options' => $this->menuOptions()]),
            $field('replace_finder', 'toggle', $joomla, false),
        ];
    }

    /** Published public site menu items. @return array<int|string,string> */
    private function menuOptions(): array
    {
        if ($this->menuOptions !== null) {
            return $this->menuOptions;
        }
        $options = ['' => 'UXS_AI_SEARCH_MENU_NONE'];
        try {
            $db   = $this->ctx()->db();
            $rows = $db->setQuery(
                $db->createQuery()->select($db->quoteName(['id', 'title', 'menutype']))->from($db->quoteName('#__menu'))
                    ->where($db->quoteName('client_id') . ' = 0')->where($db->quoteName('published') . ' = 1')
                    ->where($db->quoteName('type') . ' = ' . $db->quote('component'))->order($db->quoteName(['menutype', 'lft'])),
                0,
                500
            )->loadObjectList() ?: [];
            foreach ($rows as $row) {
                $options[(int) $row->id] = $row->title . ' (' . $row->menutype . ')';
            }
        } catch (\Throwable $e) {
            // The list is only needed in the administration.
        }

        $stored = (int) $this->ctx()->kernel()->settings()->storedValue('ai-search', 'results_menu_id');
        if ($stored > 0 && !isset($options[$stored])) {
            $options[$stored] = '#' . $stored;
        }

        return $this->menuOptions = $options;
    }
}
