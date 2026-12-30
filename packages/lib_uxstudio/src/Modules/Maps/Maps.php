<?php

namespace Ux1\UxStudio\Modules\Maps;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\Database\ParameterType;
use Ux1\UxStudio\Core\InlineHtml;
use Ux1\UxStudio\Core\ModuleContext;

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

    /** A key already entered in Opening Hours is used when this module has none. */
    private const FALLBACK = ['mapy' => 'mapy_cz_api_key', 'google' => 'google_maps_api_key'];

    private const MAX_MARKERS = 200;

    public function __construct(private ModuleContext $ctx)
    {
    }

    /** Browser key of a provider ('' when there is none or none is needed). */
    public function key(string $provider): string
    {
        if (!isset(self::KEYS[$provider])) {
            return '';
        }
        $key = trim((string) $this->ctx->setting(self::KEYS[$provider], ''));
        if ($key === '' && isset(self::FALLBACK[$provider])) {
            $key = trim((string) $this->ctx->kernel()->settings()->get('opening-hours', self::FALLBACK[$provider], ''));
        }

        return $key;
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

    /** @return array<string,mixed> */
    public function sanitize(mixed $input): array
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
        foreach (\array_slice(\is_array($input['markers'] ?? null) ? array_values($input['markers']) : [], 0, self::MAX_MARKERS) as $marker) {
            $point = $this->point($marker);
            if ($point === null) {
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
            $db->createQuery()->select('*')->from($db->quoteName('#__uxstudio_maps'))->order($db->quoteName('id') . ' DESC')->setLimit(500)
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
     * @param array<string,mixed> $input {title, config}
     * @return array<string,mixed>
     */
    public function save(int $id, array $input): array
    {
        $db     = $this->ctx->db();
        $title  = mb_substr(InlineHtml::plain($this->string($input['title'] ?? '', 500)), 0, 190);
        $title  = $title !== '' ? $title : Text::_('UXS_MAPS_UNTITLED');
        $config = (string) json_encode($this->sanitize($input['config'] ?? []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $now    = Factory::getDate()->toSql();

        if ($id > 0) {
            $db->setQuery(
                $db->createQuery()->update($db->quoteName('#__uxstudio_maps'))
                    ->set($db->quoteName('title') . ' = :t')->set($db->quoteName('config') . ' = :c')->set($db->quoteName('modified') . ' = :m')
                    ->where($db->quoteName('id') . ' = :id')
                    ->bind(':t', $title)->bind(':c', $config)->bind(':m', $now)->bind(':id', $id, ParameterType::INTEGER)
            )->execute();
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
                    ->where($db->quoteName('lat') . ' IS NOT NULL')->where($db->quoteName('lng') . ' IS NOT NULL')->order($db->quoteName('title'))->setLimit(self::MAX_MARKERS)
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

        return abs($lat) > 90 || abs($lng) > 180 ? null : ['lat' => round($lat, 7), 'lng' => round($lng, 7)];
    }
}
