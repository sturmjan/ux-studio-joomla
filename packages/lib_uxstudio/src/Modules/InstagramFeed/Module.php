<?php

namespace Ux1\UxStudio\Modules\InstagramFeed;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;
use Joomla\Event\Event;
use Ux1\UxStudio\Core\ApiException;
use Ux1\UxStudio\Core\ApiRequest;
use Ux1\UxStudio\Core\BaseModule;
use Ux1\UxStudio\Core\ModuleContext;

\defined('_JEXEC') or die;

/**
 * Social Feed (module id instagram-feed): posts of Instagram, Facebook, YouTube, TikTok, Pinterest and LinkedIn on the
 * site.
 *
 * Sign-in goes through the brokers of UX1 Network app (Service); YouTube and Pinterest need only a public address. Posts
 * are cached in #__uxstudio_instagram_media and their images copied to media/uxstudio-social/, so the front end needs no
 * network at view time. Output:
 *  - {uxstudio_social id=N} / {uxstudio_instagram id=N}: a saved feed of the editor (FeedRenderer),
 *  - {uxstudio_instagram} and mod_uxstudio_instagram without a feed: the classic Instagram grid / carousel (Renderer).
 *
 * The cache is never dropped on disable (only by disconnecting a source).
 */
final class Module extends BaseModule
{
    /** `sync_interval` setting => hours between automatic synchronisations. */
    private const INTERVAL_HOURS = ['1h' => 1, '6h' => 6, '12h' => 12, '24h' => 24];

    public function boot(ModuleContext $ctx): void
    {
        if ($ctx->isSite()) {
            // {uxstudio_instagram layout=carousel count=6} in articles and custom modules.
            $ctx->on('onContentPrepare', [$this, 'contentPrepare']);
        }
    }

    // ---------------------------------------------------------------- settings

