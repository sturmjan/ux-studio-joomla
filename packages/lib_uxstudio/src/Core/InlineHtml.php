<?php

namespace Ux1\UxStudio\Core;

\defined('_JEXEC') or die;

/**
 * The few inline tags a short piece of rich text (table cell, map popup) may contain. Nothing of the input is copied
 * verbatim: allowed tags are written again with checked attributes, other tags are dropped (their text stays, script and
 * style go with their content), text is escaped and open tags are closed. Running the result through again changes nothing.
 */
final class InlineHtml
{
    private const TAGS = [
        'a'      => ['href', 'title', 'target', 'rel'],
        'br'     => [],
        'strong' => [],
        'b'      => [],
        'em'     => [],
        'i'      => [],
        'span'   => ['class'],
        'img'    => ['src', 'alt', 'width', 'height'],
    ];

    private const VOID = ['br', 'img'];

    private const TAG = '~<!--.*?(?:-->|\z)|<(script|style)\b.*?(?:</\1\s*>|\z)|<(/?)([a-z][a-z0-9]*)((?:(?:\s|/)+[^\s"\'=<>`/]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?)*)\s*/?>~is';

    private const ATTRIBUTE = '~([^\s"\'=<>`/]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?~';

    /**
     * @param string[] $tags allowed tag names (subset of the known ones)
     */
    public static function sanitize(string $source, array $tags = ['a', 'br', 'strong', 'b', 'em', 'i', 'span', 'img']): string
    {
        $input = str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], mb_scrub($source, 'UTF-8'));
        $open  = [];
        $out   = '';
        $at    = 0;
        $ok    = preg_match_all(self::TAG, $input, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        if ($ok === false) {
            return self::text($input);
        }
        foreach ($found as $m) {
            [$whole, $offset] = $m[0];
            $out .= self::text(substr($input, $at, $offset - $at));
            $at   = $offset + \strlen($whole);
            $name = strtolower($m[3][0] ?? '');
            if ($name === '' || !\in_array($name, $tags, true) || !isset(self::TAGS[$name])) {
                continue;
            }
            if (($m[2][0] ?? '') === '/') {
                $depth = array_keys($open, $name, true);
                if ($depth) {
                    foreach (array_reverse(array_splice($open, end($depth))) as $closing) {
                        $out .= '</' . $closing . '>';
                    }
                }
                continue;
            }
            $tag  = self::openTag($name, $m[4][0] ?? '');
            $out .= $tag;
            if ($tag !== '' && !\in_array($name, self::VOID, true)) {
                $open[] = $name;
            }
        }
        $out .= self::text(substr($input, $at));
        foreach (array_reverse($open) as $closing) {
            $out .= '</' . $closing . '>';
        }

        return $out;
    }

    /** The text without tags, for labels. */
    public static function plain(string $source): string
    {
        $text = html_entity_decode((string) preg_replace(self::TAG, ' ', $source), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** http(s), mailto and tel addresses or an address on this site; anything else is ''. */
    public static function safeUrl(string $value, string $schemes = 'https?|mailto|tel'): string
    {
        $url     = trim($value);
        $compact = (string) preg_replace('/[\x00-\x20]/', '', $url);
        if ($compact === '' || str_starts_with($compact, '//') || str_contains($compact, '\\')) {
            return '';
        }
        if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', $compact, $m) && !preg_match('/^(?:' . $schemes . ')$/i', $m[1])) {
            return '';
        }

        return $url;
    }

    /** Entities the author typed stay; a lone "&" followed by a space stays readable in the editor. */
    private static function text(string $value): string
    {
        $value = (string) preg_replace('/&(?=[#a-z0-9])(?!(?:#[0-9]{1,7}|#x[0-9a-f]{1,6}|[a-z][a-z0-9]{1,31});)/i', '&amp;', $value);

        return str_replace(['<', '>'], ['&lt;', '&gt;'], $value);
    }

    private static function openTag(string $name, string $source): string
    {
        $found = [];
        preg_match_all(self::ATTRIBUTE, $source, $attributes, PREG_SET_ORDER);
        foreach ($attributes as $a) {
            $key = strtolower($a[1]);
            if (!\in_array($key, self::TAGS[$name], true) || isset($found[$key])) {
                continue;
            }
            // Decoded before the check, so an entity cannot hide a scheme.
            $raw   = ($a[2] ?? '') !== '' ? $a[2] : (($a[3] ?? '') !== '' ? $a[3] : ($a[4] ?? ''));
            $value = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $value = match ($key) {
                'href'            => self::safeUrl($value),
                'src'             => self::safeUrl($value, 'https?'),
                'target'          => $value === '_blank' ? $value : '',
                'rel'             => implode(' ', preg_grep('/^[a-z\-]+$/i', preg_split('/\s+/', $value) ?: []) ?: []),
                'class'           => implode(' ', preg_grep('/^[A-Za-z0-9_\-]+$/', preg_split('/\s+/', $value) ?: []) ?: []),
                'width', 'height' => preg_match('/^[0-9]{1,4}$/', $value) ? $value : '',
                default           => $value,
            };
            if ($value !== '' || $key === 'alt') {
                $found[$key] = $value;
            }
        }
        if ($name === 'img' && !isset($found['src'])) {
            return '';
        }
        if (($found['target'] ?? '') === '_blank' && !preg_match('/\bnoopener\b/', $found['rel'] ?? '')) {
            $found['rel'] = trim(($found['rel'] ?? '') . ' noopener');
        }
        $html = '<' . $name;
        foreach ($found as $key => $value) {
            $html .= ' ' . $key . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        }

        return $html . '>';
    }
}
