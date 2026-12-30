<?php

namespace Ux1\UxStudio\Modules\Maps;

use Joomla\CMS\Language\Text;
use Joomla\Event\Event;
use Ux1\UxStudio\Core\ApiException;
use Ux1\UxStudio\Core\ApiRequest;
use Ux1\UxStudio\Core\BaseModule;
use Ux1\UxStudio\Core\Hooks;
use Ux1\UxStudio\Core\ModuleContext;
use Ux1\UxStudio\Core\RateLimiter;
use Ux1\UxStudio\Core\Shortcodes;

\defined('_JEXEC') or die;

/**
 * Simple maps with pins. Embedding: {uxsmap N} (optionally height=300) in content and the mod_uxstudio_map module.
 * Provider keys are stored encrypted; they are browser keys that end up in tile / script URLs on the front end, so they
 * should be restricted by referrer in the provider's console.
 */
final class Module extends BaseModule
{
    public function boot(ModuleContext $ctx): void
    {
        if ($ctx->isSite()) {
            $ctx->on('onContentPrepare', [$this, 'shortcode']);
        }
        // Google needs more than images from the Content Security Policy (tiles of the others are covered by img-src).
        Hooks::add('csp.sources', function (array $sources) use ($ctx): array {
            if ((new Maps($ctx))->key('google') !== '') {
                $google = ['https://maps.googleapis.com', 'https://maps.gstatic.com'];
                foreach (['script-src', 'connect-src'] as $directive) {
                    $sources[$directive] = array_merge($sources[$directive] ?? [], $google);
                }
                $sources['style-src'][] = 'https://fonts.googleapis.com';
                $sources['font-src'][]  = 'https://fonts.gstatic.com';
            }

            return $sources;
        });
    }

    /** Replaces {uxsmap 3} (also {uxsmap id=3 height=300}) in articles, custom modules and other content. */
    public function shortcode(Event $event): void
    {
        $context = (string) ($event->getArgument('context') ?? $event->getArgument(0) ?? '');
        $item    = $event->getArgument('subject') ?? $event->getArgument(1);
        if ($context === 'com_finder.indexer' || !\is_object($item)) {
            return;
        }
        foreach (['text', 'introtext', 'fulltext'] as $prop) {
            if (!isset($item->$prop) || !\is_string($item->$prop) || stripos($item->$prop, '{uxsmap') === false) {
                continue;
            }
            $item->$prop = Shortcodes::replace(
                $item->$prop,
                '(<p>\s*)?\{uxsmap\s+(?:id\s*=\s*)?(\d+)(?:\s+height\s*=\s*(\d+))?\s*\}(\s*</p>)?',
                fn (array $m): string => Shortcodes::block(Renderer::render($this->ctx(), (int) $m[2], (int) ($m[3] ?? 0)), $m[1], $m[4] ?? '')
            );
        }
    }

    public function settingsSchema(): array
    {
        return [
            ['key' => 'default_provider', 'type' => 'select', 'label' => 'UXS_MAPS_SET_PROVIDER', 'help' => 'UXS_MAPS_SET_PROVIDER_HELP', 'default' => 'osm',
             'options' => ['osm' => 'OpenStreetMap', 'mapy' => 'Mapy.com', 'mapbox' => 'Mapbox', 'google' => 'Google Maps']],
            ['key' => 'mapy_api_key', 'type' => 'password', 'label' => 'UXS_MAPS_SET_MAPY', 'help' => 'UXS_MAPS_SET_MAPY_HELP'],
            ['key' => 'mapbox_token', 'type' => 'password', 'label' => 'UXS_MAPS_SET_MAPBOX', 'help' => 'UXS_MAPS_SET_MAPBOX_HELP',
             'pattern' => Maps::MAPBOX_PUBLIC, 'pattern_error' => 'UXS_MAPS_ERR_MAPBOX_TOKEN'],
            ['key' => 'google_api_key', 'type' => 'password', 'label' => 'UXS_MAPS_SET_GOOGLE', 'help' => 'UXS_MAPS_SET_GOOGLE_HELP'],
            // Used by the server only (address search), never sent to a browser.
            ['key' => 'google_server_key', 'type' => 'password', 'label' => 'UXS_MAPS_SET_GOOGLE_SERVER', 'help' => 'UXS_MAPS_SET_GOOGLE_SERVER_HELP'],
            ['key' => 'google_map_id', 'type' => 'text', 'label' => 'UXS_MAPS_SET_MAP_ID', 'help' => 'UXS_MAPS_SET_MAP_ID_HELP', 'default' => '', 'maxlength' => 100],
            ['key' => 'default_color', 'type' => 'color', 'label' => 'UXS_MAPS_SET_COLOR', 'default' => '#d63638'],
            ['key' => 'default_height', 'type' => 'number', 'label' => 'UXS_MAPS_SET_HEIGHT', 'default' => 450, 'min' => 150, 'max' => 2000],
        ];
    }

