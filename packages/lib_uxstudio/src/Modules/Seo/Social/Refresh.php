<?php

namespace Ux1\UxStudio\Modules\Seo\Social;

use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Log\Log;
use Joomla\Database\DatabaseInterface;
use Ux1\UxStudio\Core\Http;
use Ux1\UxStudio\Core\Store;
use Ux1\UxStudio\Modules\Seo\Config;
use Ux1\UxStudio\Modules\Seo\IndexNow;
use Ux1\UxStudio\Modules\Seo\Loader;
use Ux1\UxStudio\Modules\Seo\MetaStore;
use Ux1\UxStudio\Modules\Seo\Page;
use Ux1\UxStudio\Modules\Seo\Resolver;

\defined('_JEXEC') or die;

/**
 * Short background queue kept in the module's key/value store, run by the scheduler task. Order for one object: build the
 * sharing image, compare the fingerprint of the preview, empty Joomla's page cache, then Facebook (own keys) and IndexNow.
 * The public address is captured when the job is queued (in a web request), so it is right also under the CLI scheduler.
 */
final class Refresh
{
    private const DELAY = 90;

    private const BATCH = 10;

    private const BUDGET = 20;

    public function __construct(private Config $config, private DatabaseInterface $db, private Store $store, private ?Http $http = null)
    {
    }

    private static function jobKey(string $type, int $id): string
    {
        return 'q.' . $type . '.' . $id;
    }

    /**
     * @param string $reason save | removed | bulk | manual
     */
    public function push(string $type, int $id, string $url, string $reason = 'save'): void
    {
        if (!\in_array($type, MetaStore::TYPES, true) || $id <= 0) {
            return;
        }
        $this->store->set(self::jobKey($type, $id), [
            'type' => $type, 'id' => $id, 'url' => $url, 'reason' => $reason,
            'due' => time() + ($reason === 'save' ? self::DELAY : 0), 'attempts' => 0,
        ], 7 * 86400);
    }

    public function pending(): int
    {
        return \count($this->store->keys('q.'));
    }

    /** @return array<string,mixed> */
    public function status(string $type, int $id): array
    {
        return (array) $this->store->get('fp.' . $type . '.' . $id, []);
    }

    public function run(): string
    {
        $start = microtime(true);
        $done  = 0;
        foreach ($this->store->keys('q.') as $key) {
            if ($done >= self::BATCH || microtime(true) - $start > self::BUDGET) {
                break;
            }
            $job = (array) $this->store->get($key, []);
            if (($job['due'] ?? 0) > time()) {
                continue;
            }
            $this->store->delete($key);
            $done++;
            try {
                $this->process((string) $job['type'], (int) $job['id'], (string) ($job['url'] ?? ''), (string) ($job['reason'] ?? 'save'));
            } catch (\Throwable $e) {
                Log::add('seo refresh ' . $key . ': ' . $e->getMessage(), Log::WARNING, 'uxstudio');
                if (($job['attempts'] ?? 0) < 2) {
                    $job['attempts'] = ($job['attempts'] ?? 0) + 1;
                    $job['due']      = time() + 600;
                    $this->store->set($key, $job, 7 * 86400);
                }
            }
        }
        $this->cleanup();

        return $done . ' processed, ' . $this->pending() . ' waiting';
    }

    private function load(string $type, int $id): ?Page
    {
        $loader = new Loader($this->db);

        return match ($type) {
            'article'  => $loader->article($id),
            'category' => $loader->category($id),
            default    => $loader->menu($id),
        };
    }

    public function fingerprint(Page $page): string
    {
        $resolver = new Resolver($this->config, $page);
        $own      = (array) ($page->meta['og'] ?? []);

        return sha1((string) json_encode([
            $own['title'] ?? '', $own['description'] ?? '', $resolver->title(), $resolver->description(),
            $resolver->imageSource()['value'], $page->imageCache['file'] ?? '', $page->meta['canonical'] ?? '',
        ]));
    }

