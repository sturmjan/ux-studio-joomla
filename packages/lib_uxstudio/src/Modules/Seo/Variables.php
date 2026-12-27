<?php

namespace Ux1\UxStudio\Modules\Seo;

use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;

\defined('_JEXEC') or die;

/**
 * Template variables, same syntax and names as the WordPress edition: %name% and %name(args)% (also %%name%%),
 * case-insensitive. A literal % stays, unknown tokens are removed, empty values never leave doubled separators.
 */
final class Variables
{
    private const TOKEN = '/(%%?)([a-zA-Z][a-zA-Z0-9_]*)(?:\(((?:(?!\)%).)*)\))?\1/u';

    private const SEPARATORS = '-|–—·•»«~*/:';

    public const NAMES = [
        'sep', 'sitename', 'sitedesc', 'org_name', 'org_url', 'org_logo', 'title', 'excerpt', 'excerpt_only', 'url', 'id',
        'focuskw', 'keywords', 'customfield', 'category', 'categories', 'term', 'term_description', 'tag', 'tags', 'date',
        'modified', 'currentdate', 'currentday', 'currentmonth', 'currentyear', 'currenttime', 'name', 'userid', 'page',
        'pagenumber', 'search_query', 'randomword', 'post_thumbnail',
    ];

    public function __construct(private Config $config)
    {
    }

    public function replace(string $template, Page $page): string
    {
        if ($template === '') {
            return '';
        }
        $separator = $this->config->separator();
        $values    = [];
        $empty     = false;

        // Values are held aside while separators are tidied, so nothing inside a value is ever touched.
        $out = (string) preg_replace_callback(
            self::TOKEN,
            function (array $m) use ($page, $separator, &$values, &$empty): string {
                $name = strtolower($m[2]);
                if ($name === 'sep') {
                    return $separator;
                }
                $value = $this->value($name, $m[3] ?? '', $page);
                $value = $value === null ? '' : trim((string) preg_replace('/[\s\x00-\x1F]+/u', ' ', $value));
                if ($value === '') {
                    $empty = true;

                    return '';
                }
                $values[] = $value;

                return "\x02" . (\count($values) - 1) . "\x03";
            },
            str_replace(["\x02", "\x03"], '', $template)
        );

        if ($empty) {
            $set = preg_quote(self::SEPARATORS . $separator, '/');
            $out = (string) preg_replace('/\s+/u', ' ', $out);
            $out = (string) preg_replace('/(?<= |^)([' . $set . '])(?: [' . $set . '])+(?= |$)/u', '$1', $out);
            $out = (string) preg_replace('/^ ?[' . $set . '](?= |$)|(?<= |^)[' . $set . '] ?$/u', '', trim($out));
            $out = str_replace(['()', '[]'], '', $out);
        }
        $out = trim((string) preg_replace('/\s+/u', ' ', $out));

        return (string) preg_replace_callback('/\x02(\d+)\x03/', static fn (array $m): string => $values[(int) $m[1]] ?? '', $out);
    }

    /** Does the text use a known variable? */
    public static function used(string $text): bool
    {
        preg_match_all(self::TOKEN, $text, $found);

        return array_intersect(array_map('strtolower', $found[2]), self::NAMES) !== [];
    }

    public static function plain(string $value): string
    {
        $value = (string) preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', ' ', $value);
        $value = (string) preg_replace('/<\/(p|h[1-6]|li|div|br)>|<br\s*\/?>/i', ' ', $value);
        // Content plugin tags such as {loadposition x} are not text.
        $value = (string) preg_replace('/\{[a-z][a-z0-9_]*(\s[^{}]*)?\}/i', ' ', $value);

        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /** Cut at a word boundary. */
    public static function shorten(string $text, int $max = 155): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut   = mb_substr($text, 0, $max);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space > $max / 2 ? mb_substr($cut, 0, $space) : $cut, ' ,;:.-') . '…';
    }

    private function value(string $name, string $args, Page $p): ?string
    {
        $app = Factory::getApplication();

        switch ($name) {
            case 'sitename':
                return (string) $app->get('sitename');
            case 'sitedesc':
                return (string) $app->get('MetaDesc');
            case 'org_name':
                return (string) ($this->config->get('entity_name') ?: $app->get('sitename'));
            case 'org_url':
                return (string) ($this->config->get('entity_url') ?: Uri::root());
            case 'org_logo':
                return Images::url((string) $this->config->get('entity_logo'));
            case 'title':
                return $p->title;
            case 'excerpt':
                return self::shorten(self::plain($p->excerptSource));
            case 'excerpt_only':
                return $p->type === 'article' ? self::shorten(self::plain($p->excerptSource)) : '';
            case 'url':
                return (new Urls())->absolute($p);
            case 'post_thumbnail':
                return Images::url($p->image);
            case 'id':
                return $p->id ? (string) $p->id : '';
            case 'focuskw':
                return (string) ($p->meta['keywords'][0] ?? '');
            case 'keywords':
                return implode(', ', (array) ($p->meta['keywords'] ?? []));
            case 'customfield':
                return self::plain((string) ($p->fields[trim($args)] ?? ''));
            case 'category':
            case 'categories':
                return $p->category;
            case 'term':
                return $p->kind === 'category' ? $p->title : $p->category;
            case 'term_description':
                return $p->kind === 'category' ? self::shorten(self::plain($p->content)) : '';
            case 'tag':
                return (string) ($p->tags[0] ?? '');
            case 'tags':
                return implode(', ', $p->tags);
            case 'date':
                return $this->date($p->created, $args);
            case 'modified':
                return $this->date($p->modified ?: $p->created, $args);
            case 'currentdate':
                return $this->date('now', $args);
            case 'currentday':
                return $this->date('now', 'j');
            case 'currentmonth':
                return $this->date('now', 'F');
            case 'currentyear':
                return $this->date('now', 'Y');
            case 'currenttime':
                return $this->date('now', $args !== '' ? $args : 'H:i');
            case 'name':
                return $p->author;
            case 'userid':
                return $p->authorId ? (string) $p->authorId : '';
            case 'page':
                return $p->number < 2 ? '' : $this->config->separator() . ' ' . Text::sprintf('UXS_SEO_PAGE_N', $p->number);
            case 'pagenumber':
                return (string) $p->number;
            case 'search_query':
                return $p->search;
            case 'randomword':
                $words = array_values(array_filter(array_map('trim', explode('|', $args)), 'strlen'));

                return $words ? $words[abs(crc32($p->kind . $p->type . $p->id)) % \count($words)] : '';
            default:
                return null;
        }
    }

    private function date(string $value, string $format): string
    {
        if ($value === '' || str_starts_with($value, '0000')) {
            return '';
        }

        return HTMLHelper::_('date', $value, $format !== '' ? $format : Text::_('DATE_FORMAT_LC3'));
    }
}