    public function routes(): array
    {
        return [
            'GET list'             => [$this, 'listMaps'],
            'GET config'           => [$this, 'editorConfig'],
            'GET geocode'          => [$this, 'geocode'],
            'GET location-markers' => [$this, 'locationMarkers'],
            'POST map'             => [$this, 'createMap'],
            'POST map/{id}'        => [$this, 'updateMap'],
            'POST map/{id}/delete' => ['handler' => [$this, 'deleteMap'], 'acl' => 'core.admin'],
        ];
    }

    public function migrations(): array
    {
        return [
            1 => [
                'CREATE TABLE IF NOT EXISTS `#__uxstudio_maps` ('
                . '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT, `title` VARCHAR(190) NOT NULL DEFAULT \'\', `config` MEDIUMTEXT NOT NULL, '
                . '`created` DATETIME NOT NULL, `modified` DATETIME NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci',
            ],
        ];
    }

    /* ---- administrator API ---- */

    public function listMaps(ApiRequest $r): array
    {
        return ['maps' => (new Maps($this->ctx()))->all()];
    }

    /** Everything the editor preview needs. The keys are browser keys the front end exposes anyway. */
    public function editorConfig(ApiRequest $r): array
    {
        $maps = new Maps($this->ctx());
        $keys = [];
        $ok   = [];
        foreach (Maps::PROVIDERS as $provider) {
            $keys[$provider] = $maps->key($provider);
            $ok[$provider]   = $maps->available($provider);
        }

        return [
            'keys'             => $keys,
            'available'        => $ok,
            'styles'           => Maps::STYLES,
            'default_provider' => $maps->resolve('default'),
            'defaults'         => $maps->defaults(),
            'max_markers'      => Maps::MAX_MARKERS,
            'opening_hours'    => $maps->locationMarkers() !== [],
        ];
    }

    public function createMap(ApiRequest $r): array
    {
        return ['map' => (new Maps($this->ctx()))->save(0, $r->body())];
    }

    public function updateMap(ApiRequest $r): array
    {
        $maps = new Maps($this->ctx());
        $id   = (int) $r->param('id');
        $this->requireMap($maps, $id);

        return ['map' => $maps->save($id, $r->body())];
    }

    public function deleteMap(ApiRequest $r): array
    {
        $maps = new Maps($this->ctx());
        $id   = (int) $r->param('id');
        $this->requireMap($maps, $id);
        $maps->delete($id);

        return ['deleted' => true];
    }

    public function locationMarkers(ApiRequest $r): array
    {
        $markers = (new Maps($this->ctx()))->locationMarkers();

        return ['markers' => \array_slice($markers, 0, Maps::MAX_MARKERS), 'truncated' => \count($markers) > Maps::MAX_MARKERS];
    }

    public function geocode(ApiRequest $r): array
    {
        $query = trim((string) $r->query('q'));
        if ($query === '' || mb_strlen($query) > 200) {
            throw new ApiException(Text::_('UXS_MAPS_ERR_QUERY'), 422, 'invalid_query');
        }
        // Protects the paid keys and the Nominatim usage policy (about one request a second).
        if ((new RateLimiter($this->ctx()->db()))->hit('maps_geocode', 20, 30) > 0) {
            throw new ApiException(Text::_('UXS_MAPS_ERR_TOO_FAST'), 429, 'rate_limited');
        }

        return ['results' => (new Geocoder($this->ctx()))->search($query)];
    }

    private function requireMap(Maps $maps, int $id): void
    {
        if ($maps->get($id) === null) {
            throw new ApiException(Text::_('UXS_MAPS_ERR_NOT_FOUND'), 404, 'map_not_found');
        }
    }
}
