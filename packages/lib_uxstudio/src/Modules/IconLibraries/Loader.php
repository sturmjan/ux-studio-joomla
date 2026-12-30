<?php

namespace Ux1\UxStudio\Modules\IconLibraries;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;
use Joomla\Filesystem\Folder;
use Ux1\UxStudio\Core\ApiException;
use Ux1\UxStudio\Core\ModuleContext;

\defined('_JEXEC') or die;

/**
 * Whole library stylesheets, only for libraries the administrator asked for in the wizard. Local copies live in
 * media/uxstudio-icons/<library>-<version>/ and every file is verified against the catalogue.
 */
final class Loader
{
    private const BASE = 'media/uxstudio-icons';

    public function __construct(private ModuleContext $ctx)
    {
    }

    /** @return array{done:bool,libs:array<string,array{source:string}>,seen:array<string,string[]>} */
    public function choices(): array
    {
        $stored = $this->ctx->store()->get('choices');

        return [
            'done' => !empty($stored['done']),
            'libs' => \is_array($stored['libs'] ?? null) ? $stored['libs'] : [],
            'seen' => \is_array($stored['seen'] ?? null) ? $stored['seen'] : [],
        ];
    }

    /**
     * Libraries we load that now arrive from a place the administrator has not seen.
     *
     * @return string[]
     */
    public function newDuplicates(array $found): array
    {
        $choices = $this->choices();
        $new     = [];
        foreach (array_keys($choices['libs']) as $id) {
            if (array_diff((array) ($found[$id]['sources'] ?? []), (array) ($choices['seen'][$id] ?? []))) {
                $new[] = (string) $id;
            }
        }

        return $new;
    }

    /**
     * Stores the wizard answers. Only libraries to load whole are listed; each needs an explicit source and, when the
     * site already loads it, an explicit confirmation that a second copy is wanted.
     *
     * @param array<mixed> $libs      library id => {source: local|cdn}
     * @param string[]     $confirmed
     */
    public function save(array $libs, array $confirmed): void
    {
        $scan = (new Detector($this->ctx))->last();
        if ($scan === null) {
            throw new ApiException(Text::_('UXS_ICON_LIBRARIES_ERR_NO_SCAN'), 409, 'no_scan');
        }
        // An unread website would look like one without any library: nothing may be loaded on that basis.
        if ($libs && !Detector::readable($scan)) {
            throw new ApiException(Text::_('UXS_ICON_LIBRARIES_ERR_UNREADABLE'), 409, 'unreadable');
        }
        $clean = [];
        foreach ($libs as $id => $choice) {
            $id     = (string) $id;
            $source = \is_array($choice) ? (string) ($choice['source'] ?? '') : '';
            if (Catalog::full($id) === null || !\in_array($source, ['local', 'cdn'], true)) {
                throw new ApiException(Text::_('UXS_ICON_LIBRARIES_ERR_CHOICE'), 422, 'choose_source');
            }
            if (isset($scan['found'][$id]) && !\in_array($id, $confirmed, true)) {
                throw new ApiException(Text::_('UXS_ICON_LIBRARIES_ERR_DUPLICATE'), 409, 'duplicate');
            }
            if ($source === 'local') {
                $this->install($id);
            }
            $clean[$id] = ['source' => $source];
        }
        $seen = [];
        foreach (array_keys($clean) as $id) {
            $seen[$id] = array_values((array) ($scan['found'][$id]['sources'] ?? []));
        }
        $this->ctx->store()->set('choices', ['done' => true, 'libs' => $clean, 'seen' => $seen]);
    }

