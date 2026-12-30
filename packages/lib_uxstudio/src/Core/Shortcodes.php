<?php

namespace Ux1\UxStudio\Core;

\defined('_JEXEC') or die;

/**
 * Replaces shortcodes in HTML content where they are text: never inside a tag (attribute values), a comment or
 * <pre>, <code>, <script>, <style> and <textarea>, so examples and attributes stay as written.
 */
final class Shortcodes
{
    private const PROTECTED = '(?:<(pre|code|script|style|textarea)\\b[^>]*+>.*?</\\1\\s*+>|<!--.*?-->|<(?!p>)[a-z/!](?>"[^"]*+"|\'[^\']*+\'|[^\'">]++)*+>)(*SKIP)(*F)';

    /**
     * @param string $pattern regular expression body without delimiters; its groups are numbered from 2
     * @param callable(array<int,string>):string $replace receives [0 => match, 1 => its first group, ...]
     */
    public static function replace(string $html, string $pattern, callable $replace): string
    {
        $out = preg_replace_callback(
            '~' . self::PROTECTED . '|(?:' . $pattern . ')~is',
            static function (array $m) use ($replace): string {
                array_splice($m, 1, 1); // the group of the protected alternative

                return $replace($m);
            },
            $html
        );

        return $out ?? $html;
    }

    /**
     * A shortcode usually sits alone in a paragraph: the <p> around a block element is dropped, a single opening or
     * closing tag (the paragraph has other content) is kept.
     */
    public static function block(string $html, string $open, string $close): string
    {
        return $open !== '' && $close !== '' ? $html : $open . $html . $close;
    }
}
