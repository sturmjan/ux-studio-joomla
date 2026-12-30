<?php
// TEMPORARY test double of Net (no request leaves the machine). Loaded by defines.php of the test sites only.
namespace Ux1\UxStudio\Modules\InstagramFeed;

final class Net
{
    public const MAX_BYTES = 5242880;

    public function __construct($http)
    {
    }

    private static function log(string $line): void
    {
        file_put_contents(sys_get_temp_dir() . '/uxs-social-net.log', $line . "\n", FILE_APPEND);
    }

    private static function json(array $d, int $status = 200): array
    {
        return ['status' => $status, 'body' => json_encode($d)];
    }

    public function api(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        self::log($method . ' ' . preg_replace('/access_token=[^&]+/', 'access_token=***', $url));
        $p    = parse_url($url);
        $host = $p['host'];
        $path = $p['path'];
        parse_str($p['query'] ?? '', $q);
        $img = static fn (string $n) => 'https://cdn.mock.test/' . $n . '.png';
        if ($host === 'graph.instagram.com') {
            if (is_file(sys_get_temp_dir() . '/uxs-social-lost')) {
                return self::json(['error' => ['message' => 'Session has expired', 'code' => 190]], 401);
            }
            if ($path === '/refresh_access_token') {
                return self::json(['access_token' => 'mock-ig-token2-SECRET', 'expires_in' => 5184000]);
            }
            if ($path === '/me') {
                return self::json(['username' => 'mock.studio', 'name' => 'Mock Studio', 'account_type' => 'BUSINESS', 'profile_picture_url' => $img('igavatar'), 'media_count' => 3, 'followers_count' => 1234, 'follows_count' => 5]);
            }
            return self::json(['data' => [
                ['id' => '101', 'media_type' => 'IMAGE', 'media_url' => $img('ig1'), 'permalink' => 'https://www.instagram.com/p/a/', 'caption' => 'First #sample <script>alert(1)</script> @friend', 'timestamp' => '2026-12-20T10:00:00+0000', 'like_count' => 12, 'comments_count' => 2],
                ['id' => '102', 'media_type' => 'VIDEO', 'media_url' => 'https://cdn.mock.test/v.mp4', 'thumbnail_url' => $img('ig2'), 'permalink' => 'https://www.instagram.com/p/b/', 'caption' => 'Video post', 'timestamp' => 'not a date', 'like_count' => 3],
                ['id' => '103', 'media_type' => 'CAROUSEL_ALBUM', 'media_url' => $img('ig3'), 'permalink' => 'javascript:alert(1)', 'caption' => 'Album " onmouseover="x', 'timestamp' => '2026-12-22T10:00:00+0000'],
            ]]);
        }
        if ($host === 'graph.facebook.com') {
            if (str_ends_with($path, '/published_posts')) {
                if (is_file(sys_get_temp_dir() . '/uxs-social-fb-one')) {
                    return self::json(['data' => [['id' => '555_1', 'message' => 'Facebook text only post #news', 'created_time' => '2026-12-21T09:00:00+0000', 'permalink_url' => 'https://www.facebook.com/555/posts/1']]]);
                }
                return self::json(['data' => [
                    ['id' => '555_1', 'message' => 'Facebook text only post #news', 'created_time' => '2026-12-21T09:00:00+0000', 'permalink_url' => 'https://www.facebook.com/555/posts/1', 'reactions' => ['summary' => ['total_count' => 7]]],
                    ['id' => '555_2', 'message' => 'Facebook photo', 'created_time' => '2026-12-19T09:00:00+0000', 'permalink_url' => 'https://www.facebook.com/555/posts/2', 'full_picture' => $img('fb2')],
                ]]);
            }
            return self::json(['name' => 'Mock Page', 'username' => 'mockpage', 'link' => 'https://www.facebook.com/mockpage', 'followers_count' => 321, 'picture' => ['data' => ['url' => $img('fbavatar')]]]);
        }
        if ($host === 'open.tiktokapis.com') {
            if ($path === '/v2/user/info/') {
                return self::json(['data' => ['user' => ['username' => 'mocktok', 'display_name' => 'Mock Tok', 'follower_count' => 5]]]);
            }
            return self::json(['data' => ['videos' => [['id' => '7001', 'title' => 'Short', 'cover_image_url' => $img('tt'), 'share_url' => 'https://www.tiktok.com/@mocktok/video/7001', 'embed_link' => 'https://evil.example/embed', 'create_time' => 1798000000, 'like_count' => 4, 'duration' => 12]], 'has_more' => false]]);
        }
        if ($host === 'api.linkedin.com') {
            if (str_starts_with($path, '/rest/organizations/')) {
                return self::json(['localizedName' => 'Mock Company', 'vanityName' => 'mockco']);
            }
            if ($path === '/rest/posts') {
                return self::json(['elements' => [['id' => 'urn:li:share:42', 'commentary' => 'News {hashtag|\\#|work} \\(now\\)', 'publishedAt' => 1798000000000]]]);
            }
        }
        return self::json(['error' => ['message' => 'unknown mock url ' . $url]], 404);
    }

