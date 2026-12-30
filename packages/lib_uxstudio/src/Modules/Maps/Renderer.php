<?php

namespace Ux1\UxStudio\Modules\Maps;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Ux1\UxStudio\Core\ModuleContext;

\defined('_JEXEC') or die;

/**
 * Placeholder of one map for the front end; media/.../maps.js draws it. No inline scripts or styles (CSP), the whole
 * configuration travels in a data attribute.
 */
final class Renderer
{
    public static function render(ModuleContext $ctx, int $id, int $height = 0): string
    {
        try {
            return self::markup($ctx, $id, $height);
        } catch (\Throwable $e) {
            // For example the table does not exist yet (update before the first administrator request).
            Log::add('maps: ' . $e->getMessage(), Log::ERROR, 'uxstudio');

            return '';
        }
    }

    private static function markup(ModuleContext $ctx, int $id, int $height): string
    {
        $maps = new Maps($ctx);
        $map  = $id > 0 ? $maps->get($id) : null;
        if ($map === null) {
            return '';
        }
        $config   = $map['config'];
        $provider = $maps->resolve($config['provider']);
        // "Default" or a provider without a key: the default style of the provider really used.
        $style = $provider === $config['provider'] && $config['style'] !== '' ? $config['style'] : Maps::STYLES[$provider][0];

        $client = [
            'provider'    => $provider,
            'style'       => $style,
            'key'         => $maps->key($provider),
            'mapId'       => $provider === 'google' ? (string) $ctx->setting('google_map_id', '') : '',
            'height'      => $height > 0 ? min(2000, max(150, $height)) : $config['height'],
            'zoom'        => $config['zoom'],
            'center'      => $config['center'],
            'fit'         => $config['fit_markers'],
            'scrollZoom'  => $config['scroll_zoom'],
            'routeLink'   => $config['route_link'],
            'clickToLoad' => $config['click_to_load'],
            'markers'     => $config['markers'],
            'i18n'        => [
                'route' => Text::_('UXS_MAPS_FE_ROUTE'),
                'more'  => Text::_('UXS_MAPS_FE_MORE'),
                'load'  => Text::_('UXS_MAPS_FE_LOAD'),
                'note'  => Text::sprintf('UXS_MAPS_FE_NOTE', ['osm' => 'OpenStreetMap', 'mapy' => 'Mapy.com', 'mapbox' => 'Mapbox', 'google' => 'Google Maps'][$provider]),
                'error' => Text::_('UXS_MAPS_FE_ERROR'),
            ],
        ];

        if ($provider !== 'google') {
            $ctx->useStyle('vendor/leaflet/leaflet.css');
            $ctx->useScript('vendor/leaflet/leaflet.js');
        }
        $ctx->useStyle('maps.css');
        $ctx->useScript('maps.js');

        // "@" is written as an escape so that the e-mail cloaking content plugin cannot rewrite the JSON.
        $json = str_replace('@', '\u0040', (string) json_encode($client, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));

        return '<div class="uxs-map" data-uxs-map="' . htmlspecialchars($json, ENT_QUOTES, 'UTF-8') . '" role="region" aria-label="'
            . htmlspecialchars($map['title'], ENT_QUOTES, 'UTF-8') . '"></div>';
    }
}
