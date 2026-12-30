<?php

namespace Ux1\UxStudio\Modules\Maps;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Ux1\UxStudio\Core\ApiException;
use Ux1\UxStudio\Core\ModuleContext;

\defined('_JEXEC') or die;

/** Address search of the editor: Mapy.com, then Google (only with a server key), then OpenStreetMap Nominatim. */
final class Geocoder
{
    public function __construct(private ModuleContext $ctx)
    {
    }

    /** @return array<int,array{lat:float,lng:float,label:string}> */
    public function search(string $query): array
    {
        $maps = new Maps($this->ctx);
        $lang = str_starts_with(Factory::getApplication()->getLanguage()->getTag(), 'cs') ? 'cs' : 'en';

        if (($key = $maps->key('mapy')) !== '') {
            $body = $this->json('https://api.mapy.com/v1/geocode?' . http_build_query(['query' => $query, 'lang' => $lang, 'limit' => 5, 'apikey' => $key]));
            if (isset($body['items']) && \is_array($body['items'])) {
                return $this->results($body['items'], static fn (array $i): array => [
                    $i['position']['lat'] ?? null,
                    $i['position']['lon'] ?? null,
                    trim(($i['name'] ?? '') . ', ' . ($i['location'] ?? ''), ', '),
                ]);
            }
        }
        if (($key = trim((string) $this->ctx->setting('google_server_key', ''))) !== '') {
            $body = $this->json('https://maps.googleapis.com/maps/api/geocode/json?' . http_build_query(['address' => $query, 'key' => $key, 'language' => $lang]));
            if (($body['status'] ?? '') === 'OK') {
                return $this->results((array) $body['results'], static fn (array $i): array => [
                    $i['geometry']['location']['lat'] ?? null,
                    $i['geometry']['location']['lng'] ?? null,
                    $i['formatted_address'] ?? '',
                ]);
            }
        }
        $body = $this->json('https://nominatim.openstreetmap.org/search?' . http_build_query(['q' => $query, 'format' => 'jsonv2', 'limit' => 5, 'accept-language' => $lang]));
        if ($body === null) {
            throw new ApiException(Text::_('UXS_MAPS_ERR_GEOCODE'), 502, 'geocode_failed');
        }

        return $this->results($body, static fn (array $i): array => [$i['lat'] ?? null, $i['lon'] ?? null, $i['display_name'] ?? '']);
    }

    /** @return array<int,array{lat:float,lng:float,label:string}> */
    private function results(array $items, callable $pick): array
    {
        $out = [];
        foreach (\array_slice($items, 0, 5) as $item) {
            [$lat, $lng, $label] = $pick((array) $item);
            if (is_numeric($lat) && is_numeric($lng)) {
                $out[] = ['lat' => (float) $lat, 'lng' => (float) $lng, 'label' => mb_substr((string) $label, 0, 300)];
            }
        }

        return $out;
    }

    /** The address carries an API key: errors are never passed on or logged. */
    private function json(string $url): ?array
    {
        try {
            $response = $this->ctx->http()->get($url, ['timeout' => 8, 'headers' => ['Accept' => 'application/json']]);
        } catch (\Throwable $e) {
            return null;
        }
        $body = $response['status'] === 200 ? json_decode($response['body'], true) : null;

        return \is_array($body) ? $body : null;
    }
}
