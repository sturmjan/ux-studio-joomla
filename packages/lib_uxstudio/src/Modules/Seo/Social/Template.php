<?php

namespace Ux1\UxStudio\Modules\Seo\Social;

\defined('_JEXEC') or die;

/**
 * Draws a 1200x630 sharing image with GD (port of the WordPress edition). Layouts: crop (the picture only), photo (title
 * over the picture), strip (picture above, band with the title), split (colour panel beside the picture), plain.
 */
final class Template
{
    public const LAYOUTS = ['crop', 'photo', 'strip', 'split', 'plain'];

    public const WIDTH = 1200;

    public const HEIGHT = 630;

    private const MAX_PIXELS = 50000000;

    private const MAX_BYTES = 307200;

    private const FONTS = [
        '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf', '/usr/share/fonts/dejavu/DejaVuSans-Bold.ttf',
        '/usr/share/fonts/dejavu-sans-fonts/DejaVuSans-Bold.ttf', '/usr/share/fonts/TTF/DejaVuSans-Bold.ttf',
        '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf', '/usr/share/fonts/liberation-sans/LiberationSans-Bold.ttf',
        '/Library/Fonts/Arial Bold.ttf', 'C:/Windows/Fonts/arialbd.ttf',
    ];

    public static function hasGd(): bool
    {
        return \function_exists('imagecreatetruecolor') && \function_exists('imagejpeg');
    }

    /** TTF/OTF chosen in the settings (below the site root), else a common font of the server, else ''. */
    public static function font(string $own = ''): string
    {
        if (!\function_exists('imagettftext')) {
            return '';
        }
        if ($own !== '' && preg_match('/\.(ttf|otf)$/i', $own)) {
            $root = realpath(JPATH_ROOT);
            $file = realpath(JPATH_ROOT . '/' . ltrim($own, '/'));
            if ($root && $file && str_starts_with($file, $root . DIRECTORY_SEPARATOR)) {
                return $file;
            }
        }
        foreach (self::FONTS as $candidate) {
            if (@is_file($candidate)) {
                return $candidate;
            }
        }

        return '';
    }

    private static function load(string $path): ?\GdImage
    {
        $info = $path !== '' && is_file($path) ? @getimagesize($path) : false;
        if (!$info || $info[0] * $info[1] > self::MAX_PIXELS || !self::fitsMemory($info[0] * $info[1])) {
            return null;
        }
        $decoder = ['image/jpeg' => 'imagecreatefromjpeg', 'image/png' => 'imagecreatefrompng', 'image/gif' => 'imagecreatefromgif', 'image/webp' => 'imagecreatefromwebp', 'image/avif' => 'imagecreatefromavif'][$info['mime']] ?? '';
        $image   = $decoder !== '' && \function_exists($decoder) ? @$decoder($path) : false;
        if (!$image) {
            return null;
        }
        if ($info['mime'] === 'image/jpeg' && \function_exists('exif_read_data')) {
            $angle = [3 => 180, 6 => -90, 8 => 90][(int) (@exif_read_data($path)['Orientation'] ?? 0)] ?? 0;
            if ($angle !== 0) {
                $image = imagerotate($image, $angle, 0) ?: $image;
            }
        }

        return $image;
    }

    private static function fitsMemory(int $pixels): bool
    {
        $raw   = trim((string) \ini_get('memory_limit'));
        $limit = (int) $raw;
        $limit *= ['G' => 1073741824, 'M' => 1048576, 'K' => 1024][strtoupper(substr($raw, -1))] ?? 1;

        return $limit <= 0 || $pixels * 5 + 16 * 1048576 < $limit - memory_get_usage(true);
    }

