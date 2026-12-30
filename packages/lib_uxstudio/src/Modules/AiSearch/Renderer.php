<?php

namespace Ux1\UxStudio\Modules\AiSearch;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Language;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;
use Joomla\Component\Content\Site\Helper\RouteHelper;
use Ux1\UxStudio\Core\ModuleContext;

\defined('_JEXEC') or die;

/**
 * The single place that produces HTML, for the content tags, the Joomla module and the public endpoint alike.
 * Everything user or content derived is escaped here.
 */
final class Renderer
{
    private static int $instance = 0;

    /** @var array<string,array<string,mixed>> one search per query and request */
    private array $memo = [];

    private bool $busy = false;

    /** Seconds the found article ids are kept. */
    private const CACHE_TTL = 60;

    /** Milliseconds per minute all visitors together may spend on uncached searches, and what one books up front. */
    private const BUDGET_MS  = 30000;
    private const RESERVE_MS = 500;

    public function __construct(private ModuleContext $ctx, private Language $language, private Site $site)
    {
    }

    private function t(string $key, mixed ...$args): string
    {
        return $args ? sprintf($this->language->_($key), ...$args) : $this->language->_($key);
    }

    private static function e(string $s): string
    {
        return PublicText::escape($s);
    }

    /**
     * Content plugins run over the page after this module: {loadmodule ...} in a query or a title must stay text and
     * e-mail cloaking must not rewrite attributes. Entities mean the same to the browser.
     */
    private static function inert(string $html): string
    {
        return strtr($html, ['{' => '&#123;', '}' => '&#125;', '[' => '&#91;', ']' => '&#93;', '@' => '&#64;']);
    }

    /** @param array{design?:string,placeholder?:string,live?:bool,value?:string} $atts */
    public function field(array $atts = []): string
    {
        return self::inert($this->fieldMarkup($atts));
    }

