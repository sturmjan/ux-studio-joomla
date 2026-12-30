<?php

namespace Ux1\UxStudio\Modules\InstagramFeed;

use Ux1\UxStudio\Core\ApiException;

\defined('_JEXEC') or die;

/**
 * Instagram API with Instagram Login (graph.instagram.com), read with the long-lived token the broker handed over.
 */
final class InstagramClient implements MediaSource
{
    private const GRAPH  = 'https://graph.instagram.com';
    private const FIELDS = 'id,caption,media_type,media_url,thumbnail_url,permalink,timestamp,like_count,comments_count,children{media_url,media_type,thumbnail_url}';

    public function __construct(private Net $net, private string $token)
    {
    }

    public function profile(bool $fresh = false): array
    {
        return $this->get('/me', ['fields' => 'username,account_type,name,profile_picture_url,media_count,followers_count,follows_count']);
    }

    public function media(int $limit): array
    {
        $data  = $this->get('/me/media', ['fields' => self::FIELDS, 'limit' => (string) max(1, min(100, $limit))]);
        $items = \is_array($data['data'] ?? null) ? $data['data'] : [];

        return array_values(array_filter($items, 'is_array'));
    }

    /** @return array{access_token:string,expires_in:int} */
    public function refresh(): array
    {
        $data = $this->get('/refresh_access_token', ['grant_type' => 'ig_refresh_token']);
        if (empty($data['access_token']) || !\is_string($data['access_token'])) {
            throw new ApiException('Instagram did not return a new token.', 502, 'network');
        }

        return ['access_token' => $data['access_token'], 'expires_in' => (int) ($data['expires_in'] ?? 0)];
    }

    /** @param array<string,string> $query @return array<string,mixed> */
    private function get(string $path, array $query): array
    {
        $res  = $this->net->api('GET', self::GRAPH . $path . '?' . http_build_query($query + ['access_token' => $this->token]));
        $data = json_decode($res['body'], true);
        if (!\is_array($data) || isset($data['error']) || $res['status'] >= 400) {
            $msg = \is_array($data) ? (string) ($data['error']['message'] ?? '') : '';
            $msg = mb_substr(strip_tags(str_replace($this->token, '***', $msg)), 0, 200);
            // Code 190: the token was revoked or has expired, only a new sign-in helps.
            $lost = (int) (\is_array($data) ? ($data['error']['code'] ?? 0) : 0) === 190;
            throw new ApiException('Instagram: ' . ($msg !== '' ? $msg : 'HTTP ' . $res['status']), 502, $lost ? 'connection_lost' : 'network');
        }

        return $data;
    }
}
