<?php

namespace Ux1\UxStudio\Modules\InstagramFeed;

use Ux1\UxStudio\Core\ApiException;

\defined('_JEXEC') or die;

/**
 * YouTube and Pinterest content that needs no sign-in: public RSS, and for YouTube optionally the Data API with the
 * site's own key. Every address requested here is built from a validated handle or id on a fixed host; the address the
 * administrator typed is only parsed, never fetched.
 *
 * Items: id, type, image, video, embed, permalink, title, caption, time, likes, comments, views, duration.
 * Profile: username, name, avatar, banner, url, posts, followers, views.
 */
final class PublicFeeds
{
    /** Entries the public feeds return at most; a feed that long may have cut older ones off. */
    private const YOUTUBE_FEED   = 15;
    private const PINTEREST_FEED = 25;

    private const AGENT = 'Mozilla/5.0 (compatible; UX1Studio feed)';

    /** @param \Closure(string):string $t translator of UXS_INSTAGRAM_FEED_<key> */
    public function __construct(private Net $net, private \Closure $t)
    {
    }

    /** @return array{kind:string,ref:string}|null null = not a YouTube / Pinterest address */
    public static function parse(string $network, string $input): ?array
    {
        $input = trim($input);
        if (\strlen($input) > 500) {
            return null;
        }
        // "youtube.com/@name" without the scheme is as good as the full address.
        if (preg_match('~^(?:[a-z0-9-]+\.)?(?:youtube\.com|pinterest\.[a-z.]{2,6})/~i', $input)) {
            $input = 'https://' . $input;
        }
        if ($network === 'youtube') {
            if (preg_match('~[?&]list=([A-Za-z0-9_-]{10,64})~', $input, $m)) {
                return ['kind' => 'playlist', 'ref' => $m[1]];
            }
            if (preg_match('~^(?:https?://(?:www\.|m\.)?youtube\.com/channel/)?(UC[A-Za-z0-9_-]{22})(?:[/?].*)?$~', $input, $m)) {
                return ['kind' => 'channel', 'ref' => $m[1]];
            }
            if (preg_match('~^(?:https?://(?:www\.|m\.)?youtube\.com/)?@([\p{L}0-9_.-]{3,60})(?:[/?].*)?$~u', $input, $m)) {
                return ['kind' => 'handle', 'ref' => $m[1]];
            }

            return null;
        }
        if ($network === 'pinterest' && preg_match('~^(?:https?://(?:[a-z]{2,3}\.)?pinterest\.[a-z.]{2,6}/)?@?([A-Za-z0-9_]{3,60})(?:/([A-Za-z0-9_%-]{1,120}))?/?(?:\?.*)?$~', $input, $m)) {
            $board = $m[2] ?? '';
            $board = $board === '_created' || $board === '_saved' ? '' : $board;

            return ['kind' => $board === '' ? 'user' : 'board', 'ref' => $m[1] . ($board === '' ? '' : '/' . $board)];
        }

        return null;
    }

    /**
     * @param array{type:string,kind:string,ref:string} $source
     * @return array{items:array<int,array<string,mixed>>,profile:array<string,mixed>,ref:string,kind:string,complete:bool} complete = items are everything the source has
     * @throws ApiException
     */
    public function fetch(array $source, int $limit, string $apiKey = ''): array
    {
        if ($source['type'] === 'pinterest') {
            return $this->pinterest($source, $limit);
        }

        return $apiKey !== '' ? $this->youtubeApi($source, $limit, $apiKey) : $this->youtubeRss($source, $limit);
    }

    /** The public feed: the latest 15 videos with views and likes, no subscriber counts. */
    private function youtubeRss(array $source, int $limit): array
    {
        $kind = (string) $source['kind'];
        $ref  = (string) $source['ref'];
        $page = '';

        if ($kind !== 'playlist') {
            try {
                // The consent cookie skips the cookie screen in front of the channel page.
                $page = $this->read('https://www.youtube.com/' . ($kind === 'handle' ? '@' . rawurlencode($ref) : 'channel/' . $ref), ['Cookie' => 'SOCS=CAI; CONSENT=YES+1']);
            } catch (ApiException $e) {
                if ($kind === 'handle') {
                    throw $e;
                }
            }
            if ($kind === 'handle') {
                if (!preg_match('~(?:channel_id=|"externalId":"|"channelId":")(UC[A-Za-z0-9_-]{22})~', $page, $m)) {
                    throw $this->error('ERR_YT_CHANNEL', 404);
                }
                $ref  = $m[1];
                $kind = 'channel';
            }
        }

        $xml   = $this->xml('https://www.youtube.com/feeds/videos.xml?' . ($kind === 'playlist' ? 'playlist_id=' : 'channel_id=') . rawurlencode($ref));
        $items = [];
        foreach ($xml->entry as $entry) {
            $yt    = $entry->children('http://www.youtube.com/xml/schemas/2015');
            $group = $entry->children('http://search.yahoo.com/mrss/')->group;
            $id    = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $yt->videoId);
            if ($id === '' || !$group) {
                continue;
            }
            $media     = $group->children('http://search.yahoo.com/mrss/');
            $community = $media->community;
            $likes     = $community && $community->starRating ? (int) $community->starRating->attributes()->count : null;
            $views     = $community && $community->statistics ? (int) $community->statistics->attributes()->views : null;
            $items[]   = self::youtubeItem($id, (string) $entry->title, (string) $media->description, (string) $entry->published, ['likes' => $likes, 'views' => $views]);
            if (\count($items) >= $limit) {
                break;
            }
        }

