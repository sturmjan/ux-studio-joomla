<?php

namespace Ux1\UxStudio\Modules\InstagramFeed;

use Ux1\UxStudio\Core\Http;

\defined('_JEXEC') or die;

/**
 * Outbound requests to the social networks. https only, through the SSRF guard of core Http.
 * A request with credentials (api) is never redirected; a public read (page) follows https redirects and sends the
 * caller's headers only to the host they were meant for. Errors never carry the address (it may contain a token).
 */
final class Net
{
    public const MAX_BYTES = 5242880;

    public function __construct(private Http $http)
    {
    }

    /**
     * @param array<string,string> $headers
     * @return array{status:int,body:string}
     */
    public function api(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        $res = $this->send($method, $url, $headers, $body, self::MAX_BYTES);
        if ($res['redirect_to'] !== null) {
            throw new \RuntimeException('The network redirected a signed request.');
        }

        return ['status' => $res['status'], 'body' => $res['body']];
    }

    /**
     * @param array<string,string> $headers
     * @return array{status:int,body:string}
     */
    public function page(string $url, array $headers = [], int $maxBytes = self::MAX_BYTES): array
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        for ($hop = 0; $hop <= 3; $hop++) {
            $same = strtolower((string) parse_url($url, PHP_URL_HOST)) === $host;
            $res  = $this->send('GET', $url, $same ? $headers : [], null, $maxBytes);
            if ($res['redirect_to'] === null) {
                return ['status' => $res['status'], 'body' => $res['body']];
            }
            $url = $res['redirect_to'];
        }

        throw new \RuntimeException('Too many redirects.');
    }

    /** @param array<string,string> $headers @return array{status:int,body:string,redirect_to:?string} */
    private function send(string $method, string $url, array $headers, ?string $body, int $maxBytes): array
    {
        if (!preg_match('#^https://#i', $url)) {
            throw new \RuntimeException('Only https addresses are read.');
        }
        $options = ['headers' => $headers, 'timeout' => 20, 'max_bytes' => $maxBytes, 'follow_redirects' => false];
        try {
            $res = $method === 'POST' ? $this->http->post($url, (string) $body, $options) : $this->http->get($url, $options);
        } catch (\Throwable $e) {
            throw new \RuntimeException('The network could not be reached.');
        }

        return ['status' => (int) $res['status'], 'body' => (string) $res['body'], 'redirect_to' => $res['redirect_to']];
    }
}
