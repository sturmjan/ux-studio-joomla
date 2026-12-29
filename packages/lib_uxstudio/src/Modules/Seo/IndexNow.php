<?php

namespace Ux1\UxStudio\Modules\Seo;

use Joomla\CMS\Uri\Uri;
use Ux1\UxStudio\Core\Http;
use Ux1\UxStudio\Core\Store;

\defined('_JEXEC') or die;

/**
 * IndexNow (Bing, Seznam, Yandex and others). The key file is a physical <key>.txt in the site root, so it works with and
 * without URL rewriting.
 */
final class IndexNow
{
    public const ENDPOINT = 'https://api.indexnow.org/indexnow';

    public function __construct(private Store $store, private ?Http $http = null)
    {
    }

    public function key(): string
    {
        $key = (string) $this->store->get('indexnow_key', '');
        if (!preg_match('/^[a-f0-9]{32}$/', $key)) {
            $key = bin2hex(random_bytes(16));
            $this->store->set('indexnow_key', $key);
        }
        $file = JPATH_ROOT . '/' . $key . '.txt';
        if (!is_file($file)) {
            @file_put_contents($file, $key);
        }

        return $key;
    }

    public function removeKeyFile(): void
    {
        $key = (string) $this->store->get('indexnow_key', '');
        if (preg_match('/^[a-f0-9]{32}$/', $key) && is_file(JPATH_ROOT . '/' . $key . '.txt')) {
            @unlink(JPATH_ROOT . '/' . $key . '.txt');
        }
    }

    /**
     * @param string[] $urls absolute addresses of this site
     * @return array{ok:bool,message:string,time:int}
     */
    public function submit(array $urls): array
    {
        $key  = $this->key();
        $host = (string) parse_url($urls[0] ?? '', PHP_URL_HOST);
        if ($host === '' || !str_contains($host, '.') || $host === '127.0.0.1') {
            return ['ok' => false, 'message' => 'Not a public address.', 'time' => time()];
        }
        $root = (string) preg_replace('#/(administrator|cli)/$#', '/', Uri::root());
        // The CLI scheduler has no host of its own; the key then lies in the root of the submitted address.
        if (parse_url($root, PHP_URL_HOST) !== $host) {
            $root = parse_url($urls[0], PHP_URL_SCHEME) . '://' . $host . '/';
        }
        $result = ($this->http ?? new Http())->post(self::ENDPOINT, (string) json_encode([
            'host' => $host, 'key' => $key, 'keyLocation' => $root . $key . '.txt', 'urlList' => array_values($urls),
        ], JSON_UNESCAPED_SLASHES), ['headers' => ['Content-Type' => 'application/json; charset=utf-8'], 'follow_redirects' => false, 'timeout' => 10]);
        $status = (int) ($result['status'] ?? 0);

        return ['ok' => $status === 200 || $status === 202, 'message' => 'HTTP ' . $status, 'time' => time()];
    }
}