    public function page(string $url, array $headers = [], int $maxBytes = self::MAX_BYTES): array
    {
        self::log('PAGE ' . $url);
        // Something that happens while a synchronisation is downloading: SQL of the test, run once at the first image of a pin.
        $during = sys_get_temp_dir() . '/uxs-social-during';
        if (str_contains($url, 'pinimg') && is_file($during)) {
            $db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
            foreach (array_filter(array_map('trim', explode(';', (string) file_get_contents($during)))) as $query) {
                $db->setQuery($query)->execute();
            }
            unlink($during);
        }
        $p = parse_url($url);
        if (str_ends_with($p['path'], '.png') || str_ends_with($p['path'], '.jpg')) {
            $im = imagecreatetruecolor(600, 600);
            $h  = crc32($url);
            imagefill($im, 0, 0, imagecolorallocate($im, $h & 200, ($h >> 8) & 200, ($h >> 16) & 200));
            imagefilledellipse($im, 420, 180, 200, 200, imagecolorallocate($im, 240, 240, 240));
            ob_start();
            imagepng($im);
            return ['status' => 200, 'body' => ob_get_clean()];
        }
        if (str_contains($url, 'youtube.com/feeds')) {
            $e = '';
            foreach (['aaa111', 'bbb222'] as $i => $id) {
                $e .= "<entry><yt:videoId>$id</yt:videoId><title>Mock video $i</title><published>2026-12-1{$i}T08:00:00+00:00</published><media:group><media:description>Desc $i https://example.com</media:description><media:community><media:starRating count=\"9\"/><media:statistics views=\"15000\"/></media:community></media:group></entry>";
            }
            return ['status' => 200, 'body' => '<?xml version="1.0"?><feed xmlns:yt="http://www.youtube.com/xml/schemas/2015" xmlns:media="http://search.yahoo.com/mrss/" xmlns="http://www.w3.org/2005/Atom"><title>Mock Channel</title><author><name>Mock Channel</name></author>' . $e . '</feed>'];
        }
        if (str_contains($url, 'youtube.com/')) {
            return ['status' => 200, 'body' => '<meta property="og:image" content="https://cdn.mock.test/ytavatar.png">"externalId":"UCaaaaaaaaaaaaaaaaaaaaaa"'];
        }
        if (str_contains($url, 'pinterest.com/')) {
            if (str_contains($url, 'missing')) {
                return ['status' => 404, 'body' => ''];
            }
            return ['status' => 200, 'body' => '<?xml version="1.0"?><rss version="2.0"><channel><title>Mock Board</title><item><title>Pin one</title><link>https://www.pinterest.com/pin/900001/</link><description>&lt;img src="https://i.pinimg.com/236x/a.jpg"&gt; Pin text</description><pubDate>garbage</pubDate></item></channel></rss>'];
        }
        return ['status' => 404, 'body' => ''];
    }
}
