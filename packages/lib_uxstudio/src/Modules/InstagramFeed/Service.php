<?php

namespace Ux1\UxStudio\Modules\InstagramFeed;

use Joomla\CMS\Factory;
use Joomla\CMS\Uri\Uri;
use Ux1\UxStudio\Core\ApiException;
use Ux1\UxStudio\Core\ModuleContext;

\defined('_JEXEC') or die;

/**
 * Accounts and content: sign-in through the brokers of UX1 Network app, the sources and the synchronisation.
 *
 * Instagram is connected either through the broker (a source row with an encrypted token) or, on sites set up with an
 * earlier version, through the CA connection (meta `connection_id`, see CaSource); the latter keeps working unchanged
 * until it is replaced or disconnected.
 */
final class Service
{
    /** Connected accounts and public sources together. */
    public const MAX_SOURCES = 12;

    private const STATE_TTL = 900;
    private const LOCK_TTL  = 900;

    /** Seconds one synchronisation may keep starting new work. */
    private const BUDGET = 240;

    /** Profile pictures are fetched again after a week. */
    private const PICTURE_TTL = 604800;

    private MediaStore $media;
    private SourceStore $sources;
    private Net $net;

    public function __construct(private ModuleContext $ctx)
    {
        $this->media   = new MediaStore($ctx->db());
        $this->sources = new SourceStore($ctx->db());
        $this->net     = new Net($ctx->http());
    }

    // ---------------------------------------------------------------- state

    /** Connection made by an earlier version (0 = none). */
    public function legacyConnectionId(): int
    {
        // Module state; the setting of the very first versions is still honoured.
        $stored = $this->media->getMeta('connection_id');
        if ($stored !== '') {
            return max(0, (int) $stored);
        }

        return max(0, (int) $this->ctx->setting('connection_id', 0));
    }

    /** '' | 'broker' | 'legacy' */
    public function instagramMode(): string
    {
        if ($this->sources->get('instagram') !== null) {
            return 'broker';
        }

        return $this->legacyConnectionId() > 0 ? 'legacy' : '';
    }

    public function hasSources(): bool
    {
        return $this->sources->all() !== [] || $this->legacyConnectionId() > 0;
    }