    /**
     * @return array<string,mixed> the stored status
     */
    public function process(string $type, int $id, string $url, string $reason): array
    {
        $state = $this->status($type, $id);
        $page  = $this->load($type, $id);
        $url   = $url !== '' ? $url : (string) ($state['url'] ?? '');
        $gone  = $page === null || !$page->public;
        if ($gone) {
            // Search engines should learn that a page which was public is not any more.
            if ($url !== '' && ($reason === 'removed' || isset($state['fp'])) && $this->config->on('indexnow_enabled')) {
                $state['indexnow'] = $this->indexNow($url);
            }
            $this->store->delete('fp.' . $type . '.' . $id);

            return ['state' => 'not_public'] + $state;
        }
        $robots = (new Resolver($this->config, $page))->robots();
        if (!$robots['index']) {
            return ['state' => 'noindex'];
        }

        (new Generator($this->config, new MetaStore($this->db)))->build($page);
        $fingerprint = $this->fingerprint($page);
        $stamp       = sha1($fingerprint . $page->modified);
        $changed     = $reason === 'manual' || ($state['fp'] ?? '') !== $fingerprint;
        $announce    = $reason !== 'bulk' && ($state['page'] ?? '') !== $stamp;
        $known       = isset($state['fp']);
        $state       = ['fp' => $fingerprint, 'page' => $stamp, 'url' => $url, 'time' => time()] + $state;

        // A walk over a site that was never tracked only takes note.
        if ($url !== '' && !($reason === 'bulk' && !$known)) {
            if ($changed) {
                $this->purgePageCache();
                $facebook = $reason === 'manual' || $this->config->on('refresh_enabled', true) ? $this->facebook($url) : null;
                if ($facebook !== null) {
                    $state['facebook'] = $facebook;
                }
            }
            if (($changed || $announce) && $this->config->on('indexnow_enabled')) {
                $state['indexnow'] = $this->indexNow($url);
            }
        }
        $this->store->set('fp.' . $type . '.' . $id, $state);

        return ['state' => $changed ? 'refreshed' : 'unchanged'] + $state;
    }

    private function purgePageCache(): void
    {
        try {
            Factory::getContainer()->get(CacheControllerFactoryInterface::class)
                ->createCacheController('', ['defaultgroup' => 'page', 'cachebase' => JPATH_ROOT . '/cache', 'caching' => true])->cache->clean('page');
        } catch (\Throwable $e) {
            Log::add('seo page cache: ' . $e->getMessage(), Log::WARNING, 'uxstudio');
        }
    }

    /** @return array{ok:bool,message:string,time:int}|null null without keys */
    private function facebook(string $url): ?array
    {
        $app    = (string) preg_replace('/\D/', '', (string) $this->config->get('facebook_app_id'));
        $secret = (string) $this->config->get('facebook_app_secret');
        if ($app === '' || $secret === '') {
            return null;
        }
        $result = ($this->http ?? new Http())->post('https://graph.facebook.com/', http_build_query([
            'id' => $url, 'scrape' => 'true', 'access_token' => $app . '|' . $secret,
        ]), ['headers' => ['Content-Type' => 'application/x-www-form-urlencoded'], 'follow_redirects' => false, 'timeout' => 10]);
        $status  = (int) ($result['status'] ?? 0);
        $body    = json_decode((string) ($result['body'] ?? ''), true);
        $message = $status === 200 ? (string) ($body['title'] ?? 'OK') : (string) ($body['error']['message'] ?? 'HTTP ' . $status);

        return ['ok' => $status === 200, 'message' => mb_substr($message, 0, 200), 'time' => time()];
    }

    /** @return array{ok:bool,message:string,time:int} */
    private function indexNow(string $url): array
    {
        return (new IndexNow($this->store, $this->http))->submit([$url]);
    }

    private function cleanup(): void
    {
        if ($this->store->has('cleanup')) {
            return;
        }
        $this->store->set('cleanup', 1, 86400);
        $db   = $this->db;
        $rows = $db->setQuery(
            $db->createQuery()->select($db->quoteName('image_cache'))->from($db->quoteName(MetaStore::TABLE))->where($db->quoteName('image_cache') . ' IS NOT NULL')
        )->loadColumn() ?: [];
        Generator::cleanup(array_map(static fn ($json): string => (string) (MetaStore::decode($json)['file'] ?? ''), $rows));
    }
}