    private function fieldMarkup(array $atts): string
    {
        $this->assets();
        $n      = ++self::$instance . '-' . bin2hex(random_bytes(3));
        $design = Module::design((string) ($atts['design'] ?? ''), (string) $this->ctx->setting('default_design', 'classic'));
        $live   = !empty($atts['live']);
        $label  = $this->t('UXS_AI_SEARCH_SEARCH');
        $ph     = trim((string) ($atts['placeholder'] ?? '')) ?: (string) $this->ctx->setting('placeholder', '');
        $ph     = $ph === '' ? $this->t('UXS_AI_SEARCH_PLACEHOLDER_DEFAULT') : $ph;

        // The field of a results block searches on its own page, any other field on the results page.
        $base   = $live ? $this->site->currentUrl() : $this->site->resultsUrl('', $this->language->getTag());
        $hidden = '';
        parse_str((string) parse_url($base, PHP_URL_QUERY), $args);
        foreach ($args as $k => $v) {
            if (\is_scalar($v)) {
                $hidden .= '<input type="hidden" name="' . self::e((string) $k) . '" value="' . self::e((string) $v) . '">';
            }
        }

        $form = '<form class="uxs-search__form" role="search" method="get" action="' . self::e(strtok($base, '?') ?: $base) . '">'
            . $hidden
            . '<label class="uxs-sr" for="uxs-input-' . $n . '">' . self::e($label) . '</label>'
            . '<div class="uxs-search__box">'
            . '<span class="uxs-search__icon" aria-hidden="true">' . self::icon($design === 'hero' ? 'sparkle' : 'search') . '</span>'
            . '<input id="uxs-input-' . $n . '" class="uxs-search__input" type="search" name="q" value="' . self::e((string) ($atts['value'] ?? '')) . '"'
            . ' placeholder="' . self::e($ph) . '" autocomplete="off" maxlength="' . PublicText::MAX_QUERY . '"'
            . ($live ? '' : ' role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="uxs-list-' . $n . '"') . '>'
            . '<span class="uxs-search__spinner" aria-hidden="true"></span>'
            . ($design === 'command' ? '<kbd class="uxs-search__kbd" aria-hidden="true">Ctrl K</kbd>' : '')
            . '<button class="uxs-search__submit" type="submit"><span class="uxs-search__submit-label">' . self::e($label) . '</span><span class="uxs-search__submit-icon" aria-hidden="true">' . self::icon('search') . '</span></button>'
            . '</div>'
            . '<div class="uxs-suggest" id="uxs-list-' . $n . '" role="listbox" aria-label="' . self::e($this->t('UXS_AI_SEARCH_SUGGESTIONS')) . '" hidden></div>'
            . '</form>';
        if ($design === 'hero') {
            $form .= $this->popularChips();
        }

        $accent = (string) $this->ctx->setting('accent_color', '');
        $attrs  = 'class="uxs-search uxs-search--' . $design . '" data-uxs-search data-suggest="' . ($live ? '0' : '1') . '" data-live="' . ($live ? '1' : '0') . '"'
            . (preg_match('/^#[0-9a-f]{3}(?:[0-9a-f]{3})?$/i', $accent) ? ' style="--uxs-accent:' . $accent . '"' : '')
            . ' data-uxs-config="' . self::e((string) json_encode($this->scriptConfig(), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) . '"';

        if ($design === 'overlay') {
            return '<div ' . $attrs . '>'
                . '<button class="uxs-search__trigger" type="button" aria-haspopup="dialog" aria-expanded="false" data-uxs-open><span class="uxs-sr">' . self::e($label) . '</span>' . self::icon('search') . '</button>'
                . '<div class="uxs-overlay" role="dialog" aria-modal="true" aria-label="' . self::e($label) . '" hidden>'
                . '<button class="uxs-overlay__close" type="button" data-uxs-close aria-label="' . self::e($this->t('UXS_AI_SEARCH_CLOSE')) . '">' . self::icon('close') . '</button>'
                . '<div class="uxs-overlay__inner">' . $form . '</div></div></div>';
        }

        return '<div ' . $attrs . '>' . $form . '</div>';
    }

    /** @return array<string,mixed> */
    private function scriptConfig(): array
    {
        return [
            'url'      => Uri::root(true) . '/index.php?option=com_uxstudio&task=public.dispatch&format=json&route=ai-search/',
            'lang'     => $this->language->getTag(),
            'minChars' => max(1, min(5, (int) $this->ctx->setting('min_chars', 2))),
            'popular'  => $this->popular(),
            'recent'   => $this->t('UXS_AI_SEARCH_RECENT'),
            'popularTitle' => $this->t('UXS_AI_SEARCH_POPULAR'),
            'error'    => $this->t('UXS_AI_SEARCH_ERROR'),
        ];
    }

    /** @return string[] */
    private function popular(): array
    {
        $terms = array_map('trim', explode(',', (string) $this->ctx->setting('popular_searches', '')));

        return \array_slice(array_values(array_filter($terms, 'strlen')), 0, 8);
    }

    private function popularChips(): string
    {
        $out = '';
        foreach ($this->popular() as $term) {
            $out .= '<a class="uxs-chip" href="' . self::e($this->site->resultsUrl($term, $this->language->getTag())) . '">' . self::e($term) . '</a>';
        }

        return $out === '' ? '' : '<p class="uxs-popular"><span class="uxs-popular__label">' . self::e($this->t('UXS_AI_SEARCH_POPULAR')) . ':</span>' . $out . '</p>';
    }

    /** Null when the search failed (logged) or too many are running. @return array{items:array<int,array<string,mixed>>,more:bool}|null */
    private function run(string $q, int $limit = SearchService::MAX_ITEMS, bool $suggest = false): ?array
    {
        $key = ($suggest ? 's' : 'r') . $limit . ':' . $q;
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }
        try {
            $language = $this->site->filterLanguage($this->language->getTag());
            $synonyms = (string) $this->ctx->setting('synonyms', '');
            $service  = new SearchService($this->ctx->db(), $language, QueryPlanner::parseSynonyms($synonyms));
            $store    = $this->ctx->store();
            $slot     = 'q:' . hash('sha256', (string) json_encode([$key, $language, $synonyms]));
            $cached   = $store->get($slot);
            if (\is_array($cached) && isset($cached['ids'], $cached['more'])) {
                return $this->memo[$key] = ['items' => $service->load($q, (array) $cached['ids'], $suggest), 'more' => (bool) $cached['more']];
            }
            // Booked before the search, so that parallel requests see each other; corrected to the real time afterwards.
            $budget = 'ms:' . intdiv(time(), 60);
            if ($store->increment($budget, self::RESERVE_MS, 120) > self::BUDGET_MS) {
                $store->increment($budget, -self::RESERVE_MS);
                $this->busy = true;

                return null;
            }
            $start = hrtime(true);
            try {
                $found = $suggest ? $service->suggest($q, $limit) : $service->search($q, $limit);
            } finally {
                $store->increment($budget, intdiv(hrtime(true) - $start, 1000000) - self::RESERVE_MS);
            }
            $store->set($slot, ['ids' => $found['ids'], 'more' => $found['more']], self::CACHE_TTL);

            return $this->memo[$key] = $found;
        } catch (\Throwable $e) {
            Log::add('ai-search: ' . $e->getMessage(), Log::ERROR, 'uxstudio');

            return null;
        }
    }

