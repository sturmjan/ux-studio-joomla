<?php

namespace Ux1\UxStudio\Modules\Seo;

use Joomla\CMS\Uri\Uri;

\defined('_JEXEC') or die;

/**
 * Values of Joomla media fields ("images/a.jpg#joomlaImage://local-images/a.jpg?width=800&height=600") and plain addresses.
 */
final class Images
{
    /** @return array{url:string,width:int,height:int,path:string}|null path is the local file relative to the root */
    public static function parse(string $value): ?array
    {
        $value = Clean::media($value);
        if ($value === '') {
            return null;
        }
        if (preg_match('#^https?://#i', $value)) {
            $root = Uri::root();
            $path = str_starts_with($value, $root . 'images/') ? rawurldecode((string) strtok(substr($value, \strlen($root)), '?#')) : '';

            return ['url' => $value, 'width' => 0, 'height' => 0, 'path' => str_contains($path, '..') ? '' : $path];
        }
        [$path, $fragment] = array_pad(explode('#', $value, 2), 2, '');
        $path   = ltrim(rawurldecode((string) strtok($path, '?')), '/');
        $width  = preg_match('/[?&]width=(\d+)/', $fragment, $m) ? (int) $m[1] : 0;
        $height = preg_match('/[?&]height=(\d+)/', $fragment, $m) ? (int) $m[1] : 0;
        if ($path === '' || str_contains($path, '..')) {
            return null;
        }

        return [
            'url'    => Uri::root() . implode('/', array_map('rawurlencode', explode('/', $path))),
            'width'  => $width,
            'height' => $height,
            'path'   => $path,
        ];
    }

    public static function url(string $value): string
    {
        return self::parse($value)['url'] ?? '';
    }

    /** Absolute path of a local image, only when it really lies below the site root. */
    public static function file(string $relative): string
    {
        if ($relative === '' || !preg_match('/\.(jpe?g|png|gif|webp|avif)$/i', $relative)) {
            return '';
        }
        $root = realpath(JPATH_ROOT);
        $file = realpath(JPATH_ROOT . '/' . $relative);

        return $root && $file && str_starts_with($file, $root . DIRECTORY_SEPARATOR) && is_file($file) ? $file : '';
    }

    /** First image of a piece of HTML, as a media value. */
    public static function first(string $html): string
    {
        if (!preg_match('/<img\b[^>]*?\ssrc=["\']([^"\']+)["\']/i', $html, $m)) {
            return '';
        }
        $src = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
        $base = Uri::root(true) . '/';
        if ($base !== '/' && str_starts_with($src, $base)) {
            $src = substr($src, \strlen($base));
        }

        return Clean::media(ltrim($src, '/'));
    }
}
