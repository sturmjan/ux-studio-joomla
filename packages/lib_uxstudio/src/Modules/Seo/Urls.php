<?php

namespace Ux1\UxStudio\Modules\Seo;

use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;

\defined('_JEXEC') or die;

/** Absolute public addresses of pages (built by the site router, also when called from the administration). */
final class Urls
{
    public function absolute(Page $page): string
    {
        if ($page->kind === 'home' && ($page->language === '*' || $page->language === '')) {
            return Uri::root();
        }
        if ($page->route === '') {
            return '';
        }

        return self::route($page->route);
    }

    public static function route(string $internal): string
    {
        try {
            return (string) Route::link('site', $internal, false, Route::TLS_IGNORE, true);
        } catch (\Throwable) {
            return '';
        }
    }
}