    private function failure(): string
    {
        return $this->t($this->busy ? 'UXS_AI_SEARCH_TOO_MANY' : 'UXS_AI_SEARCH_ERROR');
    }

    /** Dropdown HTML and number of suggestions. @return array{html:string,count:int} */
    public function suggestions(string $q): array
    {
        if (mb_strlen($q) < 2) {
            return ['html' => '', 'count' => 0];
        }
        $limit = max(1, min(12, (int) $this->ctx->setting('suggest_limit', 6)));
        $found = $this->run($q, $limit, true);
        if ($found === null) {
            return ['html' => '<div class="uxs-suggest__empty">' . self::e($this->failure()) . '</div>', 'count' => 0];
        }
        $items = $found['items'];
        $all   = self::e($this->site->resultsUrl($q, $this->language->getTag()));
        if (!$items) {
            return ['html' => '<div class="uxs-suggest__empty">' . self::e($this->t('UXS_AI_SEARCH_NOTHING_FOR', $q)) . '</div>', 'count' => 0];
        }

        $images = (bool) $this->ctx->setting('show_images', true);
        $out    = '';
        foreach ($items as $item) {
            $out .= '<a class="uxs-suggest__item" role="option" href="' . self::e($this->url($item)) . '">';
            if ($images) {
                $src  = self::image((string) $item['images']);
                $out .= $src !== ''
                    ? '<img class="uxs-suggest__thumb" src="' . self::e($src) . '" alt="" loading="lazy" width="40" height="40">'
                    : '<span class="uxs-suggest__thumb uxs-suggest__thumb--empty" aria-hidden="true"></span>';
            }
            $out .= '<span class="uxs-suggest__text"><span class="uxs-suggest__title">' . PublicText::highlight((string) $item['title'], $q) . '</span>'
                . '<span class="uxs-suggest__meta">' . self::e((string) $item['cat_title']) . '</span></span></a>';
        }
        $out .= '<a class="uxs-suggest__all" role="option" href="' . $all . '">' . self::e($this->t('UXS_AI_SEARCH_SHOW_ALL', $q)) . self::icon('arrow') . '</a>';

        return ['html' => $out, 'count' => \count($items)];
    }

    /** @param array{design?:string,layout?:string,q?:string,category?:int} $atts */
    public function resultsPage(array $atts): string
    {
        $q      = PublicText::cleanQuery($atts['q'] ?? '');
        $layout = Module::layout((string) ($atts['layout'] ?? ''), (string) $this->ctx->setting('results_layout', 'list'));
        $field  = $this->fieldMarkup(['design' => $atts['design'] ?? '', 'live' => true, 'value' => $q]);
        // The page runs the same search as the endpoint, so it shares its limit.
        $body = mb_strlen($q) >= 2 && $this->site->limited()
            ? '<p class="uxs-results__hint">' . self::e($this->t('UXS_AI_SEARCH_TOO_MANY')) . '</p>'
            : $this->resultsBody($q, 1, (int) ($atts['category'] ?? 0), $layout);

        return self::inert('<div class="uxs-results uxs-results--' . $layout . '" data-uxs-results data-layout="' . $layout . '">'
            . '<div class="uxs-results__field">' . $field . '</div>'
            . '<div class="uxs-results__body" aria-live="polite">' . $body . '</div>'
            . '</div>');
    }

