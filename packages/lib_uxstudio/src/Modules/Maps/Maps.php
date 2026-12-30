<?php

namespace Ux1\UxStudio\Modules\Maps;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\Database\ParameterType;
use Ux1\UxStudio\Core\ApiException;
use Ux1\UxStudio\Core\InlineHtml;
use Ux1\UxStudio\Core\ModuleContext;
use Ux1\UxStudio\Core\Version;

\defined('_JEXEC') or die;

/**
 * Stored maps (#__uxstudio_maps) and everything about their configuration. Every value goes through sanitize(),
 * both when it is saved and when it is read.
 */
final class Maps
{
    public const PROVIDERS = ['osm', 'mapy', 'mapbox', 'google'];

    /** Styles per provider; the first one is the default. */
    public const STYLES = [
        'osm'    => ['standard'],
        'mapy'   => ['basic', 'outdoor', 'aerial', 'winter'],
        'mapbox' => ['mapbox/streets-v12', 'mapbox/outdoors-v12', 'mapbox/light-v11', 'mapbox/dark-v11', 'mapbox/satellite-streets-v12'],
        'google' => ['roadmap', 'satellite', 'hybrid', 'terrain'],
    ];

    private const KEYS = ['mapy' => 'mapy_api_key', 'mapbox' => 'mapbox_token', 'google' => 'google_api_key'];

    /** Only public Mapbox tokens may reach a browser; secret ones (sk.) are refused and never printed. */
    public const MAPBOX_PUBLIC = '/^pk\.[A-Za-z0-9_.\-]+$/D';

    public const MAX_MARKERS = 200;

    public function __construct(private ModuleContext $ctx)
    {
    }

    /**
     * Browser key of a provider ('' when there is none or none is needed). Only keys entered in this module for that
     * purpose: everything returned here is printed on public pages, so server keys of other modules are never used.
     */
    public function key(string $provider): string
    {
        if (!isset(self::KEYS[$provider])) {
            return '';
        }
        $key = trim((string) $this->ctx->setting(self::KEYS[$provider], ''));

        return $provider !== 'mapbox' || preg_match(self::MAPBOX_PUBLIC, $key) ? $key : '';
    }

    public function available(string $provider): bool
    {
        return $provider === 'osm' || $this->key($provider) !== '';
    }

    /** Provider a map is really drawn with: "default" resolved, a missing key falls back to OpenStreetMap. */
    public function resolve(string $provider): string
    {
        if (!\in_array($provider, self::PROVIDERS, true)) {
            $provider = (string) $this->ctx->setting('default_provider', 'osm');
        }

        return \in_array($provider, self::PROVIDERS, true) && $this->available($provider) ? $provider : 'osm';
    }

    /** @return array<string,mixed> */
    public function defaults(): array
    {
        return [
            'provider'      => 'default',
            'style'         => '',
            'height'        => max(150, (int) $this->ctx->setting('default_height', 450)),
            'zoom'          => 13,
            'center'        => ['lat' => 49.8175, 'lng' => 15.473],
            'fit_markers'   => true,
            'scroll_zoom'   => false,
            'route_link'    => true,
            'click_to_load' => false,
            'markers'       => [],
        ];
    }

