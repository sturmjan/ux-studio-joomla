<?php

namespace Ux1\UxStudio\Modules\InstagramFeed;

use Ux1\UxStudio\Core\ApiException;

\defined('_JEXEC') or die;

/**
 * Content of signed-in accounts (Facebook page, TikTok account, LinkedIn company page), read with the token stored on
 * this site. Items and profiles have the shape of PublicFeeds.
 */
final class Accounts
{
    private const FACEBOOK         = 'https://graph.facebook.com/v23.0/';
    private const TIKTOK           = 'https://open.tiktokapis.com/v2/';
    private const LINKEDIN         = 'https://api.linkedin.com/rest/';
    private const LINKEDIN_VERSION = '202611';
    /** Picture lookups of one LinkedIn synchronisation (one request each). */
    private const LINKEDIN_ASSETS = 40;

    public function __construct(private Net $net)
    {
    }

    /**
     * @param array{type:string,ref:string} $source
     * @return array{items:array<int,array<string,mixed>>,profile:array<string,mixed>,complete:bool} complete = items are
     *         everything the account has
     * @throws ApiException
     */
    public function fetch(array $source, int $limit, string $token): array
    {
        $ref = (string) $source['ref'];

        return match ($source['type']) {
            'facebook' => $this->facebook($ref, $limit, $token),
            'tiktok'   => $this->tiktok($limit, $token),
            'linkedin' => $this->linkedin($ref, $limit, $token),
            default    => throw new ApiException('Unknown network.', 400, 'network'),
        };
    }

    private function facebook(string $page, int $limit, string $token): array
    {
        if (!ctype_digit($page)) {
            throw new ApiException('Unknown page.', 400, 'network');
        }
        $info   = $this->get(self::FACEBOOK . $page . '?fields=' . rawurlencode('name,username,link,fan_count,followers_count,picture.type(large){url},cover{source}'), $token);
        $fields = 'id,message,created_time,permalink_url,full_picture,attachments{media_type,title,media},reactions.limit(0).summary(total_count)';
        $base   = self::FACEBOOK . $page . '/published_posts?limit=' . min(100, $limit) . '&fields=';
        try {
            $posts = $this->get($base . rawurlencode($fields . ',comments.limit(0).summary(total_count)'), $token);
        } catch (ApiException $e) {
            // Comment counts need one more permission; the posts themselves do not.
            $posts = $this->get($base . rawurlencode($fields), $token);
        }

        $items = [];
        foreach ((array) ($posts['data'] ?? []) as $post) {
            $attachment = $post['attachments']['data'][0] ?? [];
            $kind       = (string) ($attachment['media_type'] ?? '');
            $image      = (string) ($post['full_picture'] ?? '');
            $caption    = (string) ($post['message'] ?? '');
            if ($caption === '' && $image === '') {
                continue;
            }
            $type    = $kind === 'video' ? 'VIDEO' : ($kind === 'album' ? 'CAROUSEL_ALBUM' : ($image === '' ? 'TEXT' : 'IMAGE'));
            $link    = (string) ($post['permalink_url'] ?? '');
            $items[] = [
                'id' => (string) ($post['id'] ?? ''), 'type' => $type, 'image' => $image, 'video' => '',
                'embed' => $type === 'VIDEO' && $link !== '' ? 'https://www.facebook.com/plugins/video.php?show_text=false&href=' . rawurlencode($link) : '',
                'permalink' => $link, 'title' => (string) ($attachment['title'] ?? ''), 'caption' => $caption,
                'time' => (int) strtotime((string) ($post['created_time'] ?? '')),
                'likes' => isset($post['reactions']['summary']['total_count']) ? (int) $post['reactions']['summary']['total_count'] : null,
                'comments' => isset($post['comments']['summary']['total_count']) ? (int) $post['comments']['summary']['total_count'] : null,
                'views' => null, 'duration' => null,
            ];
        }

        return ['items' => $items, 'complete' => empty($posts['paging']['next']), 'profile' => [
            'username'  => (string) ($info['name'] ?? ''),
            'name'      => (string) ($info['username'] ?? ''),
            'avatar'    => (string) ($info['picture']['data']['url'] ?? ''),
            'banner'    => (string) ($info['cover']['source'] ?? ''),
            'url'       => (string) ($info['link'] ?? 'https://www.facebook.com/' . $page),
            'followers' => isset($info['followers_count']) ? (int) $info['followers_count'] : (isset($info['fan_count']) ? (int) $info['fan_count'] : null),
        ]];
    }

