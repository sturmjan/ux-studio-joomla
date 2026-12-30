<?php

namespace Ux1\UxStudio\Modules\IconLibraries;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;
use Joomla\Event\Event;
use Ux1\UxStudio\Core\ApiException;
use Ux1\UxStudio\Core\ApiRequest;
use Ux1\UxStudio\Core\BaseModule;
use Ux1\UxStudio\Core\Hooks;
use Ux1\UxStudio\Core\ModuleContext;

\defined('_JEXEC') or die;

/**
 * Icons. By default the site loads no library at all: the icons in use are stored locally and printed as inline SVG
 * ({uxsicon lucide:house} in content, Icons::render() in templates). Loading a whole library is a choice made in the
 * wizard (Loader).
 */
final class Module extends BaseModule
{
    private const CDN_HOST = 'https://cdn.jsdelivr.net';

    public function boot(ModuleContext $ctx): void
    {
        if ($ctx->isSite()) {
            $ctx->on('onContentPrepare', [$this, 'shortcode']);
            $ctx->on('onBeforeCompileHead', [$this, 'enqueue']);
        }
        // A shortcode typed by hand: the icon is fetched when the content is saved, never when a visitor reads it.
        $ctx->on('onContentAfterSave', [$this, 'collect']);

        Hooks::add('csp.sources', function (array $sources) use ($ctx): array {
            if ($ctx->isAdmin()) {
                $sources['img-src'][] = self::CDN_HOST; // previews of the icon search
            }
            try {
                foreach ((new Loader($ctx))->choices()['libs'] as $choice) {
                    if (($choice['source'] ?? '') === 'cdn') {
                        $sources['style-src'][] = self::CDN_HOST;
                        $sources['font-src'][]  = self::CDN_HOST;
                        break;
                    }
                }
            } catch (\Throwable $e) {
                // No storage yet.
            }

            return $sources;
        });
    }

    public function enqueue(Event $event): void
    {
        try {
            (new Loader($this->ctx()))->enqueue();
        } catch (\Throwable $e) {
            \Joomla\CMS\Log\Log::add('icons: ' . $e->getMessage(), \Joomla\CMS\Log\Log::ERROR, 'uxstudio');
        }
    }

    /** {uxsicon lucide:house size=24 color=#000000 label="Home" class=x} */
    public function shortcode(Event $event): void
    {
        $context = (string) ($event->getArgument('context') ?? $event->getArgument(0) ?? '');
        $item    = $event->getArgument('subject') ?? $event->getArgument(1);
        if ($context === 'com_finder.indexer' || !\is_object($item)) {
            return;
        }
        foreach (['text', 'introtext', 'fulltext'] as $prop) {
            if (!isset($item->$prop) || !\is_string($item->$prop) || stripos($item->$prop, '{uxsicon') === false) {
                continue;
            }
            $item->$prop = (string) preg_replace_callback(
                '#\{uxsicon\s+([a-z\-]+:[a-z0-9_\-]+)([^{}]{0,500})\}#i',
                static fn (array $m): string => Icons::render(strtolower($m[1]), self::attributes($m[2])),
                $item->$prop
            );
        }
    }

    public function collect(Event $event): void
    {
        $item = $event->getArgument('subject') ?? $event->getArgument(1);
        $user = $this->ctx()->app()->getIdentity();
        if (!\is_object($item) || !$user || !$user->authorise('core.create', 'com_media')) {
            return;
        }
        $text = '';
        foreach (['introtext', 'fulltext', 'content', 'description'] as $prop) {
            $text .= isset($item->$prop) && \is_string($item->$prop) ? ' ' . $item->$prop : '';
        }
        if (stripos($text, '{uxsicon') === false || !preg_match_all('#\{uxsicon\s+([a-z\-]+:[a-z0-9_\-]+)#i', $text, $m)) {
            return;
        }
        try {
            $store = new IconStore($this->ctx()->db());
            // The limit applies to what is missing, so every save gets further.
            foreach (\array_slice(array_diff(array_unique(array_map('strtolower', $m[1])), $store->refs()), 0, 20) as $ref) {
                if (Catalog::has($ref)) {
                    $store->add($ref);
                }
            }
        } catch (\Throwable $e) {
            // Saving the content must never fail because of an icon.
            \Joomla\CMS\Log\Log::add('icons: ' . $e->getMessage(), \Joomla\CMS\Log\Log::WARNING, 'uxstudio');
        }
    }

    public function settingsSchema(): array
    {
        return [];
    }

    public function routes(): array
    {
        return [
            'GET state'        => [$this, 'state'],
            'GET search'       => [$this, 'search'],
            'POST icon/add'    => [$this, 'addIcon'],
            'POST icon/delete' => ['handler' => [$this, 'deleteIcon'], 'acl' => 'core.admin'],
            'POST scan'        => [$this, 'scan'],
            // Decides what every visitor loads and downloads files into the media folder.
            'POST wizard'      => ['handler' => [$this, 'wizard'], 'acl' => 'core.admin'],
        ];
    }

