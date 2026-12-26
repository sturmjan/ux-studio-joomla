<?php

namespace Ux1\UxStudio\Modules\Seo;

use Joomla\CMS\Uri\Uri;

\defined('_JEXEC') or die;

/**
 * External link attributes and missing image alts, applied while content is shown (nothing is saved, no query).
 */
final class ContentOutput
{
    private const TAG = '/<(a|img)\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i';

    public function __construct(private Config $config, private string $host)
    {
    }

    public static function forSite(Config $config): self
    {
        return new self($config, strtolower((string) Uri::getInstance()->getHost()));
    }

    public function apply(string $html, string $title): string
    {
        $links  = $this->config->on('links_enabled');
        $images = $this->config->on('images_enabled');
        if ((!$links && !$images) || (stripos($html, '<a') === false && stripos($html, '<img') === false)) {
            return $html;
        }

        return (string) preg_replace_callback(self::TAG, function (array $m) use ($links, $images, $title): string {
            if (strtolower($m[1]) === 'a') {
                return $links ? $this->link($m[0]) : $m[0];
            }

            return $images ? $this->image($m[0], $title) : $m[0];
        }, $html) ?: $html;
    }

    private static function attribute(string $tag, string $name): ?string
    {
        // Quoted values are consumed whole, so "href=" inside another value never matches.
        preg_match_all('/\s([^\s"\'=<>\/]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+)))?/', $tag, $found, PREG_SET_ORDER);
        foreach ($found as $attr) {
            if (strcasecmp($attr[1], $name) === 0) {
                return html_entity_decode(($attr[2] ?? '') . ($attr[3] ?? '') . ($attr[4] ?? ''), ENT_QUOTES, 'UTF-8');
            }
        }

        return null;
    }

    private static function set(string $tag, string $name, string $value): string
    {
        $pair = $name . '="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '"';
        if (self::attribute($tag, $name) !== null) {
            return (string) preg_replace_callback(
                '/(\s)([^\s"\'=<>\/]+)(\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+))?/',
                static fn (array $m): string => strcasecmp($m[2], $name) === 0 ? $m[1] . $pair : $m[0],
                $tag
            );
        }

        return (string) preg_replace('/\s*(\/?)>$/', ' ' . str_replace(['\\', '$'], ['\\\\', '\\$'], $pair) . '$1>', $tag);
    }

    private function external(string $href): bool
    {
        if (!preg_match('#^(?:https?:)?//#i', $href)) {
            return false;
        }
        $host = strtolower((string) parse_url($href, PHP_URL_HOST));
        if ($host === '') {
            return false;
        }
        $own = preg_replace('/^www\./', '', $this->host);
        $excluded = preg_split('/[\s,]+/', strtolower((string) $this->config->get('links_exclude')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach (array_merge([$own], $excluded) as $domain) {
            if ($domain !== '' && ($host === $domain || str_ends_with($host, '.' . $domain))) {
                return false;
            }
        }

        return true;
    }

    private function link(string $tag): string
    {
        $href = self::attribute($tag, 'href');
        if ($href === null || !$this->external(trim($href)) || str_contains((string) self::attribute($tag, 'class'), 'uxstudio-keep-link')) {
            return $tag;
        }
        $rel = preg_split('/\s+/', (string) self::attribute($tag, 'rel'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $add = [];
        if ($this->config->on('links_nofollow')) {
            $add[] = 'nofollow';
        }
        if ($this->config->on('links_blank') && self::attribute($tag, 'target') === null) {
            $tag   = self::set($tag, 'target', '_blank');
            $add[] = 'noopener';
        }
        $next = array_values(array_unique(array_merge($rel, $add)));

        return $next === $rel ? $tag : self::set($tag, 'rel', implode(' ', $next));
    }

    private function image(string $tag, string $title): string
    {
        // An existing alt, even an empty (decorative) one, is never replaced.
        if (self::attribute($tag, 'alt') !== null) {
            return $tag;
        }
        $file = (string) pathinfo((string) parse_url((string) self::attribute($tag, 'src'), PHP_URL_PATH), PATHINFO_FILENAME);
        $file = trim((string) preg_replace('/[-_]+/', ' ', rawurldecode($file)));
        $alt  = strtr((string) ($this->config->get('images_alt') ?: '%title%'), ['%title%' => $title, '%filename%' => $file]);

        return self::set($tag, 'alt', trim($alt));
    }
}
