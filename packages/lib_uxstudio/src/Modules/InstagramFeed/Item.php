<?php

namespace Ux1\UxStudio\Modules\InstagramFeed;

\defined('_JEXEC') or die;

/** Normalisation and validation of one raw Graph API post (untrusted data from UX1 Network app). Pure functions. */
final class Item
{
    public const TYPES = ['IMAGE', 'VIDEO', 'CAROUSEL_ALBUM'];

    /** Longest stored address (the column width); the CDN links of the networks are long. */
    public const MAX_URL = 2048;

    /** Other networks also have posts that are text only. */
    private const SOCIAL_TYPES = ['IMAGE', 'VIDEO', 'CAROUSEL_ALBUM', 'TEXT'];

    /** The only players that are ever framed. */
    private const EMBEDS = '#^https://(www\.youtube-nocookie\.com/embed/|www\.tiktok\.com/|www\.facebook\.com/plugins/video\.php\?)#';

    /**
     * One post of a YouTube, Pinterest, Facebook, TikTok or LinkedIn source (the shape of PublicFeeds) as a media row.
     * An address that is too long or not https is left out, the post itself is kept.
     *
     * @param array<string,mixed> $raw
     * @return array<string,mixed>|null
     */
    public static function fromSocial(string $source, array $raw): ?array
    {
        $id = \is_scalar($raw['id'] ?? null) ? (string) $raw['id'] : '';
        if (!preg_match('/^[A-Za-z0-9_:-]{1,64}$/', $id)) {
            return null;
        }
        $secure  = static function (mixed $v): string {
            $url = self::url($v);

            return str_starts_with(strtolower($url), 'https://') ? $url : '';
        };
        $embed   = $secure($raw['embed'] ?? '');
        $caption = self::text($raw['caption'] ?? '');
        $number  = static fn (mixed $v): ?int => is_numeric($v) && $v >= 0 ? (int) $v : null;

        return [
            'source_key'      => $source,
            'instagram_id'    => $id,
            'media_type'      => \in_array($raw['type'] ?? '', self::SOCIAL_TYPES, true) ? (string) $raw['type'] : 'IMAGE',
            'media_url'       => '',
            'thumbnail_url'   => $secure($raw['image'] ?? ''),
            'permalink'       => $secure($raw['permalink'] ?? ''),
            'embed_url'       => preg_match(self::EMBEDS, $embed) ? $embed : '',
            'title'           => mb_substr(trim(strip_tags(self::text($raw['title'] ?? ''))), 0, 500),
            'caption'         => $caption === '' ? null : $caption,
            'hashtags'        => self::hashtags($caption),
            'media_timestamp' => self::date((int) ($raw['time'] ?? 0)),
            'like_count'      => $number($raw['likes'] ?? null),
            'comments_count'  => $number($raw['comments'] ?? null),
            'view_count'      => $number($raw['views'] ?? null),
            'duration'        => $number($raw['duration'] ?? null),
        ];
    }

    /** A unix time as a UTC datetime, null for nothing or for a date no calendar should have to hold. */
    public static function date(int $time): ?string
    {
        return $time > 0 && $time < 4102444800 ? gmdate('Y-m-d H:i:s', $time) : null;
    }

    /**
     * @param array<string,mixed> $raw
     * @return array<string,mixed>|null null when the item is unusable
     */
    public static function normalize(array $raw): ?array
    {
        $id = (string) ($raw['id'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) {
            return null;
        }
        $type = strtoupper((string) ($raw['media_type'] ?? 'IMAGE'));
        if (!\in_array($type, self::TYPES, true)) {
            $type = 'IMAGE';
        }

        $mediaUrl = self::url($raw['media_url'] ?? '');
        $thumb    = self::url($raw['thumbnail_url'] ?? '');
        // An album without its own media_url: the cover is the first child.
        if ($mediaUrl === '' && $thumb === '' && \is_array($raw['children']['data'] ?? null)) {
            foreach ($raw['children']['data'] as $child) {
                if (\is_array($child)) {
                    $mediaUrl = self::url($child['media_url'] ?? '');
                    $thumb    = self::url($child['thumbnail_url'] ?? '');
                    if ($mediaUrl !== '' || $thumb !== '') {
                        break;
                    }
                }
            }
        }

        $permalink = self::url($raw['permalink'] ?? '');
        $caption   = self::text($raw['caption'] ?? '');

        $ts = null;
        if (!empty($raw['timestamp']) && \is_string($raw['timestamp'])) {
            $time = strtotime($raw['timestamp']);
            $ts   = $time ? self::date($time) : null;
        }

        return [
            'instagram_id'    => $id,
            'media_type'      => $type,
            'media_url'       => $mediaUrl,
            'thumbnail_url'   => $thumb,
            'permalink'       => $permalink,
            'caption'         => $caption === '' ? null : $caption,
            'hashtags'        => self::hashtags($caption),
            'media_timestamp' => $ts,
            'like_count'      => isset($raw['like_count']) && is_numeric($raw['like_count']) ? max(0, (int) $raw['like_count']) : null,
            'comments_count'  => isset($raw['comments_count']) && is_numeric($raw['comments_count']) ? max(0, (int) $raw['comments_count']) : null,
        ];
    }

    /** URL of the picture to keep for a post: videos use their thumbnail (the video itself is never downloaded). */
    public static function imageUrl(array $row): string
    {
        if ($row['media_type'] === 'VIDEO') {
            return (string) $row['thumbnail_url'];
        }

        return (string) ($row['media_url'] !== '' ? $row['media_url'] : $row['thumbnail_url']);
    }

    /** Only http(s) links of a sane length; anything else (javascript:, data:, relative) becomes ''. */
    public static function url(mixed $value): string
    {
        $url = \is_string($value) ? trim($value) : '';
        if ($url === '' || \strlen($url) > self::MAX_URL || preg_match('/[\x00-\x20\x7f"<>\\\\]/', $url)) {
            return '';
        }

        return preg_match('#^https?://[^/]+#i', $url) ? $url : '';
    }

    public static function text(mixed $value): string
    {
        $text = \is_string($value) ? $value : '';
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);

        return mb_substr($text, 0, 2500);
    }

    /** @return string[] lower-case hashtags without the hash sign, unique, in order of appearance */
    public static function hashtags(string $caption): array
    {
        if ($caption === '' || !preg_match_all('/#([\p{L}\p{N}_]{1,100})/u', $caption, $m)) {
            return [];
        }

        return array_values(array_unique(array_map('mb_strtolower', $m[1])));
    }

    /**
     * Comma / space separated user input to a clean list of lower-case tags.
     *
     * @return string[]
     */
    public static function tagList(string $raw): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/u', $raw) ?: [] as $tag) {
            $tag = mb_strtolower(ltrim(trim($tag), '#'));
            if ($tag !== '' && preg_match('/^[\p{L}\p{N}_]{1,100}$/u', $tag)) {
                $out[] = $tag;
            }
        }

        return array_values(array_unique($out));
    }
}