    /** Summary, category chips, items and "show more". $category is a category id (0 = all). */
    public function resultsBody(string $q, int $page, int $category, string $layout): string
    {
        if (mb_strlen($q) < 2) {
            return '<p class="uxs-results__hint">' . self::e($this->t('UXS_AI_SEARCH_HINT')) . '</p>';
        }
        $found = $this->run($q);
        if ($found === null) {
            return '<p class="uxs-results__hint">' . self::e($this->failure()) . '</p>';
        }

        $all        = $found['items'];
        $categories = [];
        foreach ($all as $item) {
            $id = (int) $item['catid'];
            $categories[$id] ??= ['label' => (string) $item['cat_title'], 'count' => 0];
            ++$categories[$id]['count'];
        }
        $category = isset($categories[$category]) ? $category : 0;
        $shown    = $category ? array_values(array_filter($all, static fn (array $i): bool => (int) $i['catid'] === $category)) : $all;
        $per      = max(3, min(30, (int) $this->ctx->setting('per_page', 10)));
        $slice    = \array_slice($shown, 0, $per * max(1, $page));
        $total    = \count($all) . ($found['more'] ? '+' : '');

        $out = '<p class="uxs-results__summary">' . self::e($this->t('UXS_AI_SEARCH_SUMMARY', $total, $q)) . '</p>';
        if (\count($categories) > 1) {
            $out .= '<div class="uxs-results__types" role="group" aria-label="' . self::e($this->t('UXS_AI_SEARCH_FILTER')) . '">'
                . '<button type="button" class="uxs-chip' . ($category ? '' : ' is-active') . '" data-type="">' . self::e($this->t('UXS_AI_SEARCH_ALL')) . ' <span>' . self::e($total) . '</span></button>';
            foreach ($categories as $id => $meta) {
                $out .= '<button type="button" class="uxs-chip' . ($category === $id ? ' is-active' : '') . '" data-type="' . $id . '">' . self::e($meta['label']) . ' <span>' . $meta['count'] . '</span></button>';
            }
            $out .= '</div>';
        }
        if (!$slice) {
            return $out . '<p class="uxs-results__empty">' . self::e($this->t('UXS_AI_SEARCH_NOTHING')) . '</p>';
        }
        $out .= '<div class="uxs-items">' . $this->items($slice, $q) . '</div>';
        if (\count($shown) > \count($slice) && $page < Module::MAX_PAGE) {
            $out .= '<button type="button" class="uxs-more" data-uxs-more>' . self::e($this->t('UXS_AI_SEARCH_MORE')) . '</button>';
        }

        return $out;
    }

    /** @param array<int,array<string,mixed>> $items */
    private function items(array $items, string $q): string
    {
        $images = (bool) $this->ctx->setting('show_images', true);
        $out    = '';
        foreach ($items as $item) {
            $url  = self::e($this->url($item));
            $src  = $images ? self::image((string) $item['images']) : '';
            $text = PublicText::snippet((string) $item['text'], $q);
            $out .= '<article class="uxs-item">'
                . ($src !== '' ? '<a class="uxs-item__media" href="' . $url . '" tabindex="-1" aria-hidden="true"><img src="' . self::e($src) . '" alt="" loading="lazy"></a>' : '')
                . '<div class="uxs-item__body">'
                . '<span class="uxs-item__type">' . self::e((string) $item['cat_title']) . '</span>'
                . '<h3 class="uxs-item__title"><a href="' . $url . '">' . PublicText::highlight((string) $item['title'], $q) . '</a></h3>'
                . ($text !== '' ? '<p class="uxs-item__snippet">' . PublicText::highlight($text, $q) . '</p>' : '')
                . '</div></article>';
        }

        return $out;
    }

    private function url(array $item): string
    {
        return Route::link('site', RouteHelper::getArticleRoute($item['id'] . ':' . $item['alias'], (int) $item['catid'],
            // The language of the request, not of this endpoint, decides the address of articles for all languages.
            $item['language'] === '*' ? $this->language->getTag() : (string) $item['language']), false);
    }

    /** Intro image of the article: local file or http(s) address, '' otherwise. */
    private static function image(string $json): string
    {
        $src = json_decode($json, true)['image_intro'] ?? '';
        if (!\is_string($src) || $src === '') {
            return '';
        }
        $src = (string) HTMLHelper::_('cleanImageURL', $src)->url;
        if (preg_match('#^https?://#i', $src)) {
            return $src;
        }
        if ($src === '' || preg_match('#^[a-z][a-z0-9+.-]*:|^//#i', $src)) {
            return '';
        }

        return Uri::root(true) . '/' . str_replace(' ', '%20', ltrim($src, '/'));
    }

    private function assets(): void
    {
        $this->ctx->useStyle('ai-search.css');
        $this->ctx->useScript('ai-search.js');
    }

    private static function icon(string $name): string
    {
        $paths = [
            'search'  => '<circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/>',
            'close'   => '<path d="M18 6 6 18M6 6l12 12"/>',
            'arrow'   => '<path d="M5 12h14M13 6l6 6-6 6"/>',
            'sparkle' => '<path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9z"/><path d="M19 15l.7 1.8L21.5 17.5l-1.8.7L19 20l-.7-1.8-1.8-.7 1.8-.7z"/>',
        ];

        return '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false">' . $paths[$name] . '</svg>';
    }
}
