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

    public static function cleanQuery(mixed $q): string
    {
        if (!\is_string($q) || !mb_check_encoding($q, 'UTF-8')) {
            return '';
        }
        $q = trim((string) preg_replace('/[\s\p{C}]+/u', ' ', strip_tags($q)));

        return mb_substr($q, 0, self::MAX_QUERY);
    }

    /**
     * Plain text of article HTML. Comments, scripts, content plugin tags and everything inside restriction-like tags
     * are removed (without a closing tag: the rest of the text).
     */
    public static function clean(string $html): string
    {
        $html = (string) preg_replace('#<!--.*?(?:-->|\z)#s', ' ', $html);
        $html = (string) preg_replace('#<(script|style|template|noscript)\b[^>]*>.*?(?:</\1\s*>|\z)#is', ' ', $html);
        foreach ([['\{', '\}'], ['\[', '\]']] as [$o, $c]) {
            $html = (string) preg_replace('#' . $o . '(' . self::RESTRICTED . ')(?=[\s=:|' . $c . '])[^' . $o . $c . ']*' . $c . '.*?(?:' . $o . '/\1\s*' . $c . '|\z)#is', ' ', $html);
        }
        $html = (string) preg_replace('#\{/?[a-z][a-z0-9_-]*(?:[\s=:|][^{}]*)?\}#i', ' ', $html);
        $html = (string) preg_replace('#<br\s*/?>|</(?:t[dh]|tr|p|li|h[1-6]|div|section|article|ul|ol|table|blockquote|figcaption|dt|dd)\s*>#i', ' $0', $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $text));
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
