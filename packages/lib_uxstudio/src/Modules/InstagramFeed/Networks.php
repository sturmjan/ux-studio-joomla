<?php

namespace Ux1\UxStudio\Modules\InstagramFeed;

\defined('_JEXEC') or die;

/**
 * Static facts per network. Sign-in kinds: Instagram and SIGNED (through UX1 Network app), BY_URL (a public address).
 */
final class Networks
{
    public const ALL    = ['instagram', 'facebook', 'youtube', 'pinterest', 'tiktok', 'linkedin'];
    public const SIGNED = ['facebook', 'tiktok', 'linkedin'];
    public const BY_URL = ['youtube', 'pinterest'];

    /** Product names are not translated. */
    public static function label(string $network): string
    {
        return ['instagram' => 'Instagram', 'facebook' => 'Facebook', 'youtube' => 'YouTube', 'pinterest' => 'Pinterest',
            'tiktok' => 'TikTok', 'linkedin' => 'LinkedIn'][$network] ?? 'Instagram';
    }

    /** Address of a #hashtag or @mention, '' where the network has no such page. */
    public static function tokenUrl(string $network, string $token): string
    {
        $name = rawurlencode(substr($token, 1));
        $tag  = ($token[0] ?? '') === '#';

        return match ($network) {
            'instagram' => $tag ? "https://www.instagram.com/explore/tags/{$name}/" : "https://www.instagram.com/{$name}/",
            'facebook'  => $tag ? "https://www.facebook.com/hashtag/{$name}" : '',
            'youtube'   => $tag ? "https://www.youtube.com/hashtag/{$name}" : "https://www.youtube.com/@{$name}",
            'tiktok'    => $tag ? "https://www.tiktok.com/tag/{$name}" : "https://www.tiktok.com/@{$name}",
            'linkedin'  => $tag ? "https://www.linkedin.com/feed/hashtag/{$name}/" : '',
            default     => '',
        };
    }

    /** Inner SVG of the network's line icon (24x24, stroked). */
    public static function iconPath(string $network): string
    {
        $paths = [
            'instagram' => '<rect x="2" y="2" width="20" height="20" rx="5"/><path d="M16 11.4a4 4 0 1 1-7.9 1.2 4 4 0 0 1 7.9-1.2Z"/><path d="M17.5 6.5h.01"/>',
            'facebook'  => '<path d="M18 2h-3a5 5 0 0 0-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 0 1 1-1h3Z"/>',
            'youtube'   => '<rect x="2" y="5" width="20" height="14" rx="4"/><path d="m10 9 5 3-5 3Z"/>',
            'pinterest' => '<circle cx="12" cy="12" r="10"/><path d="M8 21l3-12m-2 6c3 3 8 1 8-3a5 5 0 0 0-10-1c0 1 .3 2 1 2.5"/>',
            'tiktok'    => '<path d="M9 12a4 4 0 1 0 4 4V3a6 6 0 0 0 6 5"/>',
            'linkedin'  => '<path d="M16 8a6 6 0 0 1 6 6v7h-4v-7a2 2 0 0 0-4 0v7h-4v-7a6 6 0 0 1 6-6Z"/><rect x="2" y="9" width="4" height="12"/><circle cx="4" cy="4" r="2"/>',
        ];

        return $paths[$network] ?? $paths['instagram'];
    }
}