    /** Downloads the stylesheet and fonts, verifying each file. */
    public function install(string $library): void
    {
        $full = Catalog::full($library);
        if ($full === null) {
            throw new ApiException(Text::_('UXS_ICON_LIBRARIES_ERR_CHOICE'), 422, 'choose_source');
        }
        $dir = JPATH_ROOT . '/' . self::folder($library, $full);
        foreach ($full['files'] as $file) {
            // The list is ours; the check keeps anything but styles and fonts out of the media folder.
            if (!preg_match('#^[a-z0-9/_.\-]+\.(css|woff2)$#i', $file['path']) || str_contains($file['path'], '..')) {
                throw new ApiException(Text::_('UXS_ICON_LIBRARIES_ERR_INVALID'), 500, 'icon_invalid');
            }
            $target = $dir . '/' . $file['path'];
            if (is_file($target) && IconStore::verify((string) file_get_contents($target), $file['hash'])) {
                continue;
            }
            try {
                $response = $this->ctx->http()->get(Catalog::cdn_url($full, $file['path']), ['timeout' => 30, 'follow_redirects' => false, 'max_bytes' => 5242880]);
            } catch (\Throwable $e) {
                $response = ['status' => 0, 'body' => ''];
            }
            if ($response['status'] !== 200 || !IconStore::verify($response['body'], $file['hash'])) {
                throw new ApiException(Text::_('UXS_ICON_LIBRARIES_ERR_DOWNLOAD'), 502, 'icon_download');
            }
            if (!Folder::create(\dirname($target)) || file_put_contents($target, $response['body'], LOCK_EX) === false) {
                throw new ApiException(Text::_('UXS_ICON_LIBRARIES_ERR_WRITE'), 500, 'not_writable');
            }
        }
    }

    /** Fetches local libraries whose current version is not on disk yet (after a package update). */
    public function refresh(): void
    {
        foreach ($this->choices()['libs'] as $library => $choice) {
            $full = Catalog::full((string) $library);
            if ($full !== null && ($choice['source'] ?? '') === 'local' && !is_file(JPATH_ROOT . '/' . self::folder((string) $library, $full) . '/' . $full['css'])) {
                $this->install((string) $library);
            }
        }
    }

    /** Front end stylesheets of the chosen libraries. */
    public function enqueue(): void
    {
        $app = $this->ctx->app();
        $doc = $app->getDocument();
        if (!$doc instanceof \Joomla\CMS\Document\HtmlDocument || $app->getInput()->get(Detector::PARAM) !== null) {
            return;
        }
        $choices = $this->choices();
        if (!$choices['done']) {
            return;
        }
        $wa = $doc->getWebAssetManager();
        foreach ($choices['libs'] as $library => $choice) {
            $library = (string) $library;
            $full    = Catalog::full($library);
            if ($full === null) {
                continue;
            }
            $attributes = ['data-uxs-icons' => $library];
            if (($choice['source'] ?? '') === 'cdn') {
                foreach ($full['files'] as $file) {
                    if ($file['path'] === $full['css']) {
                        // Subresource integrity: the browser refuses a file that differs from the catalogue.
                        $attributes += ['integrity' => 'sha256-' . $file['hash'], 'crossorigin' => 'anonymous'];
                    }
                }
                $wa->registerAndUseStyle('uxs.icons.' . $library, Catalog::cdn_url($full, $full['css']), ['version' => false], $attributes);
                continue;
            }
            $path = $this->localStylesheet($library, $full);
            if ($path !== '') {
                $wa->registerAndUseStyle('uxs.icons.' . $library, $path, ['version' => substr(md5($path), 0, 8)], $attributes);
            }
        }
    }

    /**
     * The current local copy, or (until it is downloaded after an update) the newest older one. Without any copy nothing
     * is loaded: never fall back to the CDN without being asked.
     */
    private function localStylesheet(string $library, array $full): string
    {
        $path = self::folder($library, $full) . '/' . $full['css'];
        if (is_file(JPATH_ROOT . '/' . $path)) {
            return $path;
        }
        $found = glob(JPATH_ROOT . '/' . self::BASE . '/' . $library . '-*', GLOB_ONLYDIR) ?: [];
        natsort($found);
        foreach (array_reverse($found) as $dir) {
            $path = self::BASE . '/' . basename($dir) . '/' . $full['css'];
            if (is_file(JPATH_ROOT . '/' . $path)) {
                return $path;
            }
        }

        return '';
    }

    private static function folder(string $library, array $full): string
    {
        return self::BASE . '/' . $library . '-' . $full['version'];
    }
}
