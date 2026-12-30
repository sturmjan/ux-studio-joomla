<?php
/**
 * Pure parts of Social Feed without Joomla and without the network:  php tests/e2e/social-feed-units.php
 * (address parsing, TikTok / LinkedIn readers against mocks/social-net.php, post normalisation, renderer escaping).
 */
namespace Joomla\Database {
    interface DatabaseInterface
    {
    }
}

namespace {

define('_JEXEC', 1);

define('JPATH_ROOT', sys_get_temp_dir() . '/uxs-sf-units-' . getmypid());
$base = __DIR__ . '/../../packages/lib_uxstudio/src';
require $base . '/Core/ApiException.php';
require __DIR__ . '/mocks/social-net.php';
foreach (['Item', 'Networks', 'Accounts', 'PublicFeeds', 'FeedRenderer', 'Broker', 'ImageCache', 'Syncer', 'SourceStore'] as $class) {
    require $base . '/Modules/InstagramFeed/' . $class . '.php';
}

use Ux1\UxStudio\Modules\InstagramFeed\{Accounts, Broker, FeedRenderer, ImageCache, Item, Net, PublicFeeds, SourceStore, Syncer};

$failed = 0;
$ok     = static function (bool $condition, string $what) use (&$failed): void {
    echo($condition ? 'PASS ' : 'FAIL ') . $what . PHP_EOL;
    $failed += $condition ? 0 : 1;
};

$ok(PublicFeeds::parse('youtube', 'youtube.com/@name')['kind'] === 'handle', 'handle without scheme');
$ok(PublicFeeds::parse('youtube', 'https://evil.example/@name') === null, 'foreign host refused');
$ok(PublicFeeds::parse('pinterest', 'https://www.pinterest.com/a_b/_saved/')['kind'] === 'user', 'pinterest profile');

$accounts = new Accounts(new Net(null));
$tt       = $accounts->fetch(['type' => 'tiktok', 'ref' => 'x'], 10, 't');
$row      = Item::fromSocial('tiktok-1', $tt['items'][0]);
$ok($row['media_type'] === 'VIDEO' && $row['embed_url'] === '' && $row['duration'] === 12, 'TikTok video, foreign player dropped');
$li = $accounts->fetch(['type' => 'linkedin', 'ref' => '123'], 10, 't');
$ok($li['items'][0]['caption'] === 'News #work (now)' && $li['items'][0]['type'] === 'TEXT', 'LinkedIn commentary decoded');
$ok(Item::fromSocial('linkedin-1', $li['items'][0])['instagram_id'] === 'urn:li:share:42', 'LinkedIn id kept');

$long = Item::fromSocial('x', ['id' => '1', 'image' => 'https://a.test/' . str_repeat('a', 3000), 'time' => 99999999999]);
$ok($long !== null && $long['thumbnail_url'] === '' && $long['media_timestamp'] === null, 'over-long address and absurd date do not drop the post');
$ok(Broker::safeAuthUrl('javascript:alert(1)') === '' && Broker::safeAuthUrl('http://evil.example/') === '', 'sign-in address must be https');

$config = FeedRenderer::normalize(['theme' => '<x>', 'custom_css' => 'a:b}</style><script>', 'custom_js' => '</script><!--', 'accent' => 'red;x', 'item_limit' => 9999]);
$ok($config['theme'] === 'grid' && $config['accent'] === '#0095f6' && $config['item_limit'] === 200, 'config clamped');
$ok(!preg_match('/[{}<>]/', $config['custom_css']) && stripos($config['custom_js'], '</script') === false && !str_contains($config['custom_js'], '<!--'), 'custom code cannot leave its element');

$renderer = new FeedRenderer(static fn (string $k): string => $k, new DateTimeZone('UTC'));
$profile  = ['network' => 'instagram', 'username' => '"><img onerror=1>', 'name' => '', 'avatar' => 'javascript:1', 'banner' => '', 'url' => 'http://a.test', 'posts' => null, 'followers' => null, 'follows' => null, 'views' => null];
$item     = ['source' => 'instagram', 'profile' => $profile, 'image' => 'https://a.test/1.jpg', 'video' => '', 'embed' => '', 'permalink' => 'javascript:alert(1)', 'title' => '', 'caption' => '<script>x</script> #a', 'type' => 'IMAGE', 'time' => 0, 'likes' => 1, 'comments' => null, 'views' => null, 'duration' => null];
$html     = $renderer->render(FeedRenderer::normalize(['header' => 'profile', 'show_caption' => 1, 'click' => 'popup']), [$item], ['instagram' => $profile])['html'];
$ok(!str_contains($html, '<script') && !str_contains($html, '<img onerror') && !str_contains($html, 'javascript:') && !str_contains($html, 'style='), 'markup escaped, no script address, no inline style');

// Only a complete answer may remove older posts.
$public = new PublicFeeds(new Net(null), static fn (string $k): string => $k);
$ok($public->fetch(['type' => 'youtube', 'kind' => 'channel', 'ref' => 'UCaaaaaaaaaaaaaaaaaaaaaa'], 25)['complete'] === true, 'a short YouTube feed is complete');
$ok($public->fetch(['type' => 'youtube', 'kind' => 'channel', 'ref' => 'UCaaaaaaaaaaaaaaaaaaaaaa'], 1)['complete'] === false, 'a feed cut by the limit is not');
$ok($accounts->fetch(['type' => 'facebook', 'ref' => '555'], 25, 't')['complete'] === true && $li['complete'] === true, 'account readers tell the same');

// A full cache is told apart from a failed download.
$full = new ImageCache(new Net(null), 1);
$ok($full->store('a', 'https://cdn.mock.test/a.png') !== '' && !$full->isFull(), 'room for the first image');
$ok($full->store('b', 'https://cdn.mock.test/b.png') === '' && $full->isFull(), 'full cache reported');
array_map('unlink', glob(ImageCache::dir() . '/*') ?: []);
@rmdir(ImageCache::dir());
@rmdir(JPATH_ROOT . '/media');
@rmdir(JPATH_ROOT);

// One broken source and running out of time are reported, the others still run.
$run = Syncer::each(['a' => ['synced_at' => '2026-01-02'], 'b' => ['synced_at' => '2026-01-01'], 'c' => []], time() + 60, static function (string $key): array {
    if ($key === 'b') {
        throw new \RuntimeException('broken');
    }
    return ['fetched' => 1];
}, 'left out');
$ok($run['done'] === 2 && $run['totals']['fetched'] === 2 && $run['errors'] === [['source' => 'b', 'message' => 'broken']] && $run['skipped'] === 0, 'a broken source does not stop the others');
$order = [];
Syncer::each(['new' => ['synced_at' => '2026-01-02'], 'old' => ['synced_at' => '2026-01-01']], time() + 60, static function (string $key) use (&$order): array {
    $order[] = $key;
    return [];
}, '');
$ok($order === ['old', 'new'], 'the longest waiting source goes first');
$run = Syncer::each(['a' => [], 'b' => []], time() - 1, static fn (): array => [], 'left out');
$ok($run['skipped'] === 2 && $run['done'] === 0 && $run['errors'][1] === ['source' => 'b', 'message' => 'left out'], 'sources left out are listed');

// A failed read is not "nothing connected".
$db = new class implements \Joomla\Database\DatabaseInterface {
    public array $tables = [];
    public function createQuery(): object
    {
        return new class {
            public function __call(string $name, array $args): static
            {
                return $this;
            }
        };
    }
    public function quoteName(mixed $name): mixed
    {
        return $name;
    }
    public function setQuery(mixed $query): never
    {
        throw new \RuntimeException('read failed');
    }
    public function replacePrefix(string $name): string
    {
        return str_replace('#__', 'jos_', $name);
    }
    public function getTableList(): array
    {
        return $this->tables;
    }
};
$ok((new SourceStore($db))->all() === [], 'no table yet = no sources');
$db->tables = ['jos_uxstudio_social_sources'];
try {
    (new SourceStore($db))->all();
    $ok(false, 'a failed read is thrown');
} catch (\RuntimeException $e) {
    $ok($e->getMessage() === 'read failed', 'a failed read is thrown');
}

// Rights are asked for on the component, like the routes do.
$module = (string) file_get_contents($base . '/Modules/InstagramFeed/Module.php');
$ok(!str_contains($module, "authorise('core.admin')") && substr_count($module, "authorise('core.admin', 'com_uxstudio')") === 4, 'permission checks name the component');

exit($failed ? 1 : 0);
}