    public function settingsSchema(): array
    {
        $p = 'UXS_INSTAGRAM_FEED_';

        return [
            ['key' => 'layout', 'type' => 'select', 'section' => $p . 'SECTION_DISPLAY', 'label' => $p . 'LAYOUT', 'help' => $p . 'LAYOUT_HELP', 'default' => 'grid',
                'options' => ['grid' => $p . 'LAYOUT_GRID', 'carousel' => $p . 'LAYOUT_CAROUSEL']],
            ['key' => 'count', 'type' => 'number', 'section' => $p . 'SECTION_DISPLAY', 'label' => $p . 'COUNT', 'help' => $p . 'COUNT_HELP', 'default' => 12, 'min' => 1, 'max' => 50],
            ['key' => 'columns', 'type' => 'select', 'section' => $p . 'SECTION_DISPLAY', 'label' => $p . 'COLUMNS', 'help' => $p . 'COLUMNS_HELP', 'default' => '4',
                'options' => array_combine(array_map('strval', Renderer::COLUMNS), array_map('strval', Renderer::COLUMNS))],
            ['key' => 'columns_tablet', 'type' => 'select', 'section' => $p . 'SECTION_DISPLAY', 'label' => $p . 'COLUMNS_TABLET', 'default' => 'auto',
                'options' => ['auto' => $p . 'COLUMNS_AUTO'] + array_combine(array_map('strval', Renderer::COLUMNS_SMALL), array_map('strval', Renderer::COLUMNS_SMALL))],
            ['key' => 'columns_mobile', 'type' => 'select', 'section' => $p . 'SECTION_DISPLAY', 'label' => $p . 'COLUMNS_MOBILE', 'default' => 'auto',
                'options' => ['auto' => $p . 'COLUMNS_AUTO'] + array_combine(array_map('strval', Renderer::COLUMNS_SMALL), array_map('strval', Renderer::COLUMNS_SMALL))],
            ['key' => 'gap', 'type' => 'select', 'section' => $p . 'SECTION_DISPLAY', 'label' => $p . 'GAP', 'default' => '8',
                'options' => array_combine(array_map('strval', Renderer::GAPS), array_map(static fn (int $g): string => $g . ' px', Renderer::GAPS))],
            ['key' => 'show_caption', 'type' => 'toggle', 'section' => $p . 'SECTION_DISPLAY', 'label' => $p . 'SHOW_CAPTION', 'default' => false],
            ['key' => 'caption_length', 'type' => 'number', 'section' => $p . 'SECTION_DISPLAY', 'label' => $p . 'CAPTION_LENGTH', 'default' => 100, 'min' => 20, 'max' => 2000, 'show_if' => ['key' => 'show_caption', 'truthy' => true]],
            ['key' => 'show_likes', 'type' => 'toggle', 'section' => $p . 'SECTION_DISPLAY', 'label' => $p . 'SHOW_LIKES', 'help' => $p . 'SHOW_LIKES_HELP', 'default' => false],
            ['key' => 'show_follow', 'type' => 'toggle', 'section' => $p . 'SECTION_DISPLAY', 'label' => $p . 'SHOW_FOLLOW', 'help' => $p . 'SHOW_FOLLOW_HELP', 'default' => true],
            ['key' => 'link_target', 'type' => 'select', 'section' => $p . 'SECTION_DISPLAY', 'label' => $p . 'LINK_TARGET', 'default' => '_blank',
                'options' => ['_blank' => $p . 'TARGET_BLANK', '_self' => $p . 'TARGET_SELF']],

            ['key' => 'media_types', 'type' => 'multiselect', 'section' => $p . 'SECTION_CONTENT', 'label' => $p . 'MEDIA_TYPES', 'help' => $p . 'MEDIA_TYPES_HELP', 'default' => Item::TYPES,
                'options' => ['IMAGE' => $p . 'TYPE_IMAGE', 'VIDEO' => $p . 'TYPE_VIDEO', 'CAROUSEL_ALBUM' => $p . 'TYPE_ALBUM']],
            ['key' => 'include_hashtags', 'type' => 'text', 'section' => $p . 'SECTION_CONTENT', 'label' => $p . 'INCLUDE_TAGS', 'help' => $p . 'INCLUDE_TAGS_HELP', 'default' => '', 'maxlength' => 300],
            ['key' => 'exclude_hashtags', 'type' => 'text', 'section' => $p . 'SECTION_CONTENT', 'label' => $p . 'EXCLUDE_TAGS', 'help' => $p . 'EXCLUDE_TAGS_HELP', 'default' => '', 'maxlength' => 300],

            ['key' => 'auto_sync', 'type' => 'toggle', 'section' => $p . 'SECTION_SOURCE', 'label' => $p . 'AUTO_SYNC', 'help' => $p . 'AUTO_SYNC_HELP', 'default' => true],
            ['key' => 'sync_interval', 'type' => 'select', 'section' => $p . 'SECTION_SOURCE', 'label' => $p . 'SYNC_INTERVAL', 'default' => '6h', 'show_if' => ['key' => 'auto_sync', 'truthy' => true],
                'options' => ['1h' => $p . 'EVERY_HOUR', '6h' => $p . 'EVERY_6H', '12h' => $p . 'EVERY_12H', '24h' => $p . 'EVERY_DAY']],
            ['key' => 'sync_limit', 'type' => 'number', 'section' => $p . 'SECTION_SOURCE', 'label' => $p . 'SYNC_LIMIT', 'help' => $p . 'SYNC_LIMIT_HELP', 'default' => 25, 'min' => 1, 'max' => 100],
            ['key' => 'youtube_api_key', 'type' => 'password', 'section' => $p . 'SECTION_SOURCE', 'label' => $p . 'YOUTUBE_KEY', 'help' => $p . 'YOUTUBE_KEY_HELP', 'default' => ''],
            ['key' => 'store_images', 'type' => 'toggle', 'section' => $p . 'SECTION_SOURCE', 'label' => $p . 'STORE_IMAGES', 'help' => $p . 'STORE_IMAGES_HELP', 'default' => true],
        ];
    }

    // ---------------------------------------------------------------- API (administrator)

    public function routes(): array
    {
        $admin = static fn (callable $handler): array => ['handler' => $handler, 'acl' => 'core.admin'];

        return [
            'GET status'                    => [$this, 'status'],
            'POST connect'                  => $admin([$this, 'connect']),
            'POST disconnect'               => $admin([$this, 'disconnect']),
            'POST oauth/claim'              => $admin([$this, 'claim']),
            'GET sources'                   => [$this, 'listSources'],
            'POST sources'                  => $admin([$this, 'addSource']),
            'POST sources/connect'          => $admin([$this, 'connectSource']),
            'POST sources/{key}/delete'     => $admin([$this, 'deleteSource']),
            'POST sync'                     => [$this, 'syncRoute'],
            'GET media'                     => [$this, 'listMedia'],
            'POST media/{id}/toggle-hidden' => [$this, 'toggleHidden'],
            'GET feeds'                     => [$this, 'listFeeds'],
            'POST feeds'                    => [$this, 'createFeed'],
            'POST feeds/{id}'               => [$this, 'updateFeed'],
            'POST feeds/{id}/delete'        => [$this, 'deleteFeed'],
            'POST preview'                  => [$this, 'preview'],
        ];
    }