    /**
     * @param bool $strict editor input: a pin that cannot be kept is an error. Stored data is read leniently.
     * @return array<string,mixed>
     */
    public function sanitize(mixed $input, bool $strict = false): array
    {
        $input  = \is_array($input) ? $input : [];
        $config = $this->defaults();

        $provider           = $this->string($input['provider'] ?? '', 10);
        $config['provider'] = \in_array($provider, self::PROVIDERS, true) ? $provider : 'default';

        $style = $this->string($input['style'] ?? '', 100);
        if ($config['provider'] === 'mapbox') {
            // "mapbox://styles/user/id" as pasted from Mapbox Studio is accepted.
            $style           = (string) preg_replace('#^mapbox://styles/#', '', $style);
            $config['style'] = preg_match('#^[A-Za-z0-9_.\-]+/[A-Za-z0-9_.\-]+$#', $style) && !str_contains($style, '..') ? $style : self::STYLES['mapbox'][0];
        } elseif ($config['provider'] !== 'default') {
            $config['style'] = \in_array($style, self::STYLES[$config['provider']], true) ? $style : self::STYLES[$config['provider']][0];
        }

        $config['height'] = min(2000, max(150, (int) ($input['height'] ?? $config['height'])));
        $config['zoom']   = min(20, max(1, (int) round((float) ($input['zoom'] ?? $config['zoom']))));
        $config['center'] = $this->point($input['center'] ?? null) ?? $config['center'];
        foreach (['fit_markers', 'scroll_zoom', 'route_link', 'click_to_load'] as $flag) {
            if (\array_key_exists($flag, $input)) {
                $config[$flag] = !empty($input[$flag]);
            }
        }

        $default = $this->color($this->ctx->setting('default_color', ''), '#d63638');
        $markers = \is_array($input['markers'] ?? null) ? array_values($input['markers']) : [];
        if (\count($markers) > self::MAX_MARKERS) {
            if ($strict) {
                throw new ApiException(Text::sprintf('UXS_MAPS_ERR_TOO_MANY', self::MAX_MARKERS), 422, 'too_many_markers');
            }
            $markers = \array_slice($markers, 0, self::MAX_MARKERS);
        }
        foreach ($markers as $i => $marker) {
            $point = $this->point($marker);
            if ($point === null) {
                if ($strict) {
                    throw new ApiException(Text::sprintf('UXS_MAPS_ERR_POINT', $i + 1), 422, 'invalid_marker');
                }
                continue;
            }
            $config['markers'][] = $point + [
                'title' => InlineHtml::plain($this->string($marker['title'] ?? '', 200)),
                'text'  => InlineHtml::sanitize($this->string($marker['text'] ?? '', 2000), ['br', 'strong', 'b', 'em', 'i', 'a']),
                'color' => $this->color($marker['color'] ?? '', $default),
                'url'   => InlineHtml::safeUrl($this->string($marker['url'] ?? '', 500)),
            ];
        }

        return $config;
    }

    /** @return array<int,array<string,mixed>> */
    public function all(): array
    {
        $db   = $this->ctx->db();
        $rows = $db->setQuery(
            $db->createQuery()->select('*')->from($db->quoteName('#__uxstudio_maps'))->order($db->quoteName('id') . ' DESC')
        )->loadAssocList() ?: [];

        return array_map([$this, 'row'], $rows);
    }

    /** @return array<string,mixed>|null */
    public function get(int $id): ?array
    {
        $db  = $this->ctx->db();
        $row = $db->setQuery(
            $db->createQuery()->select('*')->from($db->quoteName('#__uxstudio_maps'))->where($db->quoteName('id') . ' = :id')->bind(':id', $id, ParameterType::INTEGER)
        )->loadAssoc();

        return $row ? $this->row($row) : null;
    }