    public static function color(\GdImage $image, string $hex, int $alpha = 0): int
    {
        $hex = preg_match('/^#[0-9a-f]{6}$/i', $hex) ? $hex : '#1f2937';

        return (int) imagecolorallocatealpha($image, hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2)), $alpha);
    }

    /** Largest centred area of the target ratio. @return int[] x, y, width, height */
    public static function coverRect(int $sw, int $sh, int $tw, int $th): array
    {
        if ($sw * $th > $sh * $tw) {
            $h = $sh;
            $w = max(1, (int) round($sh * $tw / $th));
        } else {
            $w = $sw;
            $h = max(1, (int) round($sw * $th / $tw));
        }

        return [intdiv($sw - $w, 2), intdiv($sh - $h, 2), $w, $h];
    }

    /**
     * Text broken into lines no wider than $width; a word wider by itself is broken by characters.
     *
     * @return string[]
     */
    public static function wrap(string $text, int $width, callable $measure): array
    {
        $lines = [];
        $line  = '';
        foreach (preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $try = $line === '' ? $word : $line . ' ' . $word;
            if ($measure($try) <= $width) {
                $line = $try;
                continue;
            }
            if ($line !== '') {
                $lines[] = $line;
            }
            while ($measure($word) > $width && mb_strlen($word) > 1) {
                $cut = mb_strlen($word) - 1;
                while ($cut > 1 && $measure(mb_substr($word, 0, $cut)) > $width) {
                    --$cut;
                }
                $lines[] = mb_substr($word, 0, $cut);
                $word    = mb_substr($word, $cut);
            }
            $line = $word;
        }
        if ($line !== '') {
            $lines[] = $line;
        }

        return $lines;
    }

    /** Largest size at which the text fits the box; at the smallest one it is shortened. @return array{0:int,1:string[],2:int} */
    private static function fit(string $text, string $font, int $width, int $height, int $max, int $min, int $maxLines = 4): array
    {
        $size = $max;
        while (true) {
            $measure = static function (string $s) use ($font, $size): int {
                $box = imagettfbbox($size, 0, $font, $s);

                return $box ? (int) abs($box[2] - $box[0]) : 0;
            };
            $lines      = self::wrap($text, $width, $measure);
            $lineHeight = (int) round($size * 1.45);
            $allowed    = max(1, min($maxLines, intdiv($height, $lineHeight)));
            if (\count($lines) <= $allowed) {
                return [$size, $lines, $lineHeight];
            }
            if ($size <= $min) {
                break;
            }
            $size = max($min, $size - 4);
        }
        $lines = \array_slice($lines, 0, $allowed);
        $last  = $lines[$allowed - 1];
        while ($last !== '' && $measure($last . '…') > $width) {
            $last = mb_substr($last, 0, -1);
        }
        $lines[$allowed - 1] = rtrim($last) . '…';

        return [$size, $lines, $lineHeight];
    }

    /**
     * @param array{layout:string,title:string,site:string,bg:string,fg:string,accent:string,overlay:int,logo:string,photo:string,font:string} $s
     */
    public static function render(array $s): ?\GdImage
    {
        if (!self::hasGd()) {
            return null;
        }
        $layout = \in_array($s['layout'], self::LAYOUTS, true) ? $s['layout'] : 'crop';
        $source = self::load($s['photo']);
        if (!$source && $layout === 'crop') {
            return null;
        }
        if (!$source) {
            $layout = 'plain';
        }
        if ($layout !== 'crop' && $s['font'] === '') {
            return null;
        }
        [$w, $h] = [self::WIDTH, self::HEIGHT];
        $image = imagecreatetruecolor($w, $h);
        imagefill($image, 0, 0, self::color($image, $layout === 'crop' ? '#ffffff' : $s['bg']));
        imagealphablending($image, true);

        $areaX = $layout === 'split' ? intdiv($w, 2) : 0;
        $areaW = $w - $areaX;
        $areaH = $layout === 'strip' ? (int) round($h * 0.62) : $h;
        if ($source && $layout !== 'plain') {
            [$x, $y, $cw, $ch] = self::coverRect(imagesx($source), imagesy($source), $areaW, $areaH);
            imagecopyresampled($image, $source, $areaX, 0, $x, $y, $areaW, $areaH, $cw, $ch);
        }
        unset($source);
        if ($layout === 'crop') {
            return $image;
        }

        $pad     = 64;
        $overlay = max(0, min(100, $s['overlay']));
        if ($layout === 'photo' && $overlay > 0) {
            // Darker towards the bottom, where the title is.
            for ($y = 0; $y < $h; $y++) {
                $strength = $overlay / 100 * (0.25 + 0.75 * ($y / $h));
                imageline($image, 0, $y, $w, $y, self::color($image, $s['bg'], 127 - (int) round(127 * $strength)));
            }
        }
        if ($layout === 'photo') {
            $box = [$pad, (int) round($h * 0.35), $w - 2 * $pad, (int) round($h * 0.65) - $pad];
        } elseif ($layout === 'strip') {
            imagefilledrectangle($image, 0, $areaH, $w, $areaH + 8, self::color($image, $s['accent']));
            $box = [$pad, $areaH + 24, $w - 2 * $pad, $h - $areaH - 40];
        } elseif ($layout === 'split') {
            $box = [$pad, 130, $areaX - 2 * $pad, $h - 200];
        } else {
            imagefilledrectangle($image, 0, $h - 16, $w, $h, self::color($image, $s['accent']));
            $box = [$pad + 16, 130, $w - 2 * ($pad + 16), $h - 220];
        }

        $logo = self::load($s['logo']);
        if ($logo) {
            [$maxW, $maxH] = $layout === 'strip' ? [160, $box[3] - 16] : [260, 80];
            $scale = min(1, $maxW / imagesx($logo), $maxH / imagesy($logo));
            $lw    = max(1, (int) round(imagesx($logo) * $scale));
            $lh    = max(1, (int) round(imagesy($logo) * $scale));
            imagecopyresampled($image, $logo, $layout === 'strip' ? $pad : $box[0], $layout === 'strip' ? $box[1] + 8 : 40, 0, 0, $lw, $lh, imagesx($logo), imagesy($logo));
            if ($layout === 'strip') {
                $box[0] += $lw + 32;
                $box[2] -= $lw + 32;
            }
        }

        $fg       = self::color($image, $s['fg']);
        $siteRoom = $s['site'] !== '' ? 44 : 0;
        [$size, $lines, $lineHeight] = self::fit($s['title'], $s['font'], $box[2], $box[3] - $siteRoom, $layout === 'strip' ? 46 : 68, $layout === 'strip' ? 26 : 32);
        $block = \count($lines) * $lineHeight + $siteRoom;
        $y     = $layout === 'photo' ? $box[1] + $box[3] - $block : $box[1] + max(0, intdiv($box[3] - $block, 2));
        $text  = static function (string $line, int $size, int $baseline) use ($image, $s, $box, $fg, $layout): void {
            $x = $box[0];
            if ($layout === 'plain' && ($dim = imagettfbbox($size, 0, $s['font'], $line))) {
                $x += max(0, intdiv($box[2] - (int) abs($dim[2] - $dim[0]), 2));
            }
            imagettftext($image, $size, 0, $x, $baseline, $fg, $s['font'], $line);
        };
        foreach ($lines as $line) {
            $text($line, $size, $y + (int) round($size * 1.1));
            $y += $lineHeight;
        }
        if ($s['site'] !== '') {
            [$siteSize, $siteLines] = self::fit($s['site'], $s['font'], $box[2], 40, 24, 18, 1);
            $text($siteLines[0], $siteSize, $y + 34);
        }

        return $image;
    }

    /** JPEG, lowered in quality until it is under 300 KB. */
    public static function jpeg(\GdImage $image): string
    {
        $data = '';
        foreach ([86, 78, 70, 60, 50] as $quality) {
            ob_start();
            imagejpeg($image, null, $quality);
            $data = (string) ob_get_clean();
            if (\strlen($data) <= self::MAX_BYTES) {
                break;
            }
        }

        return $data;
    }
}
