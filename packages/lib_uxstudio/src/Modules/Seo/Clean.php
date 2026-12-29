<?php

namespace Ux1\UxStudio\Modules\Seo;

\defined('_JEXEC') or die;

/**
 * Sanitisers of per-object values. Template variables (%name%) survive, markup never does.
 */
final class Clean
{
    /** One line of plain text. */
    public static function line(mixed $value, int $max = 1000): string
    {
        if (!\is_scalar($value)) {
            return '';
        }
        $value = (string) $value;
        if (!mb_check_encoding($value, 'UTF-8')) {
            return '';
        }
        $value = strip_tags($value);
        $value = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value);
        $value = trim((string) preg_replace('/\s{2,}/u', ' ', $value));

        return mb_substr($value, 0, $max);
    }

    /** Absolute http(s) address or ''. */
    public static function url(mixed $value): string
    {
        $value = \is_scalar($value) ? trim((string) $value) : '';

        return preg_match('#^https?://[^\s<>"\'\\\\]+$#i', $value) && \strlen($value) <= 2000 ? $value : '';
    }

    /** Value of a media field: a file below images/ (with Joomla's #joomlaImage suffix) or an http(s) address. */
    public static function media(mixed $value): string
    {
        $value = \is_scalar($value) ? trim((string) $value) : '';
        if ($value === '' || \strlen($value) > 1000) {
            return '';
        }
        if (preg_match('#^https?://#i', $value)) {
            return self::url($value);
        }
        $path = explode('#', $value, 2)[0];
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $value) || str_contains($path, '..') || str_starts_with($path, '/') || preg_match('/[<>"\x00-\x1F]/', $value)) {
            return '';
        }

        return $value;
    }

    /**
     * Robots directives; only values that differ from "inherit" are returned.
     *
     * @return array<string,bool|int|string>
     */
    public static function robots(mixed $value): array
    {
        $out = [];
        if (!\is_array($value)) {
            return $out;
        }
        foreach (['index', 'follow'] as $key) {
            if (isset($value[$key]) && $value[$key] !== '') {
                $out[$key] = filter_var($value[$key], FILTER_VALIDATE_BOOLEAN);
            }
        }
        foreach (['noarchive', 'noimageindex', 'nosnippet'] as $key) {
            if (!empty($value[$key]) && filter_var($value[$key], FILTER_VALIDATE_BOOLEAN)) {
                $out[$key] = true;
            }
        }
        foreach (['max_snippet', 'max_video_preview'] as $key) {
            if (isset($value[$key]) && is_numeric($value[$key])) {
                $out[$key] = max(-1, (int) $value[$key]);
            }
        }
        if (isset($value['max_image_preview']) && \in_array($value['max_image_preview'], ['none', 'standard', 'large'], true)) {
            $out['max_image_preview'] = $value['max_image_preview'];
        }

        return $out;
    }

    /** Joomla's native robots value ("noindex, follow") to the robots shape. */
    public static function nativeRobots(mixed $value): array
    {
        $value = strtolower(\is_scalar($value) ? (string) $value : '');
        if (trim($value) === '') {
            return [];
        }

        return ['index' => !str_contains($value, 'noindex'), 'follow' => !str_contains($value, 'nofollow')];
    }

    /** @return string[] */
    public static function keywords(mixed $value): array
    {
        $list = \is_string($value) ? explode(',', $value) : (array) $value;
        $list = array_filter(array_map(static fn ($k): string => self::line($k, 100), $list), 'strlen');

        return \array_slice(array_values(array_unique($list)), 0, 20);
    }

    /**
     * The stored row of one object (same shape as the WordPress edition). Empty / inherited values are dropped.
     *
     * @return array<string,mixed>
     */
    public static function row(array $data): array
    {
        $out = [];
        foreach (['title' => 300, 'description' => 600, 'breadcrumb' => 200] as $key => $max) {
            $value = self::line($data[$key] ?? '', $max);
            if ($value !== '') {
                $out[$key] = $value;
            }
        }
        $canonical = self::url($data['canonical'] ?? '');
        if ($canonical !== '') {
            $out['canonical'] = $canonical;
        }
        $robots = self::robots($data['robots'] ?? []);
        if ($robots) {
            $out['robots'] = $robots;
        }
        $keywords = self::keywords($data['keywords'] ?? []);
        if ($keywords) {
            $out['keywords'] = $keywords;
        }
        if (isset($data['score']) && is_numeric($data['score']) && (int) $data['score'] > 0) {
            $out['score'] = min(100, (int) $data['score']);
        }
        foreach (['og', 'x'] as $network) {
            $in    = (array) ($data[$network] ?? []);
            $clean = array_filter([
                'title'       => self::line($in['title'] ?? '', 300),
                'description' => self::line($in['description'] ?? '', 600),
                'image_url'   => self::media($in['image_url'] ?? ''),
            ], 'strlen');
            if ($network === 'x') {
                if (isset($in['card']) && \in_array($in['card'], ['summary', 'summary_large_image'], true)) {
                    $clean['card'] = $in['card'];
                }
                if (isset($in['use_og']) && !filter_var($in['use_og'], FILTER_VALIDATE_BOOLEAN)) {
                    $clean['use_og'] = false;
                }
            }
            if ($clean) {
                $out[$network] = $clean;
            }
        }

        return $out;
    }
}