    /**
     * Creates (id 0) or updates a map from editor input.
     *
     * @param array<string,mixed> $input {title, config, modified} - modified: the version the editor started from
     * @return array<string,mixed>
     */
    public function save(int $id, array $input): array
    {
        // A request without its data (empty or cut body) must never empty a map.
        if (!\is_array($input['config'] ?? null) || !\is_array($input['config']['markers'] ?? null)) {
            throw new ApiException(Text::_('UXS_MAPS_ERR_NO_DATA'), 422, 'no_data');
        }
        $db      = $this->ctx->db();
        $current = $id > 0 ? $this->get($id) : null;
        $title   = mb_substr(InlineHtml::plain($this->string($input['title'] ?? $current['title'] ?? '', 500)), 0, 190);
        $title   = $title !== '' ? $title : Text::_('UXS_MAPS_UNTITLED');
        $config  = (string) json_encode($this->sanitize($input['config'], true), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $now     = Factory::getDate()->toSql();

        if ($id > 0) {
            $loaded = $this->string($input['modified'] ?? '', 19);
            $now    = Version::next($loaded, $now);
            $db->setQuery(
                $db->createQuery()->update($db->quoteName('#__uxstudio_maps'))
                    ->set($db->quoteName('title') . ' = :t')->set($db->quoteName('config') . ' = :c')->set($db->quoteName('modified') . ' = :m')
                    ->where($db->quoteName('id') . ' = :id')->where($db->quoteName('modified') . ' = :old')
                    ->bind(':t', $title)->bind(':c', $config)->bind(':m', $now)->bind(':id', $id, ParameterType::INTEGER)->bind(':old', $loaded)
            )->execute();
            if ($db->getAffectedRows() === 0) {
                throw new ApiException(Text::_('UXS_MAPS_ERR_CONFLICT'), 409, 'conflict');
            }
        } else {
            $db->setQuery(
                $db->createQuery()->insert($db->quoteName('#__uxstudio_maps'))->columns($db->quoteName(['title', 'config', 'created', 'modified']))
                    ->values(':t, :c, :cr, :m')->bind(':t', $title)->bind(':c', $config)->bind(':cr', $now)->bind(':m', $now)
            )->execute();
            $id = (int) $db->insertid();
        }

        return (array) $this->get($id);
    }

    public function delete(int $id): void
    {
        $db = $this->ctx->db();
        $db->setQuery(
            $db->createQuery()->delete($db->quoteName('#__uxstudio_maps'))->where($db->quoteName('id') . ' = :id')->bind(':id', $id, ParameterType::INTEGER)
        )->execute();
    }

    /**
     * Pins from the Opening Hours locations that have coordinates.
     *
     * @return array<int,array<string,mixed>>
     */
    public function locationMarkers(): array
    {
        try {
            $db   = $this->ctx->db();
            $rows = $db->setQuery(
                $db->createQuery()->select($db->quoteName(['title', 'address', 'phone', 'lat', 'lng']))->from($db->quoteName('#__uxstudio_oh_locations'))
                    ->where($db->quoteName('lat') . ' IS NOT NULL')->where($db->quoteName('lng') . ' IS NOT NULL')->order($db->quoteName('title'))->setLimit(self::MAX_MARKERS + 1)
            )->loadAssocList() ?: [];
        } catch (\Throwable $e) {
            return []; // Opening Hours was never switched on: there is no table.
        }
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_NOQUOTES, 'UTF-8');

        return array_map(static fn (array $row): array => [
            'lat'   => (float) $row['lat'],
            'lng'   => (float) $row['lng'],
            'title' => (string) $row['title'],
            'text'  => implode('<br>', array_filter([$e((string) $row['address']), $e((string) $row['phone'])])),
        ], $rows);
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function row(array $row): array
    {
        return [
            'id'        => (int) $row['id'],
            'title'     => (string) $row['title'],
            'modified'  => (string) $row['modified'],
            'config'    => $this->sanitize(json_decode((string) $row['config'], true)),
            'shortcode' => '{uxsmap ' . (int) $row['id'] . '}',
        ];
    }

    private function string(mixed $value, int $max): string
    {
        return \is_scalar($value) ? trim(mb_substr((string) $value, 0, $max)) : '';
    }

    private function color(mixed $value, string $fallback): string
    {
        return \is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/', $value) ? strtolower($value) : $fallback;
    }

    /** @return array{lat:float,lng:float}|null */
    private function point(mixed $point): ?array
    {
        if (!\is_array($point) || !is_numeric($point['lat'] ?? null) || !is_numeric($point['lng'] ?? null)) {
            return null;
        }
        $lat = (float) $point['lat'];
        $lng = (float) $point['lng'];

        if (!is_finite($lat) || !is_finite($lng) || abs($lat) > 90) {
            return null;
        }
        // A click or drag on a repeated copy of the world gives a longitude outside -180..180: the same place.
        if (abs($lng) > 180) {
            $lng = fmod(fmod($lng + 180, 360) + 360, 360) - 180;
        }

        return ['lat' => round($lat, 7), 'lng' => round($lng, 7)];
    }
}
