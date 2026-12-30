<?php

namespace Ux1\UxStudio\Modules\AiSearch;

\defined('_JEXEC') or die;

/**
 * What of an article a result may match and quote: the visible text only. Also the query cleaning, excerpt and
 * highlighting. Pure logic, tested in tests/e2e/ai-search-units.php.
 */
final class PublicText
{
    public const MAX_QUERY = 100;

    /** Names of enclosing content plugin tags whose inside is not for everybody. */
    private const RESTRICTED = '(?:[a-z0-9_-]*(?:member|restrict|protect|private|logged|login|role|paywall|password|subscri|premium|locked)[a-z0-9_-]*|reg|hide|hidden|source)';

    /** Paired tags that only arrange what everybody sees; the inside of any other paired tag is left out. */
    private const PUBLIC_PAIRS = ['tab', 'tabs', 'slide', 'slider', 'sliders', 'accordion', 'accordions', 'toggle', 'spoiler', 'box', 'note', 'quote', 'center', 'col', 'row', 'b', 'i', 'u'];

    /** Tags that never have an inside. */
    private const SINGLE = ['loadposition', 'loadmodule', 'loadmoduleid', 'field', 'fieldgroup', 'emailcloak', 'uxssearch', 'uxssearchresults', 'uxsmap', 'uxstable', 'uxsicon'];

    public static function cleanQuery(mixed $q): string
    {
        if (!\is_string($q) || !mb_check_encoding($q, 'UTF-8')) {
            return '';
        }
        $q = trim((string) preg_replace('/[\s\p{C}]+/u', ' ', strip_tags($q)));

        return mb_substr($q, 0, self::MAX_QUERY);
    }

    /**
     * Plain text of article HTML. Comments and scripts are removed, content plugin tags too, and with them the inside of
     * every restriction-like or unknown paired tag (nested ones counted; without a closing tag: the rest of the text).
     *
     * @param bool $cut the HTML was shortened: a closing tag may be missing, so unknown tags count as paired
     */
    public static function clean(string $html, bool $cut = false): string
    {
        $html = (string) preg_replace('#<!--.*?(?:-->|\z)#s', ' ', $html);
        $html = (string) preg_replace('#<(script|style|template|noscript)\b[^>]*>.*?(?:</\1\s*>|\z)#is', ' ', $html);
        $html = self::dropTags($html, $cut);
        $html = (string) preg_replace('#<br\s*/?>|</(?:t[dh]|tr|p|li|h[1-6]|div|section|article|ul|ol|table|blockquote|figcaption|dt|dd)\s*>#i', ' $0', $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $text));
    }

    /** {name ...}, {/name}, [name ...], [/name] */
    private static function dropTags(string $html, bool $cut): string
    {
        $tag   = '#(\{\s*/?\s*[a-z][a-z0-9_-]*(?:(?:[\s=:|]|&nbsp;)[^{}]*)?\}|\[\s*/?\s*[a-z][a-z0-9_-]*(?:(?:[\s=:|]|&nbsp;)[^\[\]]*)?\])#i';
        $parts = preg_split($tag, $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return ''; // fail closed
        }
        $tags   = [];
        $paired = [];
        foreach ($parts as $i => $part) {
            if ($i % 2) {
                preg_match('#^[{\[]\s*(/?)\s*([a-z0-9_-]+)#i', $part, $m);
                $tags[$i] = [$part[0], $m[1] === '/', strtolower($m[2])];
                if ($m[1] === '/') {
                    $paired[$part[0] . strtolower($m[2])] = true;
                }
            }
        }

        $out  = '';
        $open = []; // names of the hiding tags we are inside of
        foreach ($parts as $i => $part) {
            if (!($i % 2)) {
                $out .= $open ? '' : $part;
                continue;
            }
            [$bracket, $closing, $name] = $tags[$i];
            $restricted = (bool) preg_match('#^' . self::RESTRICTED . '$#', $name);
            $hides      = $restricted || (!\in_array($name, self::PUBLIC_PAIRS, true) && !\in_array($name, self::SINGLE, true)
                && (isset($paired[$bracket . $name]) || ($cut && $bracket === '{')));
            if ($hides) {
                if (!$closing) {
                    $open[] = $name;
                } elseif (($at = array_search($name, array_reverse($open, true), true)) !== false) {
                    array_splice($open, $at, 1);
                }
                $out .= ' ';
            } elseif (!$open) {
                // Square brackets without a partner are ordinary text.
                $out .= $bracket === '[' && !isset($paired[$bracket . $name]) ? $part : ' ';
            }
        }

        return $out;
    }

    /** @return string[] words of the query worth highlighting, longest first */
    private static function words(string $q): array
    {
        $words = array_unique(array_filter(explode(' ', $q), static fn (string $w): bool => mb_strlen($w) >= 2));
        usort($words, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return $words;
    }

    /** About $length characters of the plain text around the first hit. */
    public static function snippet(string $text, string $q, int $length = 180): string
    {
        if (mb_strlen($text) <= $length) {
            return $text;
        }
        $start = 0;
        foreach (self::words($q) as $word) {
            $pos = mb_stripos($text, $word);
            if ($pos !== false) {
                $start = max(0, $pos - intdiv($length, 3));
                break;
            }
        }

        return ($start > 0 ? '…' : '') . trim(mb_substr($text, $start, $length)) . ($start + $length < mb_strlen($text) ? '…' : '');
    }

    public static function escape(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Escapes $text and wraps the query words in <mark>. */
    public static function highlight(string $text, string $q): string
    {
        $words = self::words($q);
        $parts = $words
            ? preg_split('/(' . implode('|', array_map(static fn (string $w): string => preg_quote($w, '/'), $words)) . ')/iu', $text, -1, PREG_SPLIT_DELIM_CAPTURE)
            : false;
        if ($parts === false) {
            return self::escape($text);
        }
        $out = '';
        foreach ($parts as $i => $part) {
            $out .= $i % 2 ? '<mark>' . self::escape($part) . '</mark>' : self::escape($part);
        }

        return $out;
    }
}
