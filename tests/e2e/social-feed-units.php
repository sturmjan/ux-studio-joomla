<?php
/**
 * Pure parts of Social Feed without Joomla and without the network:  php tests/e2e/social-feed-units.php
 * (address parsing, TikTok / LinkedIn readers against mocks/social-net.php, post normalisation, renderer escaping).
 */
define('_JEXEC', 1);

$base = __DIR__ . '/../../packages/lib_uxstudio/src';
require $base . '/Core/ApiException.php';
require __DIR__ . '/mocks/social-net.php';
foreach (['Item', 'Networks', 'Accounts', 'PublicFeeds', 'FeedRenderer', 'Broker'] as $class) {
    require $base . '/Modules/InstagramFeed/' . $class . '.php';
}

use Ux1\UxStudio\Modules\InstagramFeed\{Accounts, Broker, FeedRenderer, Item, Net, PublicFeeds};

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

exit($failed ? 1 : 0);