    /**
     * Sources for the administration and the renderer, without anything secret.
     *
     * @return array<string,array<string,mixed>>
     */
    public function sourceList(): array
    {
        $counts = $this->media->countBySource();
        $all    = $this->sources->all();
        $legacy = !isset($all['instagram']) && $this->legacyConnectionId() > 0;
        if ($legacy) {
            $all = ['instagram' => ['type' => 'instagram', 'kind' => 'legacy'] + $this->media->getJson('profile')] + $all;
        }
        $out = [];
        foreach ($all as $key => $data) {
            $out[$key] = [
                'key'        => (string) $key,
                'network'    => (string) $data['type'],
                'kind'       => (string) ($data['kind'] ?? ''),
                'ref'        => (string) ($data['ref'] ?? ''),
                'username'   => (string) ($data['username'] ?? ''),
                'name'       => (string) ($data['name'] ?? ''),
                'url'        => $key === 'instagram'
                    ? (preg_match('/^[A-Za-z0-9._]+$/', (string) ($data['username'] ?? '')) ? 'https://www.instagram.com/' . $data['username'] . '/' : '')
                    : (string) ($data['url'] ?? ''),
                'posts'      => $counts[$key] ?? 0,
                'synced_at'  => (string) ($data['synced_at'] ?? ''),
                'expires_at' => (int) ($data['expires_at'] ?? 0),
                'error'      => $key === 'instagram' && $this->media->getMeta('connection_lost') === '1'
                    ? $this->ctx->t('UXS_INSTAGRAM_FEED_ERR_LOST')
                    : (string) ($data['error'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * Profiles by source key for the renderer.
     *
     * @return array<string,array<string,mixed>>
     */
    public function profiles(bool $allowRemote): array
    {
        $all = $this->sources->all();
        if (!isset($all['instagram']) && ($this->legacyConnectionId() > 0 || $this->media->getMeta('profile') !== '')) {
            $all = ['instagram' => ['type' => 'instagram']] + $all;
        }
        $picture = static function (array $data, string $kind) use ($allowRemote): string {
            $url = ImageCache::url((string) ($data[$kind . '_file'] ?? ''));

            return $url !== '' || !$allowRemote ? $url : (string) ($data[$kind] ?? '');
        };
        $number = static fn (mixed $v): ?int => is_numeric($v) ? (int) $v : null;
        $out    = [];
        foreach ($all as $key => $data) {
            if ($key === 'instagram') {
                $p    = $this->media->getJson('profile');
                $user = (string) ($p['username'] ?? $data['username'] ?? '');
                $data = [
                    'type' => 'instagram', 'username' => $user, 'name' => (string) ($p['name'] ?? ''),
                    'url' => $user !== '' ? 'https://www.instagram.com/' . rawurlencode($user) . '/' : '',
                    'posts' => $p['media_count'] ?? null, 'followers' => $p['followers_count'] ?? null, 'follows' => $p['follows_count'] ?? null,
                    'avatar' => $p['avatar'] ?? '', 'avatar_file' => $p['avatar_file'] ?? '',
                ];
            }
            $out[$key] = [
                'network'   => (string) $data['type'],
                'username'  => (string) ($data['username'] ?? ''),
                'name'      => (string) ($data['name'] ?? ''),
                'avatar'    => $picture($data, 'avatar'),
                'banner'    => $picture($data, 'banner'),
                'url'       => (string) ($data['url'] ?? ''),
                'posts'     => $number($data['posts'] ?? null),
                'followers' => $number($data['followers'] ?? null),
                'follows'   => $number($data['follows'] ?? null),
                'views'     => $number($data['views'] ?? null),
            ];
        }

        return $out;
    }

    // ---------------------------------------------------------------- sign-in

    /** Starts a sign-in: remembers a one-time state bound to this administrator session, returns the address to open. */
    public function authorize(string $network, int $userId): string
    {
        $this->assertRoom($network);
        $state = bin2hex(random_bytes(16));
        $this->media->deleteMetaOlder('st_', Factory::getDate('@' . (time() - self::STATE_TTL))->toSql());
        $this->media->setMeta(self::stateName($state), (string) json_encode(['user' => $userId, 'session' => $this->sessionHash(), 'network' => $network, 'at' => time()]));

        $body = [
            'return_url' => Uri::root() . 'index.php?option=com_uxstudio&task=public.dispatch&format=json&route=instagram-feed/return',
            'state'      => $state,
        ];
        $broker = new Broker($this->ctx);
        $answer = $network === 'instagram'
            ? $broker->call('instagram_broker', 'start', $body)
            : $broker->call('social_broker', 'start', ['network' => $network] + $body);
        $url = Broker::safeAuthUrl($answer['auth_url'] ?? '');
        if ($url === '') {
            throw $this->error('ERR_CA_BAD_ANSWER', 502, 'broker', 200);
        }

        return $url;
    }

    /**
     * Finishes a sign-in with what the broker appended to the return address. The state works once and only for the
     * session that started it.
     *
     * @return array{network:string,accounts:int,over_limit:int}
     * @throws ApiException
     */
    public function claim(string $state, string $ticket, string $error, int $userId): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $state)) {
            throw $this->error('ERR_STATE', 403, 'invalid_state');
        }
        $name    = self::stateName($state);
        $pending = json_decode($this->media->getMeta($name), true);
        if (!\is_array($pending) || (int) ($pending['user'] ?? 0) !== $userId || !hash_equals((string) ($pending['session'] ?? ''), $this->sessionHash())
            || time() - (int) ($pending['at'] ?? 0) > self::STATE_TTL) {
            throw $this->error('ERR_STATE', 403, 'invalid_state');
        }
        if ($error === '') {
            $this->assertRoom((string) $pending['network']); // the ticket works once: not spent when nothing can be added
        }
        if ($this->media->takeMeta($name) === '') {
            throw $this->error('ERR_STATE', 403, 'invalid_state');
        }
        if ($error !== '') {
            throw $this->error($error === 'access_denied' ? 'ERR_DENIED' : ($error === 'no_account' ? 'ERR_NO_ACCOUNT' : 'ERR_EXCHANGE'), 400, 'sign_in');
        }
        if (!preg_match('/^[A-Za-z0-9_-]{16,128}$/', $ticket)) {
            throw $this->error('ERR_EXCHANGE', 400, 'sign_in');
        }
        $network = (string) $pending['network'];

        [$added, $over] = $network === 'instagram' ? [$this->claimInstagram($ticket), 0] : $this->claimSocial($network, $ticket);

        return ['network' => $network, 'accounts' => $added, 'over_limit' => $over];
    }

    /** Sources that count towards the limit, the Instagram connection of an earlier version included. */
    private function sourceCount(array $rows): int
    {
        return \count($rows) + (!isset($rows['instagram']) && $this->legacyConnectionId() > 0 ? 1 : 0);
    }

    /** Refuses a sign-in that could not add anything: the limit is reached and there is nothing of this network to renew. */
    private function assertRoom(string $network): void
    {
        $rows = $this->sources->all();
        if ($this->sourceCount($rows) < self::MAX_SOURCES || ($network === 'instagram' && $this->legacyConnectionId() > 0)) {
            return;
        }
        foreach ($rows as $row) {
            if ($row['type'] === $network) {
                return;
            }
        }
        throw $this->error('ERR_TOO_MANY', 422, 'too_many', self::MAX_SOURCES);
    }

    private function claimInstagram(string $ticket): int
    {
        $answer = (new Broker($this->ctx))->call('instagram_broker', 'claim', ['ticket' => $ticket]);
        $token  = \is_string($answer['access_token'] ?? null) ? $answer['access_token'] : '';
        if ($token === '' || \strlen($token) > 2000) {
            throw $this->error('ERR_EXCHANGE', 502, 'sign_in');
        }
        $profile  = Syncer::cleanProfile(['username' => $answer['username'] ?? '', 'account_type' => $answer['account_type'] ?? '']);
        $expires  = (int) ($answer['expires_in'] ?? 0);
        $current  = $this->sources->get('instagram');
        $legacy   = $this->legacyConnectionId();
        $previous = (string) ($current['username'] ?? $this->media->getJson('profile')['username'] ?? '');

        // The new token is stored before the old connection is let go: if storing fails, the site stays connected.
        $this->sources->put('instagram', 'instagram', [
            'kind'         => 'broker',
            'ref'          => preg_replace('/[^0-9]/', '', (string) ($answer['ig_user_id'] ?? '')),
            'username'     => $profile['username'],
            'account_type' => $profile['account_type'],
            'expires_at'   => $expires > 0 ? time() + $expires : 0,
            'refreshed_at' => time(),
        ], $token);
        if ($legacy > 0) {
            $this->revokeLegacy($legacy);
        }
        // '0' also hides a connection_id left in the settings; a running synchronisation of the old connection stops here.
        $this->media->setMeta('connection_id', '0');

        if (strcasecmp($previous, (string) $profile['username']) !== 0) {
            // Another account: its posts must not mix with the new ones.
            $this->removePosts('instagram');
            $this->media->setMeta('profile', (string) json_encode($profile, JSON_UNESCAPED_UNICODE));
        }
        foreach (['connection_lost', 'last_sync_at', 'last_sync_status', 'last_sync_message'] as $name) {
            $this->media->deleteMeta($name);
        }
        $this->media->setMeta('connected_at', Factory::getDate()->toSql());

        return 1;
    }

    /** @return array{0:int,1:int} accounts connected, accounts left out because of the limit */
    private function claimSocial(string $network, string $ticket): array
    {
        $answer   = (new Broker($this->ctx))->call('social_broker', 'claim', ['network' => $network, 'ticket' => $ticket]);
        $existing = $this->sources->all();
        $expires  = (int) ($answer['expires_in'] ?? 0);
        $refresh  = \is_string($answer['refresh_token'] ?? null) ? $answer['refresh_token'] : '';
        $count    = $this->sourceCount($existing);
        $added    = 0;
        $over     = 0;

        foreach (\array_slice((array) ($answer['accounts'] ?? []), 0, self::MAX_SOURCES) as $account) {
            if (!\is_array($account)) {
                continue;
            }
            $ref   = substr((string) preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($account['id'] ?? '')), 0, 100);
            $token = $account['access_token'] ?? $answer['access_token'] ?? '';
            if ($ref === '' || !\is_string($token) || $token === '' || \strlen($token) > 4000 || \strlen($refresh) > 4000) {
                continue;
            }
            $key = SourceStore::key($network, $ref);
            if (!isset($existing[$key])) {
                if ($count >= self::MAX_SOURCES) {
                    ++$over; // the accounts connected before, further down the list, are still renewed
                    continue;
                }
                ++$count;
                $existing[$key] = true;
            }
            $this->sources->put($key, $network, [
                'kind'       => 'account',
                'ref'        => $ref,
                'username'   => mb_substr(trim(strip_tags(Item::text($account['name'] ?? ''))), 0, 120),
                // Page tokens of Facebook do not expire.
                'expires_at' => $network !== 'facebook' && $expires > 0 ? time() + $expires : 0,
            ], $token, $refresh);
            ++$added;
        }
        if ($added === 0) {
            throw $over > 0 ? $this->error('ERR_TOO_MANY', 422, 'too_many', self::MAX_SOURCES) : $this->error('ERR_NO_ACCOUNT', 400, 'sign_in');
        }

        return [$added, $over];
    }

    private static function stateName(string $state): string
    {
        return 'st_' . substr(sha1($state), 0, 40);
    }

    private function sessionHash(): string
    {
        return hash('sha256', (string) $this->ctx->app()->getSession()->getId());
    }

    private function revokeLegacy(int $connectionId): bool
    {
        try {
            CaSource::create($this->ctx, $connectionId)?->disconnect();

            return true;
        } catch (\Throwable $e) {
            // The CA may be unreachable or already forgot the connection: the site still lets go of it.
            return false;
        }
    }

    // ---------------------------------------------------------------- public sources / removal

    /** Adds a YouTube or Pinterest source and reads it right away. A source that cannot be read is not kept. */
    public function addPublic(string $network, string $address): string
    {
        $parsed = \in_array($network, Networks::BY_URL, true) ? PublicFeeds::parse($network, $address) : null;
        if ($parsed === null) {
            throw $this->error('ERR_ADDRESS', 422, 'invalid_address');
        }
        $lock = $this->lock();
        try {
            $all = $this->sources->all();
            if ($this->sourceCount($all) >= self::MAX_SOURCES) {
                throw $this->error('ERR_TOO_MANY', 422, 'too_many', self::MAX_SOURCES);
            }
            $key = SourceStore::key($network, $parsed['ref']);
            if (isset($all[$key]) || $this->findRef($all, $network, $parsed['ref'])) {
                throw $this->error('ERR_DUPLICATE', 409, 'duplicate');
            }
            $this->sources->put($key, $network, ['kind' => $parsed['kind'], 'ref' => $parsed['ref']]);
            try {
                $source = (array) $this->sources->get($key);
                $images   = new ImageCache($this->net);
                $deadline = time() + self::BUDGET;
                $this->syncSource($key, $source, $images, $deadline);
                if ($this->ctx->setting('store_images', true)) {
                    (new Syncer($this->media))->downloadMissing($images, $deadline);
                    $this->noteCache($images);
                }
                // A handle turned into its channel id: the same channel may have been added by its address.
                $ref = (string) ($this->sources->get($key)['ref'] ?? '');
                if ($this->findRef($all, $network, $ref)) {
                    throw $this->error('ERR_DUPLICATE', 409, 'duplicate');
                }
            } catch (\Throwable $e) {
                $this->remove($key);
                throw $e instanceof ApiException ? $e : new ApiException(mb_substr($e->getMessage(), 0, 250), 502, 'network', $e);
            }
        } finally {
            $this->finish($lock);
        }

        return $key;
    }

    /** @param array<string,array<string,mixed>> $sources */
    private function findRef(array $sources, string $network, string $ref): bool
    {
        foreach ($sources as $source) {
            if ($source['type'] === $network && ($source['ref'] ?? '') === $ref) {
                return true;
            }
        }

        return false;
    }

    /** Removes a source with its posts and cached images. */
    public function remove(string $key): void
    {
        if ($key === 'instagram') {
            $this->disconnectInstagram();

            return;
        }
        $source = $this->sources->get($key);
        if ($source === null) {
            return;
        }
        $files = [(string) ($source['avatar_file'] ?? ''), (string) ($source['banner_file'] ?? '')];
        foreach ($this->media->index($key) as $post) {
            $files[] = $post['local_file'];
        }
        $this->sources->delete($key);
        array_map([ImageCache::class, 'remove'], $files);
    }

    /** @return bool whether an old connection was also revoked at UX1 Network app */
    public function disconnectInstagram(): bool
    {
        $legacy  = $this->legacyConnectionId();
        $revoked = $legacy > 0 && $this->revokeLegacy($legacy);
        // '0' (not removed) so a connection_id left in the settings of an earlier version is not picked up again.
        $this->media->setMeta('connection_id', '0');
        $avatar = (string) ($this->media->getJson('profile')['avatar_file'] ?? '');
        $this->removePosts('instagram', $this->sources->get('instagram') !== null ? fn () => $this->sources->delete('instagram') : null);
        ImageCache::remove($avatar);
        foreach (['profile', 'connected_at', 'connection_lost', 'last_sync_at', 'last_sync_status', 'last_sync_message'] as $name) {
            $this->media->deleteMeta($name);
        }

        return $revoked;
    }

    private function removePosts(string $key, ?callable $delete = null): void
    {
        $files = [];
        if ($this->media->hasSources()) {
            foreach ($this->media->index($key) as $post) {
                $files[] = $post['local_file'];
            }
        }
        $delete ? $delete() : $this->media->clear($key);
        array_map([ImageCache::class, 'remove'], $files);
    }

    // ---------------------------------------------------------------- synchronisation

    /**
     * Reads every source. One that fails keeps what it had; the call fails only when all of them did.
     *
     * @return array{fetched:int,new:int,updated:int,removed:int,skipped:int,images:int,errors:array<int,array{source:string,message:string}>}
     * @throws ApiException
     */
    public function sync(): array
    {
        if (!$this->hasSources()) {
            throw $this->error('ERR_NO_CONNECTION', 424, 'no_connection');
        }
        $lock = $this->lock();
        @set_time_limit(self::BUDGET + 60);

        $deadline = time() + self::BUDGET;
        $run      = null;
        $images   = null;
        $copied   = 0;
        $failure  = null;
        $this->media->setMeta('last_sync_at', Factory::getDate()->toSql());
        try {
            $images = new ImageCache($this->net);
            $all    = $this->sources->all();
            if (!isset($all['instagram']) && $this->legacyConnectionId() > 0) {
                $all = ['instagram' => ['type' => 'instagram', 'kind' => 'legacy']] + $all;
            }
            $run = Syncer::each(
                $all,
                $deadline,
                fn (string $key, array $source): array => $this->syncSource($key, $source, $images, $deadline),
                $this->ctx->t('UXS_INSTAGRAM_FEED_ERR_SKIPPED')
            );
            if ($this->ctx->setting('store_images', true)) {
                $copied = (new Syncer($this->media))->downloadMissing($images, $deadline);
            }
            $this->noteCache($images);
        } catch (\Throwable $e) {
            $failure = $e;
        } finally {
            $this->finish($lock);
        }

        if ($failure === null && $run['done'] === 0) {
            $failure = $run['failure'];
        }
        if ($failure !== null) {
            $this->media->setMeta('last_sync_status', 'error');
            $this->media->setMeta('last_sync_message', mb_substr($failure->getMessage(), 0, 250));
            throw $failure;
        }
        $total   = $run['totals'] + ['images' => $copied, 'errors' => $run['errors']];
        $message = $total['new'] . ' new, ' . $total['updated'] . ' updated, ' . $total['removed'] . ' removed, ' . $total['images'] . ' images';
        foreach ($total['errors'] as $error) {
            $message .= '; ' . $error['source'] . ': ' . $error['message'];
        }
        $this->media->setMeta('last_sync_status', $run['skipped'] > 0 ? 'incomplete' : ($total['errors'] ? 'partial' : 'ok'));
        $this->media->setMeta('last_sync_message', mb_substr($message, 0, 250));

        return $total;
    }

    /** @return string owner's mark of the synchronisation lock */
    private function lock(): string
    {
        $owner = $this->media->acquireLock('sync_lock', self::LOCK_TTL);
        if ($owner === '') {
            throw $this->error('ERR_BUSY', 409, 'busy');
        }

        return $owner;
    }

    /**
     * Ends work done under the lock, whether it succeeded or not: removes files nobody refers to (an account disconnected
     * meanwhile leaves some behind) and releases the lock. Cleaning up never replaces the result of the work.
     */
    private function finish(string $lock): void
    {
        try {
            if ($this->media->getMeta('sync_lock') === $lock) {
                $this->prune();
            }
        } catch (\Throwable $e) {
            // The next run tries again.
        } finally {
            $this->media->releaseLock('sync_lock', $lock);
        }
    }

    private function noteCache(ImageCache $images): void
    {
        if ($images->isFull()) {
            $this->media->setMeta('cache_full', '1');
        } else {
            $this->media->deleteMeta('cache_full');
        }
    }

    private function prune(): void
    {
        $keep = $this->media->localFiles();
        foreach ($this->sources->all() as $source) {
            $keep[] = (string) ($source['avatar_file'] ?? '');
            $keep[] = (string) ($source['banner_file'] ?? '');
        }
        $keep[] = (string) ($this->media->getJson('profile')['avatar_file'] ?? '');
        ImageCache::prune($keep);
    }

    /**
     * @param array<string,mixed> $source
     * @return array{fetched:int,new:int,updated:int,removed:int,skipped:int}
     */
    private function syncSource(string $key, array $source, ImageCache $images, int $deadline): array
    {
        if ($key === 'instagram') {
            return $this->syncInstagram($source, $images);
        }
        $network    = (string) $source['type'];
        $generation = (string) $source['generation'];
        $limit      = max(1, min(100, (int) $this->ctx->setting('sync_limit', 25)));
        try {
            if (\in_array($network, Networks::BY_URL, true)) {
                $feeds  = new PublicFeeds($this->net, fn (string $name): string => $this->ctx->t('UXS_INSTAGRAM_FEED_' . $name));
                $result = $feeds->fetch($source, $limit, $network === 'youtube' ? (string) $this->ctx->setting('youtube_api_key', '') : '');
                $data   = ['ref' => $result['ref'], 'kind' => $result['kind']] + $source;
            } else {
                $token  = $this->token($key, $source);
                $result = (new Accounts($this->net))->fetch(['type' => $network, 'ref' => (string) $source['ref']], $limit, $token['access']);
                $data   = ['expires_at' => $token['expires_at']] + $source;
            }
        } catch (\Throwable $e) {
            $this->sources->save($key, $generation, ['error' => mb_substr($e->getMessage(), 0, 250)] + (array) $this->sources->get($key));
            throw $e;
        }

        $rows = [];
        foreach ($result['items'] as $item) {
            $row = Item::fromSocial($key, $item);
            if ($row !== null) {
                $rows[] = $row;
            }
        }
        $profile = $result['profile'];
        foreach (['username', 'name'] as $field) {
            $value = trim(strip_tags(Item::text($profile[$field] ?? '')));
            if ($value !== '') {
                $data[$field] = mb_substr($value, 0, 120);
            }
        }
        foreach (['posts', 'followers', 'follows', 'views'] as $field) {
            $data[$field] = is_numeric($profile[$field] ?? null) ? (int) $profile[$field] : null;
        }
        $url         = Item::url($profile['url'] ?? '');
        $data['url'] = str_starts_with($url, 'https://') ? $url : '';
        $data        = $this->pictures($key, $data, $profile, $images);
        unset($data['error']);
        $data['synced_at'] = Factory::getDate()->toSql();

        $stats = ['fetched' => 0, 'new' => 0, 'updated' => 0, 'removed' => 0];
        // Only a complete answer may remove posts older than its oldest one.
        $complete = $result['complete'] && \count($rows) === \count($result['items']);
        $this->sources->ifCurrent($key, $generation, function () use ($key, $rows, $complete, &$stats): void {
            $applied = (new Syncer($this->media))->apply($key, $rows, $complete);
            $stats   = array_intersect_key($applied, $stats);
        });
        $this->sources->save($key, $generation, $data);

        return $stats + ['skipped' => \count($result['items']) - \count($rows)];
    }

    /**
     * Copies the profile picture and banner: when missing, when the old copy is a week old.
     *
     * @param array<string,mixed> $data
     * @param array<string,mixed> $profile
     * @return array<string,mixed>
     */
    private function pictures(string $key, array $data, array $profile, ImageCache $images): array
    {
        $store = (bool) $this->ctx->setting('store_images', true);
        foreach (['avatar', 'banner'] as $kind) {
            $url         = Item::url($profile[$kind] ?? '');
            $url         = str_starts_with($url, 'https://') ? $url : '';
            $data[$kind] = $url;
            $file        = (string) ($data[$kind . '_file'] ?? '');
            $fresh       = ImageCache::exists($file) && time() - (int) ($data[$kind . '_at'] ?? 0) < self::PICTURE_TTL;
            if ($url !== '' && $store && !$fresh) {
                $new = $images->store($key . '|' . $kind, $url);
                if ($new !== '') {
                    $data[$kind . '_file'] = $new;
                    $data[$kind . '_at']   = time();
                }
            }
        }

        return $data;
    }

    /**
     * Access token of a signed-in account, renewed shortly before it runs out (only here, under the synchronisation lock).
     *
     * @param array<string,mixed> $source
     * @return array{access:string,expires_at:int}
     */
    private function token(string $key, array $source): array
    {
        $tokens  = $this->sources->tokens($key);
        $expires = (int) ($source['expires_at'] ?? 0);
        if ($tokens['access'] === '') {
            throw $this->error('ERR_RECONNECT', 424, 'connection_lost');
        }
        $margin = ($source['type'] === 'tiktok' ? 7200 : ($source['type'] === 'linkedin' ? 7 * 86400 : 0));
        if ($expires <= 0 || $margin === 0 || $expires - time() > $margin || $tokens['refresh'] === '') {
            return ['access' => $tokens['access'], 'expires_at' => $expires];
        }
        try {
            $answer = (new Broker($this->ctx))->call('social_broker', 'refresh', ['network' => $source['type'], 'refresh_token' => $tokens['refresh']]);
        } catch (ApiException $e) {
            if ($expires > time()) {
                return ['access' => $tokens['access'], 'expires_at' => $expires];
            }
            throw $e;
        }
        $access = \is_string($answer['access_token'] ?? null) ? $answer['access_token'] : '';
        if ($access === '') {
            throw $this->error('ERR_RECONNECT', 424, 'connection_lost');
        }
        $refresh = \is_string($answer['refresh_token'] ?? null) && $answer['refresh_token'] !== '' ? $answer['refresh_token'] : $tokens['refresh'];
        $expires = (int) ($answer['expires_in'] ?? 0) > 0 ? time() + (int) $answer['expires_in'] : 0;
        // The new tokens and their expiry are stored before anything else can fail: the old refresh token may be spent.
        if ($this->sources->saveTokens($key, (string) $source['generation'], $access, $refresh)) {
            $this->sources->save($key, (string) $source['generation'], ['expires_at' => $expires] + $source);
        }

        return ['access' => $access, 'expires_at' => $expires];
    }

    /**
     * @param array<string,mixed> $source
     * @return array{fetched:int,new:int,updated:int,removed:int,skipped:int}
     */
    private function syncInstagram(array $source, ImageCache $images): array
    {
        $legacy = ($source['kind'] ?? '') === 'legacy';
        $limit  = max(1, min(100, (int) $this->ctx->setting('sync_limit', 25)));
        try {
            if ($legacy) {
                $connection = $this->legacyConnectionId();
                $client     = CaSource::create($this->ctx, $connection);
                if ($client === null) {
                    throw $this->error('ERR_NOT_PAIRED', 424, 'not_paired');
                }
            } else {
                $client = $this->instagramClient($source);
            }
            // The profile first: a lost token fails here, before anything is touched.
            try {
                $raw = $client->profile(true);
            } catch (\Throwable $e) {
                // The earlier connection may refuse the profile and still hand out the posts.
                if (!$legacy || ($e instanceof ApiException && $e->errorCode() === 'connection_lost')) {
                    throw $e;
                }
                $raw = null;
            }
            $data = Syncer::instagramRows($client->media($limit));
        } catch (\Throwable $e) {
            if ($e instanceof ApiException && $e->errorCode() === 'connection_lost') {
                $this->media->setMeta('connection_lost', '1');
            } elseif ($e instanceof ApiException && $e->errorCode() === 'ca_auth') {
                $this->media->deleteMeta('connection_lost'); // a pairing problem, not a lost account
            }
            throw $e;
        }

        $previous = $this->media->getJson('profile');
        $profile  = null; // null = not read this time, the stored one stays
        if ($raw !== null) {
            $profile                = Syncer::cleanProfile($raw);
            $profile['avatar_file'] = (string) ($previous['avatar_file'] ?? '');
            $profile['avatar_at']   = (int) ($previous['avatar_at'] ?? 0);
            $profile                = $this->pictures('instagram', $profile, ['avatar' => $raw['profile_picture_url'] ?? ''], $images);
            unset($profile['banner']);
        }

        $stats = ['fetched' => 0, 'new' => 0, 'updated' => 0, 'removed' => 0];
        $write = function () use ($data, $profile, $limit, &$stats): void {
            if ($profile !== null) {
                $this->media->setMeta('profile', (string) json_encode($profile, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
            $applied = (new Syncer($this->media))->apply('instagram', $data['rows'], $data['raw'] < $limit);
            $stats   = array_intersect_key($applied, $stats);
        };
        if ($legacy) {
            // A connection_id that so far lives only in the settings is moved to the state, so it can be locked.
            if ($this->media->getMeta('connection_id') === '') {
                $this->media->setMeta('connection_id', (string) $connection);
            }
            $written = $this->media->whileMeta('connection_id', (string) $connection, $write);
        } else {
            $written = $this->sources->ifCurrent('instagram', (string) $source['generation'], $write);
            if ($written) {
                $current = (array) $this->sources->get('instagram');
                $this->sources->save('instagram', (string) $source['generation'], [
                    'username' => ($profile['username'] ?? '') !== '' ? $profile['username'] : ($current['username'] ?? ''),
                    'synced_at' => Factory::getDate()->toSql(),
                ] + $current);
            }
        }
        if ($written) {
            $this->media->deleteMeta('connection_lost');
        }

        return $stats + ['skipped' => $data['skipped']];
    }

    /** @param array<string,mixed> $source */
    private function instagramClient(array $source): InstagramClient
    {
        $token = $this->sources->tokens('instagram')['access'];
        if ($token === '') {
            throw $this->error('ERR_LOST', 424, 'connection_lost');
        }
        $client  = new InstagramClient($this->net, $token);
        $expires = (int) ($source['expires_at'] ?? 0);
        // A long-lived token can be renewed when it is at least a day old; do it in its last two weeks.
        if ($expires > time() && $expires - time() < 14 * 86400 && time() - (int) ($source['refreshed_at'] ?? 0) >= 86400) {
            try {
                $fresh = $client->refresh();
            } catch (\Throwable $e) {
                return $client; // the current token still works
            }
            $generation = (string) $source['generation'];
            if ($this->sources->saveTokens('instagram', $generation, $fresh['access_token'], '')) {
                $this->sources->save('instagram', $generation, [
                    'expires_at'   => $fresh['expires_in'] > 0 ? time() + $fresh['expires_in'] : 0,
                    'refreshed_at' => time(),
                ] + $source);
            }

            return new InstagramClient($this->net, $fresh['access_token']);
        }

        return $client;
    }

    private function error(string $key, int $status, string $code, mixed ...$args): ApiException
    {
        return new ApiException($this->ctx->t('UXS_INSTAGRAM_FEED_' . $key, ...$args), $status, $code);
    }
}