    /** Public: the browser comes back here from UX1 Network app after a sign-in. */
    public function publicRoutes(): array
    {
        return [
            'GET return' => ['handler' => [$this, 'oauthReturn'], 'auth' => 'none', 'limit' => [20, 60], 'max_body' => 1024],
        ];
    }

    private function store(): MediaStore
    {
        return new MediaStore($this->ctx()->db());
    }

    private function service(): Service
    {
        return new Service($this->ctx());
    }

    private function feeds(): FeedStore
    {
        return new FeedStore($this->ctx()->db());
    }

    public function status(ApiRequest $r): array
    {
        $ctx     = $this->ctx();
        $store   = $this->store();
        $service = $this->service();
        $mode    = $service->instagramMode();
        $conn    = $mode === 'legacy' ? $service->legacyConnectionId() : 0;
        $source  = $mode === 'broker' ? $service->sourceList()['instagram'] ?? [] : [];
        $prof    = $store->getJson('profile');

        return [
            'ca'         => ['availability' => CaSource::availability($ctx)],
            'connection' => [
                'id'              => $conn,
                'connected'       => $mode !== '',
                'mode'            => $mode,
                'username'        => (string) ($prof['username'] ?? $source['username'] ?? ''),
                'name'            => (string) ($prof['name'] ?? ''),
                'account_type'    => (string) ($prof['account_type'] ?? ''),
                'followers_count' => $prof['followers_count'] ?? null,
                'media_count'     => $prof['media_count'] ?? null,
                'connected_at'    => $store->getMeta('connected_at'),
                'expires_at'      => (int) ($source['expires_at'] ?? 0),
                'lost'            => $store->getMeta('connection_lost') === '1',
            ],
            'cache' => [
                'posts'        => $store->count(),
                'hidden'       => $store->count(true),
                'local_images' => $store->countWithLocalFile(),
                'full'         => $store->getMeta('cache_full') === '1',
                'last_sync'    => [
                    'at'      => $store->getMeta('last_sync_at'),
                    'status'  => $store->getMeta('last_sync_status'),
                    'message' => $store->getMeta('last_sync_message'),
                ],
            ],
            'has_sources'  => $service->hasSources(),
            'youtube_key'  => (string) $ctx->setting('youtube_api_key', '') !== '',
            'can_admin'    => (bool) $r->user()->authorise('core.admin', 'com_uxstudio'),
            'tag'          => '{uxstudio_instagram}',
            'image_dir'    => ImageCache::DIR,
            'store_images' => (bool) $ctx->setting('store_images', true),
        ];
    }

    /** POST connect: the address of the Instagram sign-in. */
    public function connect(ApiRequest $r): array
    {
        return ['auth_url' => $this->service()->authorize('instagram', (int) $r->user()->id)];
    }

    /** POST sources/connect {network}: the address of the Facebook / TikTok / LinkedIn sign-in. */
    public function connectSource(ApiRequest $r): array
    {
        $network = $r->string('network');
        if (!\in_array($network, Networks::SIGNED, true)) {
            throw new ApiException($this->ctx()->t('UXS_INSTAGRAM_FEED_ERR_NETWORK'), 422, 'invalid_network');
        }

        return ['auth_url' => $this->service()->authorize($network, (int) $r->user()->id)];
    }