        $name    = (string) $xml->title;
        $profile = [
            // A playlist goes by its own title, so it can be told from its channel.
            'username' => $kind === 'playlist' ? $name : (string) ($xml->author->name ?? $name),
            'name'     => $name,
            'url'      => $kind === 'playlist' ? 'https://www.youtube.com/playlist?list=' . $ref : 'https://www.youtube.com/channel/' . $ref,
        ];
        if ($page !== '' && preg_match('~<meta property="og:image" content="([^"]+)"~', $page, $m)) {
            $profile['avatar'] = html_entity_decode($m[1]);
        }

        $all = \count($xml->entry);

        return ['items' => $items, 'profile' => $profile, 'ref' => $ref, 'kind' => $kind, 'complete' => $all < self::YOUTUBE_FEED && $all <= $limit];
    }

    /** @param array<string,mixed> $numbers @return array<string,mixed> */
    private static function youtubeItem(string $id, string $title, string $text, string $time, array $numbers): array
    {
        return $numbers + [
            'id'        => $id,
            'type'      => 'VIDEO',
            'image'     => 'https://i.ytimg.com/vi/' . $id . '/hqdefault.jpg',
            'video'     => '',
            'embed'     => 'https://www.youtube-nocookie.com/embed/' . $id,
            'permalink' => 'https://www.youtube.com/watch?v=' . $id,
            'title'     => $title,
            'caption'   => $text,
            'time'      => (int) strtotime($time),
            'likes'     => null,
            'comments'  => null,
            'views'     => null,
            'duration'  => null,
        ];
    }

    private function youtubeApi(array $source, int $limit, string $key): array
    {
        $kind    = (string) $source['kind'];
        $ref     = (string) $source['ref'];
        $profile = [];
        $uploads = '';

        if ($kind === 'playlist') {
            $item = $this->api('playlists', ['part' => 'snippet,contentDetails', 'id' => $ref], $key)['items'][0] ?? null;
            if (!$item) {
                throw $this->error('ERR_YT_PLAYLIST', 404);
            }
            $uploads = $ref;
            $profile = [
                'username' => (string) ($item['snippet']['title'] ?? ''),
                'name'     => (string) ($item['snippet']['channelTitle'] ?? ''),
                'url'      => 'https://www.youtube.com/playlist?list=' . $ref,
                'posts'    => (int) ($item['contentDetails']['itemCount'] ?? 0),
            ];
        } else {
            $query   = ['part' => 'snippet,statistics,contentDetails,brandingSettings'] + ($kind === 'handle' ? ['forHandle' => '@' . $ref] : ['id' => $ref]);
            $channel = $this->api('channels', $query, $key)['items'][0] ?? null;
            if (!$channel || !preg_match('/^UC[A-Za-z0-9_-]{22}$/', (string) ($channel['id'] ?? ''))) {
                throw $this->error('ERR_YT_CHANNEL', 404);
            }
            $ref     = (string) $channel['id'];
            $kind    = 'channel';
            $uploads = (string) ($channel['contentDetails']['relatedPlaylists']['uploads'] ?? '');
            $stats   = $channel['statistics'] ?? [];
            $banner  = (string) ($channel['brandingSettings']['image']['bannerExternalUrl'] ?? '');
            $profile = [
                'username'  => (string) ($channel['snippet']['title'] ?? ''),
                'name'      => (string) ($channel['snippet']['customUrl'] ?? ''),
                'avatar'    => (string) ($channel['snippet']['thumbnails']['medium']['url'] ?? ''),
                'banner'    => $banner !== '' ? $banner . '=w1600' : '',
                'url'       => 'https://www.youtube.com/channel/' . $ref,
                'posts'     => (int) ($stats['videoCount'] ?? 0),
                'followers' => empty($stats['hiddenSubscriberCount']) ? (int) ($stats['subscriberCount'] ?? 0) : null,
                'views'     => (int) ($stats['viewCount'] ?? 0),
            ];
        }

        $ids  = [];
        $list = $this->api('playlistItems', ['part' => 'contentDetails', 'playlistId' => $uploads, 'maxResults' => (string) min(50, $limit)], $key);
        foreach ((array) ($list['items'] ?? []) as $entry) {
            $ids[] = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($entry['contentDetails']['videoId'] ?? ''));
        }
        $items = [];
        if ($ids = array_filter($ids)) {
            foreach ((array) ($this->api('videos', ['part' => 'snippet,statistics,contentDetails', 'id' => implode(',', $ids)], $key)['items'] ?? []) as $video) {
                $stats = $video['statistics'] ?? [];
                $id    = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($video['id'] ?? ''));
                if ($id === '') {
                    continue;
                }
                $items[] = self::youtubeItem($id, (string) ($video['snippet']['title'] ?? ''), (string) ($video['snippet']['description'] ?? ''), (string) ($video['snippet']['publishedAt'] ?? ''), [
                    'likes'    => isset($stats['likeCount']) ? (int) $stats['likeCount'] : null,
                    'comments' => isset($stats['commentCount']) ? (int) $stats['commentCount'] : null,
                    'views'    => isset($stats['viewCount']) ? (int) $stats['viewCount'] : null,
                    'duration' => self::seconds((string) ($video['contentDetails']['duration'] ?? '')),
                ]);
            }
        }

        return ['items' => $items, 'profile' => $profile, 'ref' => $ref, 'kind' => $kind, 'complete' => empty($list['nextPageToken'])];
    }

    /** @param array<string,string> $query @return array<string,mixed> */
    private function api(string $endpoint, array $query, string $key): array
    {
        // The key travels in a header and the request is never redirected.
        $res  = $this->net->api('GET', 'https://www.googleapis.com/youtube/v3/' . $endpoint . '?' . http_build_query($query), ['X-Goog-Api-Key' => $key]);
        $data = json_decode($res['body'], true);
        if ($res['status'] !== 200 || !\is_array($data)) {
            $msg = \is_array($data) ? mb_substr(strip_tags(str_replace($key, '***', (string) ($data['error']['message'] ?? ''))), 0, 200) : '';
            throw new ApiException('YouTube: ' . ($msg !== '' ? $msg : 'HTTP ' . $res['status']), 502, 'network');
        }

        return $data;
    }

    /** ISO 8601 duration (PT1H2M3S) to seconds. */
    private static function seconds(string $iso): ?int
    {
        if (!preg_match('/^P(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/', $iso, $m)) {
            return null;
        }

        return (int) ($m[1] ?? 0) * 86400 + (int) ($m[2] ?? 0) * 3600 + (int) ($m[3] ?? 0) * 60 + (int) ($m[4] ?? 0);
    }

    private function pinterest(array $source, int $limit): array
    {
        $ref   = (string) $source['ref'];
        $xml   = $this->xml($source['kind'] === 'board' ? "https://www.pinterest.com/{$ref}.rss" : "https://www.pinterest.com/{$ref}/feed.rss");
        $items = [];
        foreach ($xml->channel->item as $entry) {
            if (!preg_match('~/pin/(\d+)~', (string) $entry->link, $pin)) {
                continue;
            }
            $html  = (string) $entry->description;
            $image = preg_match('~<img[^>]+src="(https://i\.pinimg\.com/[^"]+)"~', $html, $img) ? str_replace('/236x/', '/736x/', $img[1]) : '';
            $text  = trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));
            $title = trim((string) $entry->title);

            $items[] = [
                'id' => $pin[1], 'type' => 'IMAGE', 'image' => $image, 'video' => '', 'embed' => '',
                'permalink' => 'https://www.pinterest.com/pin/' . $pin[1] . '/', 'title' => $title, 'caption' => $text !== '' ? $text : $title,
                'time' => (int) strtotime((string) $entry->pubDate), 'likes' => null, 'comments' => null, 'views' => null, 'duration' => null,
            ];
            if (\count($items) >= $limit) {
                break;
            }
        }

        $all = \count($xml->channel->item);

        return [
            'complete' => $all < self::PINTEREST_FEED && $all <= $limit,
            'items'   => $items,
            'profile' => ['username' => (string) $xml->channel->title, 'name' => '', 'url' => 'https://www.pinterest.com/' . $ref . '/'],
            'ref'     => $ref,
            'kind'    => (string) $source['kind'],
        ];
    }

    /** @param array<string,string> $headers */
    private function read(string $url, array $headers = []): string
    {
        $res = $this->net->page($url, $headers + ['User-Agent' => self::AGENT]);
        if ($res['status'] !== 200) {
            throw new ApiException(sprintf('HTTP %d', $res['status']), 502, 'network');
        }

        return $res['body'];
    }

    private function xml(string $url): \SimpleXMLElement
    {
        if (!\function_exists('simplexml_load_string')) {
            throw $this->error('ERR_SIMPLEXML', 500);
        }
        $body = $this->read($url);
        // RSS feeds carry no document type; refusing one keeps entity tricks out.
        if (stripos($body, '<!DOCTYPE') !== false) {
            throw $this->error('ERR_ANSWER', 502);
        }
        $previous = libxml_use_internal_errors(true);
        $xml      = simplexml_load_string($body, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($xml === false) {
            throw $this->error('ERR_ANSWER', 502);
        }

        return $xml;
    }

    private function error(string $key, int $status): ApiException
    {
        return new ApiException(($this->t)($key), $status, 'network');
    }
}