    private function tiktok(int $limit, string $token): array
    {
        $user   = (array) ($this->get(self::TIKTOK . 'user/info/?fields=display_name,username,avatar_url,profile_deep_link,follower_count,following_count,video_count', $token)['data']['user'] ?? []);
        $items  = [];
        $cursor = null;
        $pages  = 0;
        $fields = 'id,title,video_description,cover_image_url,share_url,embed_link,create_time,like_count,comment_count,view_count,duration';
        do {
            $body = ['max_count' => min(20, $limit - \count($items))] + ($cursor !== null ? ['cursor' => $cursor] : []);
            $page = $this->decode($this->net->api('POST', self::TIKTOK . 'video/list/?fields=' . $fields, ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json'], (string) json_encode($body)), $token);
            foreach ((array) ($page['data']['videos'] ?? []) as $video) {
                $items[] = [
                    'id' => (string) ($video['id'] ?? ''), 'type' => 'VIDEO', 'image' => (string) ($video['cover_image_url'] ?? ''), 'video' => '',
                    'embed' => (string) ($video['embed_link'] ?? ''), 'permalink' => (string) ($video['share_url'] ?? ''),
                    'title' => (string) ($video['title'] ?? ''), 'caption' => (string) ($video['video_description'] ?? ''),
                    'time' => (int) ($video['create_time'] ?? 0),
                    'likes' => isset($video['like_count']) ? (int) $video['like_count'] : null,
                    'comments' => isset($video['comment_count']) ? (int) $video['comment_count'] : null,
                    'views' => isset($video['view_count']) ? (int) $video['view_count'] : null,
                    'duration' => isset($video['duration']) ? (int) $video['duration'] : null,
                ];
            }
            $cursor = $page['data']['cursor'] ?? null;
        } while (++$pages < 5 && !empty($page['data']['has_more']) && $cursor !== null && \count($items) < $limit && !empty($page['data']['videos']));

        return ['items' => \array_slice($items, 0, $limit), 'complete' => empty($page['data']['has_more']) && \count($items) <= $limit, 'profile' => [
            'username'  => (string) ($user['username'] ?? $user['display_name'] ?? ''),
            'name'      => (string) ($user['display_name'] ?? ''),
            'avatar'    => (string) ($user['avatar_url'] ?? ''),
            'url'       => (string) ($user['profile_deep_link'] ?? ''),
            'followers' => isset($user['follower_count']) ? (int) $user['follower_count'] : null,
            'follows'   => isset($user['following_count']) ? (int) $user['following_count'] : null,
            'posts'     => isset($user['video_count']) ? (int) $user['video_count'] : null,
        ]];
    }

    private function linkedin(string $organization, int $limit, string $token): array
    {
        if (!ctype_digit($organization)) {
            throw new ApiException('Unknown company page.', 400, 'network');
        }
        $headers = ['LinkedIn-Version' => self::LINKEDIN_VERSION, 'X-Restli-Protocol-Version' => '2.0.0'];
        $info    = $this->get(self::LINKEDIN . 'organizations/' . $organization, $token, $headers);
        $author  = rawurlencode('urn:li:organization:' . $organization);
        $posts   = $this->get(self::LINKEDIN . 'posts?q=author&author=' . $author . '&count=' . min(100, $limit), $token, $headers + ['X-RestLi-Method' => 'FINDER']);

        $items   = [];
        $lookups = 0;
        foreach ((array) ($posts['elements'] ?? []) as $post) {
            $urn = (string) ($post['id'] ?? '');
            if (!preg_match('/^urn:li:[A-Za-z]+:\d+$/', $urn)) {
                continue;
            }
            $content = (array) ($post['content'] ?? []);
            $media   = (string) ($content['media']['id'] ?? $content['multiImage']['images'][0]['id'] ?? $content['article']['thumbnail'] ?? '');
            $image   = '';
            $type    = 'TEXT';
            if (str_starts_with($media, 'urn:li:image:') && $lookups++ < self::LINKEDIN_ASSETS) {
                $image = (string) ($this->asset('images/', $media, $token, $headers)['downloadUrl'] ?? '');
                $type  = isset($content['multiImage']) ? 'CAROUSEL_ALBUM' : 'IMAGE';
            } elseif (str_starts_with($media, 'urn:li:video:') && $lookups++ < self::LINKEDIN_ASSETS) {
                $image = (string) ($this->asset('videos/', $media, $token, $headers)['thumbnail'] ?? '');
                $type  = 'VIDEO';
            }
            // LinkedIn escapes reserved characters and writes hashtags as {hashtag|\#|name}.
            $text = (string) preg_replace('/\{hashtag\|\\\\?#\|([^}]*)\}/u', '#$1', (string) ($post['commentary'] ?? ''));
            $text = (string) preg_replace('/@\[([^\]]*)\]\(urn:li:[^)]*\)/u', '$1', $text);
            $text = (string) preg_replace('/\\\\([\\\\|{}@\[\]()<>#*_~])/', '$1', $text);

            $items[] = [
                'id' => $urn, 'type' => $image === '' ? 'TEXT' : $type, 'image' => $image, 'video' => '', 'embed' => '',
                'permalink' => 'https://www.linkedin.com/feed/update/' . $urn . '/', 'title' => (string) ($content['article']['title'] ?? ''),
                'caption' => $text, 'time' => (int) (($post['publishedAt'] ?? $post['createdAt'] ?? 0) / 1000),
                'likes' => null, 'comments' => null, 'views' => null, 'duration' => null,
            ];
        }

        $vanity = (string) ($info['vanityName'] ?? $organization);
        $logo   = '';
        if (preg_match('/^urn:li:(?:digitalmediaAsset|image):([A-Za-z0-9_-]+)$/', (string) ($info['logoV2']['cropped'] ?? $info['logoV2']['original'] ?? ''), $m)) {
            $logo = (string) ($this->asset('images/', 'urn:li:image:' . $m[1], $token, $headers)['downloadUrl'] ?? '');
        }

        return ['items' => $items, 'complete' => \count((array) ($posts['elements'] ?? [])) < min(100, $limit), 'profile' => [
            'username' => (string) ($info['localizedName'] ?? $vanity),
            'name'     => '',
            'avatar'   => $logo,
            'url'      => 'https://www.linkedin.com/company/' . rawurlencode($vanity) . '/',
        ]];
    }

    /** A picture that cannot be looked up only leaves the post without it. @return array<string,mixed> */
    private function asset(string $edge, string $urn, string $token, array $headers): array
    {
        try {
            return $this->get(self::LINKEDIN . $edge . rawurlencode($urn), $token, $headers);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** @param array<string,string> $headers @return array<string,mixed> */
    private function get(string $url, string $token, array $headers = []): array
    {
        return $this->decode($this->net->api('GET', $url, ['Authorization' => 'Bearer ' . $token] + $headers), $token);
    }

    /** @param array{status:int,body:string} $res @return array<string,mixed> */
    private function decode(array $res, string $token): array
    {
        $data = json_decode($res['body'], true);
        if ($res['status'] < 200 || $res['status'] >= 300 || !\is_array($data)) {
            $msg = \is_array($data) ? (string) ($data['error']['message'] ?? $data['message'] ?? '') : '';
            $msg = mb_substr(strip_tags(str_replace($token, '***', $msg)), 0, 200);
            throw new ApiException($msg !== '' ? $msg : 'HTTP ' . $res['status'], 502, 'network');
        }

        return $data;
    }
}