    /**
     * GET return (public): UX1 Network app sends the browser here with `state` and `ticket` or `error`. Nothing is read or
     * written: the values are passed on to the administration, where claim() checks them against the signed-in session.
     */
    public function oauthReturn(ApiRequest $r): array
    {
        $pick  = static fn (string $key, string $pattern): string => preg_match($pattern, $r->string($key)) ? $r->string($key) : '';
        $query = array_filter([
            'uxs_oauth_state'  => $pick('state', '/^[a-f0-9]{32}$/'),
            'uxs_oauth_ticket' => $pick('ticket', '/^[A-Za-z0-9_-]{16,128}$/'),
            'uxs_oauth_error'  => $pick('error', '/^(access_denied|exchange_failed|no_account)$/'),
        ]);
        $this->ctx()->app()->redirect(Uri::root() . 'administrator/index.php?' . http_build_query(['option' => 'com_uxstudio'] + $query) . '#/module?id=instagram-feed');

        return [];
    }

    /** POST oauth/claim {state, ticket, error}: finishes the sign-in. */
    public function claim(ApiRequest $r): array
    {
        return $this->service()->claim($r->string('state'), $r->string('ticket'), $r->string('error'), (int) $r->user()->id);
    }

    public function disconnect(ApiRequest $r): array
    {
        return ['connected' => false, 'revoked' => $this->service()->disconnectInstagram()];
    }

    public function listSources(ApiRequest $r): array
    {
        return ['items' => array_values($this->service()->sourceList()), 'max' => Service::MAX_SOURCES];
    }

    public function addSource(ApiRequest $r): array
    {
        return ['key' => $this->service()->addPublic($r->string('network'), $r->string('address'))];
    }

    public function deleteSource(ApiRequest $r): array
    {
        $key = $r->param('key');
        if (!isset($this->service()->sourceList()[$key])) {
            throw new ApiException($this->ctx()->t('UXS_INSTAGRAM_FEED_ERR_SOURCE'), 404, 'not_found');
        }
        $this->service()->remove($key);

        return ['deleted' => $key];
    }

    public function syncRoute(ApiRequest $r): array
    {
        return $this->sync();
    }

    /**
     * Reads every source into the cache.
     *
     * @return array<string,mixed>
     * @throws ApiException
     */
    public function sync(): array
    {
        return $this->service()->sync();
    }

    public function listMedia(ApiRequest $r): array
    {
        $page = $this->store()->page(max(1, $r->int('page', 1)), $r->int('per_page', 24));
        foreach ($page['items'] as &$item) {
            $item['image_url'] = Renderer::imageUrl($item);
            $item['local']     = $item['local_file'] !== '' && ImageCache::exists($item['local_file']);
            unset($item['local_file'], $item['media_url'], $item['thumbnail_url'], $item['embed_url']);
        }
        unset($item);

        return $page;
    }

    public function toggleHidden(ApiRequest $r): array
    {
        $store = $this->store();
        $id    = (int) $r->param('id');
        $row   = $store->get($id);
        if ($row === null) {
            throw new ApiException($this->ctx()->t('UXS_INSTAGRAM_FEED_ERR_NOT_FOUND'), 404, 'not_found');
        }
        $store->setHidden($id, !$row['is_hidden']);

        return ['id' => $id, 'is_hidden' => !$row['is_hidden']];
    }

    // ---------------------------------------------------------------- saved feeds

    public function listFeeds(ApiRequest $r): array
    {
        return ['items' => $this->feeds()->all(), 'max' => FeedStore::MAX];
    }

    public function createFeed(ApiRequest $r): array
    {
        if (\count($this->feeds()->all()) >= FeedStore::MAX) {
            throw new ApiException($this->ctx()->t('UXS_INSTAGRAM_FEED_ERR_TOO_MANY_FEEDS', FeedStore::MAX), 422, 'too_many');
        }

        [$name, $config] = $this->feedValues($r, null);

        return (array) $this->feeds()->get($this->feeds()->save(null, $name, $config));
    }

    public function updateFeed(ApiRequest $r): array
    {
        $id = $this->requireFeed($r)['id'];
        if (!$this->feeds()->update($id, $r->string('version'), fn (array $feed): array => $this->feedValues($r, $feed))) {
            throw new ApiException($this->ctx()->t('UXS_INSTAGRAM_FEED_ERR_FEED_CHANGED'), 409, 'conflict');
        }

        return (array) $this->feeds()->get($id);
    }

    public function deleteFeed(ApiRequest $r): array
    {
        $id = $this->requireFeed($r)['id'];
        $this->feeds()->delete($id);

        return ['deleted' => $id];
    }

    private function requireFeed(ApiRequest $r): array
    {
        return $this->feeds()->get((int) $r->param('id'))
            ?? throw new ApiException($this->ctx()->t('UXS_INSTAGRAM_FEED_ERR_FEED'), 404, 'not_found');
    }

