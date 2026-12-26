<?php

namespace Ux1\UxStudio\Modules\Seo;

use Joomla\CMS\Uri\Uri;
use Ux1\UxStudio\Core\ApiException;
use Ux1\UxStudio\Core\HtaccessBlock;

\defined('_JEXEC') or die;

/**
 * Joomla's robots.txt is a physical file the site owner may edit, so only a marked block is written, after a backup
 * into the protected log folder.
 */
final class RobotsFile
{
    public const BEGIN = '# BEGIN UX1 Studio SEO';

    public const END = '# END UX1 Studio SEO';

    public function __construct(private string $file, private string $backupDir)
    {
    }

    public static function site(): self
    {
        return new self(JPATH_ROOT . '/robots.txt', JPATH_ADMINISTRATOR . '/logs/uxs-robots-backup');
    }

    public function content(): string
    {
        return is_file($this->file) ? (string) file_get_contents($this->file, false, null, 0, 262144) : '';
    }

    /** Lines of the block without the markers. */
    public function block(): string
    {
        $inside = false;
        $out    = [];
        foreach (preg_split('/\R/', $this->content()) ?: [] as $line) {
            if (trim($line) === self::BEGIN) {
                $inside = true;
            } elseif (trim($line) === self::END) {
                $inside = false;
            } elseif ($inside) {
                $out[] = $line;
            }
        }

        return implode("\n", $out);
    }

    /** Only robots.txt directives and comments are accepted. */
    public static function validate(string $rules): string
    {
        if (\strlen($rules) > 8000) {
            throw new ApiException('The rules are too long.', 422, 'invalid_value');
        }
        $lines = [];
        foreach (preg_split('/\R/', $rules) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && !preg_match('/^(#|(user-agent|allow|disallow|sitemap|crawl-delay|clean-param)\s*:)[^\x00-\x1F]*$/i', $line)) {
                throw new ApiException('Unknown line in robots.txt rules: ' . mb_substr($line, 0, 80), 422, 'invalid_value');
            }
            if ($line === self::BEGIN || $line === self::END) {
                continue;
            }
            $lines[] = $line;
        }

        return trim(implode("\n", $lines));
    }

    /** Writes (or with '' removes) the block; everything else in the file stays byte for byte. */
    public function write(string $rules): void
    {
        $rules = self::validate($rules);
        $old   = $this->content();
        $eol   = str_contains($old, "\r\n") ? "\r\n" : "\n";
        try {
            $rest = HtaccessBlock::strip($old, self::BEGIN, self::END);
            if ($old !== '') {
                HtaccessBlock::backup($old, $this->backupDir, 'robots');
            }
        } catch (\RuntimeException $e) {
            throw new ApiException($e->getMessage(), 409, 'robots_damaged');
        }
        $new = rtrim($rest, "\r\n");
        if ($rules !== '') {
            $new .= ($new !== '' ? $eol . $eol : '') . self::BEGIN . $eol . str_replace("\n", $eol, $rules) . $eol . self::END;
        }
        $new .= $eol;
        if ($new !== $old && !HtaccessBlock::write($this->file, $new)) {
            throw new ApiException('robots.txt cannot be written.', 500, 'robots_unwritable');
        }
    }

    /** Installed in a subfolder: crawlers read only the robots.txt of the domain root. */
    public static function inSubfolder(): bool
    {
        return trim((string) Uri::root(true), '/') !== '';
    }
}
