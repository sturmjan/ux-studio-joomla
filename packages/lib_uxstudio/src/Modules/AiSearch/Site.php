<?php

namespace Ux1\UxStudio\Modules\AiSearch;

use Joomla\CMS\Access\Access;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\LanguageHelper;
use Joomla\CMS\Language\Multilanguage;
use Joomla\CMS\Menu\MenuItem;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;
use Ux1\UxStudio\Core\ModuleContext;
use Ux1\UxStudio\Core\RateLimiter;

\defined('_JEXEC') or die;

/** What the renderer needs to know about the running site: results page, content language, rate limit. */
final class Site
{
    private ?bool $limited = null;

    public function __construct(private ModuleContext $ctx, private bool $throttle = true)
    {
    }

    /** The menu item chosen as the results page, when an anonymous visitor may open it. */
    public function resultsItem(): ?MenuItem
    {
        $id = (int) $this->ctx->setting('results_menu_id', 0);
        if ($id <= 0 || !$this->ctx->isSite()) {
            return null;
        }
        $item = $this->ctx->app()->getMenu()->getItem($id);
        if (!$item || !\in_array((int) $item->access, array_map('intval', Access::getAuthorisedViewLevels(0)), true)) {
            return null;
        }

        return $item;
    }

    /** Where a search goes: the results page, otherwise Joomla's Smart Search. Both read "q". */
    public function resultsUrl(string $q = '', string $language = ''): string
    {
        $item = $this->resultsItem();
        $link = $item ? 'index.php?Itemid=' . (int) $item->id : 'index.php?option=com_finder&view=search';
        if ($item && ($item->query['option'] ?? '') !== '') {
            $link = $item->link . '&Itemid=' . (int) $item->id;
        }
        if ($language !== '' && Multilanguage::isEnabled()) {
            $link .= '&lang=' . rawurlencode($language);
        }
        $url = Route::link('site', $link, false);

        // Added after routing: Joomla decodes what it builds, a query with "&" or "#" would fall apart.
        return $q === '' ? $url : $url . (str_contains($url, '?') ? '&' : '?') . 'q=' . rawurlencode($q);
    }

    /** The page being shown, with only the parameters Joomla needs to route to it. */
    public function currentUrl(): string
    {
        $uri   = Uri::getInstance();
        $query = [];
        foreach (['option', 'view', 'id', 'catid', 'Itemid', 'lang'] as $name) {
            $value = $uri->getVar($name);
            if (\is_string($value) && $value !== '') {
                $query[$name] = $value;
            }
        }

        return $uri->toString(['path']) . ($query ? '?' . http_build_query($query) : '');
    }

    /** Language to restrict the results to; null on a site without the language filter (Joomla shows all there). */
    public function filterLanguage(string $tag): ?string
    {
        return Multilanguage::isEnabled() ? $tag : null;
    }

    /** The requested language when visitors can switch to it, otherwise the current one. */
    public function language(string $requested): string
    {
        $levels = array_map('intval', Access::getAuthorisedViewLevels(0));
        $known  = LanguageHelper::getContentLanguages([1]);
        foreach ($known as $language) {
            if ($language->lang_code === $requested && \in_array((int) $language->access, $levels, true)) {
                return $requested;
            }
        }

        return Factory::getApplication()->getLanguage()->getTag();
    }

    /** Server rendered searches count against the same bucket as "GET search" of the public endpoint. */
    public function limited(): bool
    {
        if (!$this->throttle) {
            return false;
        }
        if ($this->limited === null) {
            try {
                $this->limited = (new RateLimiter($this->ctx->db()))->hitClient('ai-search|GET search', Module::SEARCH_LIMIT, 60) > 0;
            } catch (\Throwable $e) {
                $this->limited = false;
            }
        }

        return $this->limited;
    }
}