    /**
     * Name and configuration to store. What a request leaves out keeps its stored value. The custom script runs on the
     * public site: only a Super User level (core.admin) may change it, everybody else keeps what is stored.
     *
     * @param array{name:string,config:array<string,mixed>}|null $feed the stored feed, null for a new one
     * @return array{0:string,1:array<string,mixed>}
     */
    private function feedValues(ApiRequest $r, ?array $feed): array
    {
        $name   = $r->input('name') === null && $feed ? $feed['name'] : mb_substr(trim(strip_tags($r->string('name'))), 0, 120);
        $input  = $r->input('config');
        $config = FeedRenderer::normalize((\is_array($input) ? $input : []) + ($feed['config'] ?? []));
        if (!$r->user()->authorise('core.admin', 'com_uxstudio')) {
            $config['custom_js'] = $feed['config']['custom_js'] ?? '';
        }

        return [$name !== '' ? $name : $this->ctx()->t('UXS_INSTAGRAM_FEED_FEED_NAME'), $config];
    }

    public function preview(ApiRequest $r): array
    {
        $input  = $r->input('config');
        $config = FeedRenderer::normalize(\is_array($input) ? $input : []);
        if (!$r->user()->authorise('core.admin', 'com_uxstudio')) {
            $config['custom_js'] = '';
        }

        $feed = (new FeedFront($this->ctx(), $this->service()))->preview($config);
        // A whole document for the sandboxed preview frame of the editor.
        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<link rel="stylesheet" href="' . htmlspecialchars($this->ctx()->assetUrl('feed.css'), ENT_QUOTES, 'UTF-8') . '">'
            . '<style>body{margin:0;padding:16px;font-family:system-ui,sans-serif;}' . $feed['css'] . '</style></head><body>' . $feed['html']
            . '<script src="' . htmlspecialchars($this->ctx()->assetUrl('feed.js'), ENT_QUOTES, 'UTF-8') . '"></script>'
            . ($feed['js'] !== '' ? '<script>' . $feed['js'] . '</script>' : '') . '</body></html>';

        return ['html' => $html, 'sample' => $feed['sample'], 'can_script' => (bool) $r->user()->authorise('core.admin', 'com_uxstudio')];
    }

    // ---------------------------------------------------------------- scheduler / widget

    public function tasks(): array
    {
        // Runs hourly, the callable honours the "interval" setting itself.
        return ['sync' => ['label' => 'UXS_INSTAGRAM_FEED_JOB_SYNC', 'callable' => [$this, 'syncJob'], 'interval' => 'PT1H']];
    }

    public function syncJob(): string
    {
        $ctx   = $this->ctx();
        $store = $this->store();
        // The scheduler may run before an administrator request applied the migrations of an update.
        if (!$store->hasSources()) {
            return 'skipped (database update pending)';
        }
        try {
            $connected = $ctx->setting('auto_sync', true) && $this->service()->hasSources();
        } catch (\Throwable $e) {
            return 'error: ' . $e->getMessage();
        }
        if (!$connected) {
            return 'skipped (auto sync off or no account connected)';
        }
        $hours = self::INTERVAL_HOURS[(string) $ctx->setting('sync_interval', '6h')] ?? 6;
        $last  = strtotime($store->getMeta('last_sync_at') . ' UTC');
        // A run that failed altogether or ran out of time is retried at the next hourly tick. One where some sources
        // answered ('partial') waits for the interval like a successful one: a broken source must not make all of them hourly.
        if ($last && \in_array($store->getMeta('last_sync_status'), ['ok', 'partial'], true) && time() - $last < $hours * 3600 - 300) {
            return 'skipped (synchronised recently)';
        }
        try {
            $res = $this->sync();
        } catch (\Throwable $e) {
            // Recorded in the module state (shown in the administration). Returned as text, not thrown: a failing source must
            // not make the Joomla scheduler e-mail the administrators on every run.
            return 'error: ' . $e->getMessage();
        }

        $text = $res['new'] . ' new, ' . $res['updated'] . ' updated, ' . $res['removed'] . ' removed, ' . $res['images'] . ' images';
        foreach ($res['errors'] as $error) {
            $text .= '; ' . $error['source'] . ': ' . $error['message'];
        }

        return mb_substr($text, 0, 500);
    }