    public function migrations(): array
    {
        return [
            1 => [
                'CREATE TABLE IF NOT EXISTS `#__uxstudio_icons` ('
                . '`ref` VARCHAR(101) NOT NULL, `data` MEDIUMTEXT NOT NULL, `created` DATETIME NOT NULL, PRIMARY KEY (`ref`)) '
                . 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci',
            ],
        ];
    }

    public function tasks(): array
    {
        return ['rescan' => ['label' => 'UXS_ICON_LIBRARIES_JOB_RESCAN', 'callable' => [$this, 'rescan'], 'interval' => 'P7D']];
    }

    /** Weekly: fetch local copies of a new version and warn when a library we load also arrives from elsewhere. */
    public function rescan(): string
    {
        $ctx    = $this->ctx();
        $loader = new Loader($ctx);
        if (!$loader->choices()['done']) {
            return 'The wizard has not been completed.';
        }
        $loader->refresh();
        // Without a known address (command line without live_site) no page can be read.
        if (PHP_SAPI === 'cli' && (string) $ctx->app()->get('live_site', '') === '') {
            return 'Local libraries checked. The pages are not scanned from the command line without live_site.';
        }
        $detector = new Detector($ctx);
        for ($i = 0, $step = $detector->step(true); !$step['done'] && $i < 6; $i++) {
            $step = $detector->step();
        }
        $scan  = $detector->last();
        $twice = $scan ? $loader->newDuplicates($scan['found']) : [];
        if ($twice) {
            $libraries = Catalog::libraries();
            $names     = implode(', ', array_map(static fn (string $id): string => $libraries[$id]['label'] ?? $id, $twice));
            $ctx->notice('duplicate', Text::sprintf('UXS_ICON_LIBRARIES_NOTICE_TWICE', $names), 'warning', 'index.php?option=com_uxstudio#/module?id=icon-libraries');
        } else {
            $ctx->clearNotice('duplicate');
        }

        return 'Icon libraries checked.';
    }

    /* ---- administrator API ---- */

    public function state(ApiRequest $r): array
    {
        $ctx       = $this->ctx();
        $libraries = [];
        foreach (Catalog::libraries() as $id => $library) {
            $full        = Catalog::full($id);
            $libraries[] = [
                'id'      => $id,
                'label'   => $library['label'],
                'license' => $library['license'],
                'full_kb' => $full ? (int) round(array_sum(array_column($full['files'], 'size')) / 1024) : null,
            ];
        }
        $store = new IconStore($ctx->db());
        $icons = [];
        foreach ($store->refs() as $ref) {
            $icon    = $store->get($ref);
            $icons[] = ['ref' => $ref, 'svg' => $icon ? Icons::markup($icon, ['size' => '24']) : ''];
        }
        $choices = (new Loader($ctx))->choices();
        $scan    = (new Detector($ctx))->last();
        if ($scan !== null) {
            $scan['found'] = (object) $scan['found'];
        }

        return [
            'libraries' => $libraries,
            'icons'     => $icons,
            'max'       => IconStore::MAX,
            'scan'      => $scan,
            'choices'   => ['done' => $choices['done'], 'libs' => (object) $choices['libs']],
            'can_admin' => $r->user()->authorise('core.admin', 'com_uxstudio'),
        ];
    }

    public function search(ApiRequest $r): array
    {
        return Catalog::search(
            mb_substr((string) $r->query('q'), 0, 80),
            preg_replace('/[^a-z\-]/', '', (string) $r->query('library')),
            60,
            max(0, (int) $r->query('offset'))
        );
    }

    public function addIcon(ApiRequest $r): array
    {
        $ref = $r->string('ref');
        (new IconStore($this->ctx()->db()))->add($ref);

        return ['ref' => $ref];
    }

    public function deleteIcon(ApiRequest $r): array
    {
        (new IconStore($this->ctx()->db()))->delete($r->string('ref'));

        return ['deleted' => true];
    }

    /** One page per call; the screen calls until "done". */
    public function scan(ApiRequest $r): array
    {
        return (new Detector($this->ctx()))->step($r->bool('restart'));
    }

    public function wizard(ApiRequest $r): array
    {
        $body = $r->body();
        (new Loader($this->ctx()))->save(
            \is_array($body['libs'] ?? null) ? $body['libs'] : [],
            \is_array($body['confirmed'] ?? null) ? array_map('strval', array_filter($body['confirmed'], 'is_scalar')) : []
        );
        $this->ctx()->clearNotice('duplicate');

        return $this->state($r);
    }

    /** @return array<string,string> */
    private static function attributes(string $source): array
    {
        $out = [];
        preg_match_all('#(size|color|label|class)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\']+))#i', html_entity_decode($source, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $found, PREG_SET_ORDER);
        foreach ($found as $m) {
            $out[strtolower($m[1])] = ($m[2] ?? '') !== '' ? $m[2] : (($m[3] ?? '') !== '' ? $m[3] : ($m[4] ?? ''));
        }

        return $out;
    }
}
