<?php

namespace Ux1\UxStudio\Modules\InstagramFeed;

use Joomla\CMS\Uri\Uri;

\defined('_JEXEC') or die;

/**
 * Local copies of the post images (the CDN links of the networks expire and would leak the visitor's IP). Only real
 * images are kept: the bytes are sniffed, the file name and extension are generated here and never come from the remote
 * side, so nothing executable can land in the folder.
 *
 * The cache lives in media/uxstudio-social/, outside the media library, so no article can come to depend on a file that
 * a clean-up later removes. Copies made by earlier versions stay in images/uxstudio-instagram/: they are still shown,
 * but never deleted (an administrator may have used them elsewhere).
 *
 * One instance is one download budget, shared by all sources of a synchronisation.
 */
final class ImageCache
{
    public const DIR        = 'media/uxstudio-social';
    public const LEGACY_DIR = 'images/uxstudio-instagram';

    /** Longest accepted image in bytes. */
    private const MAX_BYTES = 8388608;

    /** Images downloaded in one synchronisation (the rest is picked up by the next one). */
    private const MAX_DOWNLOADS = 40;

    /** The cache stops growing here. */
    private const MAX_TOTAL = 419430400;

    private const EXT = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];

    private int $left = self::MAX_DOWNLOADS;

    private ?int $total = null;

    private bool $full = false;

    public function __construct(private Net $net, private int $maxTotal = self::MAX_TOTAL)
    {
    }

    /** True when an image was turned down because the cache reached its size limit. */
    public function isFull(): bool
    {
        return $this->full;
    }

    public static function dir(): string
    {
        return JPATH_ROOT . '/' . self::DIR;
    }

    /** True for a file name this class could have generated. */
    public static function isValidName(string $file): bool
    {
        return (bool) preg_match('/^ig-[a-f0-9]{20}\.(jpg|png|webp|gif)$/', $file);
    }

    private static function folder(string $file): string
    {
        if (!self::isValidName($file)) {
            return '';
        }
        foreach ([self::DIR, self::LEGACY_DIR] as $dir) {
            if (is_file(JPATH_ROOT . '/' . $dir . '/' . $file)) {
                return $dir;
            }
        }

        return '';
    }

    /** Public URL of a stored copy, '' when there is none. */
    public static function url(string $file): string
    {
        $dir = self::folder($file);

        return $dir === '' ? '' : Uri::root(true) . '/' . $dir . '/' . $file;
    }

    public static function exists(string $file): bool
    {
        return self::folder($file) !== '';
    }

    public function exhausted(): bool
    {
        return $this->left <= 0;
    }

    /**
     * Downloads $url and stores it under a name derived from $key. Returns the file name, '' when the image could not be
     * fetched, is not an image, the budget is used up or the cache is full (see isFull()).
     */
    public function store(string $key, string $url): string
    {
        if ($this->left <= 0 || !preg_match('#^https://#i', $url)) {
            return '';
        }
        $this->total ??= array_sum(array_map(static fn (string $f): int => (int) @filesize($f), glob(self::dir() . '/ig-*') ?: []));
        if ($this->total >= $this->maxTotal) {
            $this->full = true;

            return '';
        }
        --$this->left;
        try {
            $res = $this->net->page($url, ['Accept' => 'image/*'], self::MAX_BYTES);
        } catch (\Throwable $e) {
            return '';
        }
        if ($res['status'] !== 200 || \strlen($res['body']) < 100) {
            return '';
        }
        $info = @getimagesizefromstring($res['body']);
        $ext  = \is_array($info) ? (self::EXT[(string) ($info['mime'] ?? '')] ?? '') : '';
        if ($ext === '' || (int) $info[0] < 1 || (int) $info[1] < 1) {
            return '';
        }

        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return '';
        }
        if (!is_file($dir . '/index.html')) {
            @file_put_contents($dir . '/index.html', '<!DOCTYPE html><title></title>');
        }
        $name = 'ig-' . substr(sha1($key), 0, 20) . '.' . $ext;
        if (@file_put_contents($dir . '/' . $name, $res['body'], LOCK_EX) === false) {
            return '';
        }
        $this->total += \strlen($res['body']);

        return $name;
    }

    /** Deletes a copy of the cache (and the .webp / .avif siblings of an image optimiser). Never anything in images/. */
    public static function remove(string $file): void
    {
        if (!self::isValidName($file)) {
            return;
        }
        foreach (['', '.webp', '.avif'] as $suffix) {
            $path = self::dir() . '/' . $file . $suffix;
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    /**
     * Deletes files of the cache that nothing refers to any more. Only call it while holding the synchronisation lock.
     *
     * @param string[] $keep
     */
    public static function prune(array $keep): void
    {
        $keep = array_flip($keep);
        foreach (glob(self::dir() . '/ig-*') ?: [] as $path) {
            $base = (string) preg_replace('/\.(webp|avif)$/', '', basename($path));
            if (self::isValidName($base) && !isset($keep[$base])) {
                @unlink($path);
            }
        }
    }
}