    public function dashboardWidget(): ?array
    {
        try {
            $store = $this->store();
            $posts = $store->count();
            $lost  = $store->getMeta('connection_lost') === '1';
            $conn  = $this->service()->hasSources();
        } catch (\Throwable $e) {
            return null;
        }

        return [
            'title'  => $this->ctx()->t('UXS_INSTAGRAM_FEED_NAME'),
            'value'  => $conn ? $posts : '-',
            'text'   => $conn ? Text::plural('UXS_INSTAGRAM_FEED_WIDGET_TEXT', $posts) : $this->ctx()->t('UXS_INSTAGRAM_FEED_WIDGET_NOT_CONNECTED'),
            'status' => !$conn || $lost ? 'warn' : ($posts > 0 ? 'ok' : 'warn'),
        ];
    }

    // ---------------------------------------------------------------- migrations

    public function migrations(): array
    {
        $tail = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci';

        return [
            1 => [
                'CREATE TABLE IF NOT EXISTS `#__uxstudio_instagram_media` ('
                . '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT, '
                . '`instagram_id` VARCHAR(64) NOT NULL, '
                . '`media_type` VARCHAR(24) NOT NULL DEFAULT \'IMAGE\', '
                . '`media_url` VARCHAR(1000) NOT NULL DEFAULT \'\', '
                . '`thumbnail_url` VARCHAR(1000) NOT NULL DEFAULT \'\', '
                . '`permalink` VARCHAR(1000) NOT NULL DEFAULT \'\', '
                . '`caption` MEDIUMTEXT NULL, '
                . '`hashtags` TEXT NULL, '
                . '`media_timestamp` DATETIME NULL, '
                . '`like_count` INT UNSIGNED NULL, '
                . '`comments_count` INT UNSIGNED NULL, '
                . '`local_file` VARCHAR(64) NOT NULL DEFAULT \'\', '
                . '`is_hidden` TINYINT(1) NOT NULL DEFAULT 0, '
                . '`synced_at` DATETIME NOT NULL, '
                . 'PRIMARY KEY (`id`), UNIQUE KEY `uniq_instagram_id` (`instagram_id`), KEY `idx_visible_time` (`is_hidden`, `media_timestamp`)'
                . ')' . $tail,
                'CREATE TABLE IF NOT EXISTS `#__uxstudio_instagram_meta` ('
                . '`name` VARCHAR(64) NOT NULL, `value` TEXT NULL, `updated_at` DATETIME NOT NULL, PRIMARY KEY (`name`)'
                . ')' . $tail,
            ],
            2 => ['ALTER TABLE `#__uxstudio_instagram_media` ADD COLUMN `dl_fail` TINYINT UNSIGNED NOT NULL DEFAULT 0'],
            // Posts of several sources; the networks have longer addresses than Instagram had room for.
            3 => [
                'ALTER TABLE `#__uxstudio_instagram_media` '
                . 'ADD COLUMN `source_key` VARCHAR(48) NOT NULL DEFAULT \'instagram\', '
                . 'ADD COLUMN `title` VARCHAR(500) NOT NULL DEFAULT \'\', '
                . 'ADD COLUMN `embed_url` VARCHAR(2048) NOT NULL DEFAULT \'\', '
                . 'ADD COLUMN `view_count` BIGINT UNSIGNED NULL, '
                . 'ADD COLUMN `duration` INT UNSIGNED NULL, '
                . 'MODIFY `media_url` VARCHAR(2048) NOT NULL DEFAULT \'\', '
                . 'MODIFY `thumbnail_url` VARCHAR(2048) NOT NULL DEFAULT \'\', '
                . 'MODIFY `permalink` VARCHAR(2048) NOT NULL DEFAULT \'\', '
                . 'DROP INDEX `uniq_instagram_id`, '
                . 'ADD UNIQUE KEY `uniq_source_post` (`source_key`, `instagram_id`)',
            ],
            4 => [
                'CREATE TABLE IF NOT EXISTS `#__uxstudio_social_sources` ('
                . '`source_key` VARCHAR(48) NOT NULL, `network` VARCHAR(16) NOT NULL, `generation` CHAR(16) NOT NULL, '
                . '`data` MEDIUMTEXT NOT NULL, `tokens` TEXT NULL, `created_at` DATETIME NOT NULL, PRIMARY KEY (`source_key`)'
                . ')' . $tail,
            ],
            5 => [
                'CREATE TABLE IF NOT EXISTS `#__uxstudio_social_feeds` ('
                . '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT, `name` VARCHAR(255) NOT NULL DEFAULT \'\', '
                . '`config` MEDIUMTEXT NOT NULL, `created_at` DATETIME NOT NULL, PRIMARY KEY (`id`)'
                . ')' . $tail,
            ],
        ];
    }

    // ---------------------------------------------------------------- front end

    /**
     * Rendered feed for mod_uxstudio_instagram and the content tag. $o overrides the module settings; empty / null values
     * mean "use the setting": layout, count, columns, columns_tablet, columns_mobile, show_likes, gap, show_caption, show_follow, heading, css_class, hashtags, exclude.
     * feed_id > 0 shows a saved feed of the editor instead. A public page never fails because of the feed.
     *
     * @param array<string,mixed> $o
     */
    public function renderFront(array $o = []): string
    {
        try {
            if ((int) ($o['feed_id'] ?? 0) > 0) {
                $html    = $this->renderFeed((int) $o['feed_id'], []);
                $heading = trim((string) ($o['heading'] ?? ''));

                return $html !== '' && $heading !== '' ? '<h3 class="uxs-ig__heading">' . htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') . '</h3>' . $html : $html;
            }

            return $this->renderClassic($o);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * A saved feed. id 0 = the newest saved one, without any the defaults over every source.
     *
     * @param array<string,mixed> $overrides config keys of this place
     */
    public function renderFeed(int $id, array $overrides): string
    {
        try {
            $feed = $id > 0 ? $this->feeds()->get($id) : ($this->feeds()->all()[0] ?? null);
            if ($id > 0 && $feed === null) {
                return $this->adminNotice('UXS_INSTAGRAM_FEED_F_FEED_NOT_FOUND');
            }
            $config = FeedRenderer::normalize($overrides + ($feed['config'] ?? ['sources' => '']));
            $front  = new FeedFront($this->ctx(), $this->service());
            $result = $front->render($config);

            return $result === null ? $this->adminNotice('UXS_INSTAGRAM_FEED_NOTICE_NO_POSTS') : $front->enqueue($result);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** @param array<string,mixed> $o */
    private function renderClassic(array $o): string
    {
        $ctx  = $this->ctx();
        $pick = static fn (string $key, mixed $setting): mixed => ($o[$key] ?? '') === '' || $o[$key] === null ? $setting : $o[$key];
        $bool = static fn (mixed $v): bool => filter_var($v, FILTER_VALIDATE_BOOLEAN);

        $count   = max(1, min(50, (int) $pick('count', $ctx->setting('count', 12))));
        $include = Item::tagList((string) $pick('hashtags', $ctx->setting('include_hashtags', '')));
        $exclude = Item::tagList((string) $pick('exclude', $ctx->setting('exclude_hashtags', '')));
        $types   = array_values(array_intersect((array) $ctx->setting('media_types', Item::TYPES), Item::TYPES));

        $store = $this->store();
        // Hashtag filters work on a larger window than the number to show.
        $rows = $types ? $store->visible($types, $include || $exclude ? 200 : $count, ['instagram']) : [];
        if ($include || $exclude) {
            $rows = array_values(array_filter($rows, static function (array $row) use ($include, $exclude): bool {
                if ($exclude && array_intersect($row['hashtags'], $exclude)) {
                    return false;
                }

                return !$include || array_intersect($row['hashtags'], $include);
            }));
        }
        $rows = \array_slice($rows, 0, $count);

        if (!$rows) {
            return $this->emptyNotice();
        }

        $layout = (string) $pick('layout', $ctx->setting('layout', 'grid'));
        $prof   = $store->getJson('profile');
        $html   = Renderer::render($rows, [
            'layout'         => $layout,
            'columns'        => (int) $pick('columns', $ctx->setting('columns', 4)),
            'columns_tablet' => (string) $pick('columns_tablet', $ctx->setting('columns_tablet', 'auto')),
            'columns_mobile' => (string) $pick('columns_mobile', $ctx->setting('columns_mobile', 'auto')),
            'show_likes'     => $bool($pick('show_likes', $ctx->setting('show_likes', false))),
            'allow_remote'   => !$ctx->setting('store_images', true),
            'gap'            => (int) $pick('gap', $ctx->setting('gap', 8)),
            'show_caption'   => $bool($pick('show_caption', $ctx->setting('show_caption', false))),
            'caption_length' => (int) $ctx->setting('caption_length', 100),
            'show_follow'    => $bool($pick('show_follow', $ctx->setting('show_follow', true))),
            'link_target'    => (string) $ctx->setting('link_target', '_blank'),
            'heading'        => (string) ($o['heading'] ?? ''),
            'css_class'      => (string) ($o['css_class'] ?? ''),
            'username'       => (string) ($prof['username'] ?? ''),
        ]);

        $ctx->useStyle('instagram.css');
        if ($layout === 'carousel') {
            $ctx->useScript('instagram.js');
        }

        return $html;
    }

    /** Nothing to show: visitors see nothing, administrators see what is missing. */
    private function emptyNotice(): string
    {
        if ($this->service()->instagramMode() === '') {
            return $this->adminNotice(CaSource::availability($this->ctx()) === 'ok' ? 'UXS_INSTAGRAM_FEED_NOTICE_NOT_CONNECTED' : 'UXS_INSTAGRAM_FEED_NOTICE_NO_CA');
        }

        return $this->adminNotice('UXS_INSTAGRAM_FEED_NOTICE_NO_POSTS');
    }

    private function adminNotice(string $key): string
    {
        $ctx = $this->ctx();
        try {
            $identity = $ctx->app()->getIdentity();
            if (!$identity || !$identity->authorise('core.manage', 'com_uxstudio')) {
                return '';
            }
        } catch (\Throwable $e) {
            return '';
        }
        $ctx->useStyle('instagram.css');

        return Renderer::notice($ctx->t($key));
    }

    /** onContentPrepare: replaces {uxstudio_instagram ...} and {uxstudio_social ...} in an article / custom module. */
    public function contentPrepare(Event $event): void
    {
        $item = $event->hasArgument('subject') ? $event->getArgument('subject') : $event->getArgument(1);
        if (!\is_object($item) || !isset($item->text) || !\is_string($item->text)
            || (!str_contains($item->text, '{uxstudio_instagram') && !str_contains($item->text, '{uxstudio_social'))) {
            return;
        }

        $item->text = preg_replace_callback(
            '/\{uxstudio_(instagram|social)(?![a-z_])([^}]*)\}/',
            function (array $m): string {
                $o = [];
                if (preg_match_all('/([a-z_]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\']+))/i', $m[2], $pairs, PREG_SET_ORDER)) {
                    foreach ($pairs as $p) {
                        $o[strtolower($p[1])] = ($p[4] ?? '') !== '' ? $p[4] : (($p[3] ?? '') !== '' ? $p[3] : ($p[2] ?? ''));
                    }
                }
                $id = (int) ($o['id'] ?? 0);
                if ($m[1] === 'social' || $id > 0) {
                    return $this->renderFeed($id, self::overrides($o));
                }

                return $this->renderFront(array_intersect_key($o, array_flip(
                    ['layout', 'count', 'columns', 'columns_tablet', 'columns_mobile', 'show_likes', 'gap', 'show_caption', 'show_follow', 'heading', 'hashtags', 'exclude']
                )));
            },
            $item->text
        ) ?? $item->text;
    }

    /**
     * Attributes of a tag that change a saved feed for one place.
     *
     * @param array<string,string> $o
     * @return array<string,mixed>
     */
    private static function overrides(array $o): array
    {
        $map = [
            'theme' => 'theme', 'limit' => 'item_limit', 'cols' => 'cols_desktop', 'gap' => 'gap_px', 'show_caption' => 'show_caption',
            'show_likes' => 'show_likes', 'show_follow' => 'show_follow', 'include_hashtags' => 'include_hashtags', 'exclude_hashtags' => 'exclude_hashtags',
        ];
        $out = [];
        foreach ($map as $attribute => $key) {
            if (isset($o[$attribute]) && $o[$attribute] !== '') {
                $out[$key] = str_starts_with($attribute, 'show_') ? filter_var($o[$attribute], FILTER_VALIDATE_BOOLEAN) : $o[$attribute];
            }
        }

        return $out;
    }
}
