<?php

namespace Ux1\UxStudio\Modules\InstagramFeed;

\defined('_JEXEC') or die;

/**
 * A saved feed: config normalisation and HTML output, shared by the site and the live preview of the editor (port of the
 * WordPress FeedRenderer; class names match so media/modules/instagram-feed/feed.css and feed.js are the same).
 *
 * It reads nothing itself. Everything from outside is escaped here, addresses are limited to https (and this site's own
 * files). The per-feed CSS variables, custom CSS and custom script are returned separately so the site can hand them to
 * the WebAssetManager (CSP nonces / hashes); the markup has no inline style or script.
 */
final class FeedRenderer
{
    public const THEMES       = ['grid', 'masonry', 'carousel', 'slider', 'highlight', 'showcase', 'list', 'single'];
    public const POST_STYLES  = ['card', 'post', 'video', 'caption', 'overlay', 'user', 'handle', 'badge', 'clean'];
    public const HEADERS      = ['none', 'profile', 'centered', 'cover', 'title'];
    public const SCHEMES      = ['transparent', 'light', 'outline', 'soft', 'deep', 'dark', 'dark_outline'];
    public const ASPECTS      = ['square', 'portrait', 'original'];
    public const SORTS        = ['newest', 'oldest', 'likes', 'comments', 'random'];
    public const CLICKS       = ['popup', 'new_tab', 'same_tab', 'none'];
    public const POPUP_STYLES = ['slider', 'feed'];
    public const FONTS        = ['inherit', 'system', 'serif', 'rounded', 'mono', 'custom'];
    public const LANGUAGES    = ['auto', 'cs_CZ', 'en_US'];
    public const TABS         = ['none', 'sources', 'views'];

    /** Colour overrides of the chosen scheme: config key => CSS variable. */
    private const COLORS = [
        'c_bg' => '--ig-bg', 'c_text' => '--ig-text', 'c_card' => '--ig-card', 'c_card_text' => '--ig-card-text', 'c_muted' => '--ig-muted',
        'c_border' => '--ig-border', 'c_button' => '--ig-btn', 'c_button_text' => '--ig-btn-text', 'c_overlay' => '--ig-overlay',
        'c_popup_bg' => '--ig-popup-bg', 'c_popup_text' => '--ig-popup-text', 'c_arrow_bg' => '--ig-arrow-bg', 'c_arrow' => '--ig-arrow',
    ];

    /** On/off options that are on unless a saved config says otherwise. */
    private const ON_BY_DEFAULT = ['arrows', 'loop', 'show_user', 'show_date', 'show_icon', 'popup_user', 'popup_caption', 'popup_date', 'show_action', 'video_autoplay', 'show_title', 'show_views'];

    /** Most posts one feed can reveal through "Load more". */
    public const LOAD_MORE_MAX = 100;

    /**
     * @param \Closure $t    fn(string $key, mixed ...$args): string, the UXS_INSTAGRAM_FEED_F_<key> phrase
     * @param \DateTimeZone $zone time zone of the site
     */
    public function __construct(private \Closure $t, private \DateTimeZone $zone)
    {
    }

    /**
     * @param array<string,mixed> $data raw config
     * @return array<string,mixed> every key, clamped to its allowed values
     */
    public static function normalize(array $data): array
    {
        $str    = static fn (mixed $v): string => \is_scalar($v) ? (string) $v : '';
        $line   = static fn (mixed $v, int $max): string => mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags(mb_scrub($str($v))))), 0, $max);
        $choice = static fn (string $key, array $allowed, string $fallback): string => \in_array($data[$key] ?? null, $allowed, true) ? $data[$key] : $fallback;
        $clamp  = static fn (string $key, int $default, int $min, int $max): int => max($min, min($max, (int) (is_numeric($data[$key] ?? null) ? $data[$key] : $default)));
        $color  = static fn (mixed $v): string => preg_match('/^#([0-9a-f]{3}){1,2}$/i', $str($v)) ? $str($v) : '';
        $list   = static fn (mixed $v): string => \is_array($v) ? implode(',', array_filter($v, 'is_scalar')) : $str($v);

        $types = (string) preg_replace('/[^A-Z,_]/', '', strtoupper($list($data['media_types'] ?? '')));
        $tags  = implode(',', Item::tagList($list($data['include_hashtags'] ?? '')));
        $not   = implode(',', Item::tagList($list($data['exclude_hashtags'] ?? '')));
        $link  = ($data['link_target'] ?? '_blank') === '_self' ? '_self' : '_blank';

        $config = [
            // An empty list means every connected source.
            'sources'          => implode(',', \array_slice(array_filter(explode(',', (string) preg_replace('/[^a-z0-9,-]/', '', $list($data['sources'] ?? '')))), 0, 20)),
            'tabs'             => $choice('tabs', self::TABS, 'none'),
            'height'           => $clamp('height', 0, 0, 2000),
            'theme'            => $choice('theme', self::THEMES, 'grid'),
            'post_style'       => $choice('post_style', self::POST_STYLES, 'card'),
            'header'           => $choice('header', self::HEADERS, 'none'),
            'header_title'     => $line($data['header_title'] ?? '', 120),
            'color_scheme'     => $choice('color_scheme', self::SCHEMES, 'transparent'),
            'accent'           => $color($data['accent'] ?? '') ?: '#0095f6',
            'font'             => $choice('font', self::FONTS, 'inherit'),
            'font_custom'      => mb_substr((string) preg_replace('/[^\p{L}0-9 -]/u', '', mb_scrub($str($data['font_custom'] ?? ''))), 0, 60),
            'font_size'        => $clamp('font_size', 0, 0, 24),
            'aspect'           => $choice('aspect', self::ASPECTS, 'square'),
            'radius'           => $clamp('radius', 6, 0, 40),
            'gap_px'           => $clamp('gap_px', 8, 0, 100),
            'max_width'        => $clamp('max_width', 0, 0, 2400),
            'item_limit'       => $clamp('item_limit', 12, 1, 200),
            'cols_mode'        => ($data['cols_mode'] ?? '') === 'auto' ? 'auto' : 'manual',
            'cols_desktop'     => $clamp('cols_desktop', 4, 1, 12),
            'cols_tablet'      => $clamp('cols_tablet', 3, 1, 12),
            'cols_mobile'      => $clamp('cols_mobile', 2, 1, 12),
            'sort'             => $choice('sort', self::SORTS, 'newest'),
            'click'            => $choice('click', self::CLICKS, $link === '_self' ? 'same_tab' : 'new_tab'),
            'popup_style'      => $choice('popup_style', self::POPUP_STYLES, 'slider'),
            'language'         => $choice('language', self::LANGUAGES, 'auto'),
            'date_style'       => ($data['date_style'] ?? '') === 'relative' ? 'relative' : 'absolute',
            'scroll_by'        => ($data['scroll_by'] ?? '') === 'page' ? 'page' : 'item',
            'link_target'      => $link,
            'load_more'        => !empty($data['load_more']),
            'dots'             => !empty($data['dots']),
            'analytics'        => !empty($data['analytics']),
            'autoplay'         => $clamp('autoplay', 0, 0, 30),
            'show_likes'       => !empty($data['show_likes']),
            'show_comments'    => !empty($data['show_comments']),
            'show_share'       => !empty($data['show_share']),
            'show_caption'     => !empty($data['show_caption']),
            'show_follow'      => !empty($data['show_follow']),
            'popup_stats'      => !\array_key_exists('popup_stats', $data) || !empty($data['popup_stats']),
            'follow_text'      => $line($data['follow_text'] ?? '', 60),
            'caption_length'   => $clamp('caption_length', 120, 0, 1000),
            'custom_css'       => self::css($str($data['custom_css'] ?? '')),
            'custom_js'        => self::js($str($data['custom_js'] ?? '')),
            'media_types'      => $types !== '' ? $types : implode(',', Item::TYPES),
            'include_hashtags' => $tags,
            'exclude_hashtags' => $not,
        ];
        foreach (self::ON_BY_DEFAULT as $key) {
            $config[$key] = !\array_key_exists($key, $data) || !empty($data[$key]);
        }
        foreach (array_keys(self::COLORS) as $key) {
            $config[$key] = $color($data[$key] ?? '');
        }

        return $config;
    }

    /** Layouts that slide sideways. */
    private static function isTrack(array $config): bool
    {
        return \in_array($config['theme'], ['carousel', 'slider', 'showcase'], true);
    }

    /** Whether posts beyond the limit wait behind "Load more". */
    public static function revealsMore(array $config): bool
    {
        return $config['load_more'] && !self::isTrack($config);
    }

    /**
     * @param array<string,mixed>               $config  normalised
     * @param array<int,array<string,mixed>>    $items   source, profile, image, video, embed, permalink, title, caption, type, time, likes, comments, views, duration
     * @param array<string,array<string,mixed>> $sources profiles by source key: network, username, name, avatar, banner, url, posts, followers, follows, views
     * @return array{html:string,css:string,js:string}
     */
    public function render(array $config, array $items, array $sources): array
    {
        $uid   = 'uxs-feed-' . bin2hex(random_bytes(5));
        $theme = (string) $config['theme'];

        if ($theme === 'single') {
            $items = \array_slice($items, 0, 1);
        }
        $track    = self::isTrack($config);
        $loadMore = self::revealsMore($config) && \count($items) > $config['item_limit'];
        $mixed    = \count($sources) > 1;

        $classes = ['uxstudio-ig', 'uxstudio-ig--' . $theme, 'uxstudio-ig--style-' . $config['post_style'],
            'uxstudio-ig--scheme-' . $config['color_scheme'], 'uxstudio-ig--aspect-' . $config['aspect']];
        if ($config['cols_mode'] === 'auto' && !\in_array($theme, ['slider', 'list', 'single'], true)) {
            $classes[] = 'uxstudio-ig--auto';
        }
        if ($config['height'] > 0 && !$track) {
            $classes[] = 'uxstudio-ig--scroll';
        }

        $flags = [
            'autoplay' => (int) $config['autoplay'], 'loop' => (int) $config['loop'], 'dots' => (int) ($track && $config['dots']),
            'scroll' => $config['scroll_by'], 'ga' => (int) $config['analytics'], 'popup' => $config['popup_style'],
            'video' => (int) $config['video_autoplay'], 'popup-user' => (int) $config['popup_user'],
            'label-close' => $this->t('CLOSE'), 'label-prev' => $this->t('PREV'), 'label-next' => $this->t('NEXT'), 'label-copied' => $this->t('COPIED'),
        ];
        $html = '<div id="' . $uid . '" class="' . self::e(implode(' ', $classes)) . '"';
        foreach ($flags as $name => $value) {
            $html .= ' data-' . $name . '="' . self::e((string) $value) . '"';
        }
        $html .= '>';

        $html .= $this->header($config, (array) reset($sources));
        $html .= $this->tabs($config, $sources);

        $html .= '<div class="uxstudio-ig__viewport"><div class="uxstudio-ig__list">';
        foreach (array_values($items) as $index => $item) {
            $html .= $this->item($config, $item, $mixed, $loadMore && $index >= $config['item_limit']);
        }
        $html .= '</div>';
        if ($track && $config['arrows']) {
            $html .= '<button type="button" class="uxstudio-ig__arrow uxstudio-ig__arrow--prev" data-ig-move="-1" aria-label="' . self::e($this->t('PREV')) . '">' . self::icon('prev') . '</button>';
            $html .= '<button type="button" class="uxstudio-ig__arrow uxstudio-ig__arrow--next" data-ig-move="1" aria-label="' . self::e($this->t('NEXT')) . '">' . self::icon('next') . '</button>';
        }
        $html .= '</div>';

        if ($loadMore) {
            $html .= '<div class="uxstudio-ig__more-wrap"><button type="button" class="uxstudio-ig__button uxstudio-ig__button--ghost" data-ig-more="' . (int) $config['item_limit'] . '">' . self::e($this->t('LOAD_MORE')) . '</button></div>';
        }

        // The profile headers carry their own button.
        if ($config['show_follow'] && !\in_array($config['header'], ['profile', 'centered', 'cover'], true)) {
            $buttons = '';
            $named   = \count(array_unique(array_column($sources, 'network'))) > 1;
            $seen    = [];
            foreach ($sources as $profile) {
                // A channel and its playlist need one button, the channel's.
                if (!isset($seen[$profile['network']])) {
                    $buttons .= $this->followButton($config, $profile, $named);
                    $seen[$profile['network']] = true;
                }
            }
            if ($buttons !== '') {
                $html .= '<div class="uxstudio-ig__follow-wrap">' . $buttons . '</div>';
            }
        }
        $html .= '</div>';

        $css = '#' . $uid . '{' . self::variables($config) . '}';
        if ($config['custom_css'] !== '') {
            $css .= '#' . $uid . '{' . $config['custom_css'] . '}';
        }
        // Runs once the document is ready (the head of the page holds inline scripts).
        $js = $config['custom_js'] === '' ? '' : "(function(run){document.readyState==='loading'?document.addEventListener('DOMContentLoaded',run):run();})(function(){(function(feed){\n"
            . $config['custom_js'] . "\n}(document.getElementById('" . $uid . "')));});";

        return ['html' => $html, 'css' => $css, 'js' => $js];
    }

    /** Switches above the posts: by source, or between posts and a plain photo grid. */
    private function tabs(array $config, array $sources): string
    {
        $tabs = [];
        if ($config['tabs'] === 'sources' && \count($sources) > 1) {
            $tabs[''] = $this->t('ALL');
            $networks = array_count_values(array_column($sources, 'network'));
            foreach ($sources as $key => $profile) {
                $tabs[$key] = $networks[$profile['network']] > 1 && (string) $profile['username'] !== '' ? (string) $profile['username'] : Networks::label((string) $profile['network']);
            }
        } elseif ($config['tabs'] === 'views' && !self::isTrack($config)) {
            $tabs = ['' => $this->t('POSTS'), 'photos' => $this->t('PHOTOS')];
        }
        if (!$tabs) {
            return '';
        }
        $attribute = $config['tabs'] === 'sources' ? 'data-ig-source' : 'data-ig-view';
        $html      = '<div class="uxstudio-ig__tabs" role="group">';
        foreach ($tabs as $value => $label) {
            $html .= '<button type="button" class="uxstudio-ig__tab" ' . $attribute . '="' . self::e((string) $value) . '" aria-pressed="' . ($value === '' ? 'true' : 'false') . '">' . self::e($label) . '</button>';
        }

        return $html . '</div>';
    }

    /** CSS variables of one feed (every value is a clamped number, a checked colour or a fixed string). */
    private static function variables(array $config): string
    {
        $cols = \in_array($config['theme'], ['slider', 'list', 'single'], true)
            ? [1, 1, 1]
            : [(int) $config['cols_desktop'], (int) $config['cols_tablet'], (int) $config['cols_mobile']];
        if ($config['theme'] === 'highlight') {
            // The big first post spans two columns.
            $cols = array_map(static fn (int $n): int => max(2, $n), $cols);
        }
        $vars = sprintf('--ig-cols-d:%d;--ig-cols-t:%d;--ig-cols-m:%d;--ig-gap:%dpx;--ig-radius:%dpx;--ig-accent:%s;', $cols[0], $cols[1], $cols[2], (int) $config['gap_px'], (int) $config['radius'], $config['accent']);
        foreach (self::COLORS as $key => $variable) {
            if ($config[$key] !== '') {
                $vars .= $variable . ':' . $config[$key] . ';';
            }
        }
        $fonts = [
            'system'  => '-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif',
            'serif'   => 'Georgia,"Times New Roman",serif',
            'rounded' => 'ui-rounded,"SF Pro Rounded","Nunito",system-ui,sans-serif',
            'mono'    => 'ui-monospace,Menlo,Consolas,monospace',
            'custom'  => $config['font_custom'] !== '' ? '"' . $config['font_custom'] . '",sans-serif' : '',
        ];
        if (!empty($fonts[$config['font']])) {
            $vars .= 'font-family:' . $fonts[$config['font']] . ';';
        }
        if ($config['font_size'] > 0) {
            $vars .= sprintf('font-size:%dpx;', max(10, (int) $config['font_size']));
        }
        if ($config['height'] > 0) {
            $vars .= sprintf('--ig-height:%dpx;', max(200, (int) $config['height']));
        }
        if ($config['max_width'] > 0) {
            $vars .= sprintf('max-width:%dpx;margin-inline:auto;', (int) $config['max_width']);
        }

        return $vars;
    }

    /** Block above the posts, from the profile of the first source. */
    private function header(array $config, array $profile): string
    {
        $type    = (string) $config['header'];
        $network = (string) ($profile['network'] ?? 'instagram');
        if ($type === 'none') {
            return '';
        }
        if ($type === 'title') {
            $title = $config['header_title'] !== '' ? $config['header_title'] : $this->t('LATEST');

            return '<div class="uxstudio-ig__header uxstudio-ig__header--title"><h3 class="uxstudio-ig__title">' . self::icon($network) . self::e($title) . '</h3></div>';
        }
        if ((string) ($profile['username'] ?? '') === '') {
            return '';
        }

        $html = '<div class="uxstudio-ig__header uxstudio-ig__header--' . $type . '">';
        if ($type === 'centered' && $config['header_title'] !== '') {
            $html .= '<h3 class="uxstudio-ig__title">' . self::e($config['header_title']) . '</h3>';
        }
        if ($type === 'cover') {
            $banner = self::url((string) $profile['banner']);
            $html .= '<span class="uxstudio-ig__cover">' . ($banner !== '' ? '<img src="' . $banner . '" alt="" loading="lazy">' : '') . '</span>';
        }
        $html .= '<span class="uxstudio-ig__ring">' . self::avatar($profile, 'uxstudio-ig__avatar uxstudio-ig__avatar--big') . '</span>';
        $html .= '<span class="uxstudio-ig__who"><strong>' . self::e((string) $profile['username']) . '</strong>';
        if ((string) $profile['name'] !== '') {
            $html .= '<span>' . self::e((string) $profile['name']) . '</span>';
        }
        $html .= '</span>';

        $video  = $network === 'youtube' || $network === 'tiktok';
        $counts = [
            'posts'     => $this->t($video ? 'VIDEOS_COUNT' : 'POSTS_COUNT'),
            'followers' => $this->t($network === 'youtube' ? 'SUBSCRIBERS' : 'FOLLOWERS'),
            'follows'   => $this->t('FOLLOWING'),
            'views'     => $this->t('VIEWS'),
        ];
        $stats = '';
        foreach ($counts as $key => $label) {
            if (($profile[$key] ?? null) !== null) {
                $stats .= '<span><strong>' . self::e($this->short((int) $profile[$key])) . '</strong>' . self::e($label) . '</span>';
            }
        }
        if ($stats !== '') {
            $html .= '<span class="uxstudio-ig__counts">' . $stats . '</span>';
        }
        if ($config['show_follow']) {
            $html .= '<span class="uxstudio-ig__actions">' . $this->followButton($config, $profile, false);
            $url   = self::url((string) ($profile['url'] ?? ''));
            if ($type === 'cover' && $url !== '') {
                $html .= '<button type="button" class="uxstudio-ig__button uxstudio-ig__button--ghost" data-ig-share="' . $url . '">' . self::icon('share') . self::e($this->t('SHARE')) . '</button>';
            }
            $html .= '</span>';
        }

        return $html . '</div>';
    }

    /** One post. $hidden = waiting behind "Load more". */
    private function item(array $config, array $item, bool $mixed, bool $hidden): string
    {
        $style   = (string) $config['post_style'];
        $profile = (array) $item['profile'];
        $network = (string) $profile['network'];
        $caption = trim((string) $item['caption']);
        $title   = trim((string) $item['title']);
        $date    = $this->date($config, (int) $item['time']);
        $link    = self::url((string) $item['permalink']);
        $user    = (string) $profile['username'];
        $image   = self::url((string) $item['image']);
        $viewOn  = $this->t('VIEW_ON', Networks::label($network));

        $html = '<article class="uxstudio-ig__item' . ($network === 'youtube' ? ' uxstudio-ig__item--youtube' : '') . ($image === '' ? ' uxstudio-ig__item--text' : '') . '" data-source="' . self::e((string) $item['source']) . '"' . ($hidden ? ' hidden' : '') . '>';

        if (($style === 'card' || $style === 'post') && ($config['show_user'] || $config['show_date'] || $config['show_icon'])) {
            $html .= '<div class="uxstudio-ig__top">';
            if ($config['show_user'] && $user !== '') {
                $html .= '<span class="uxstudio-ig__ring">' . self::avatar($profile, 'uxstudio-ig__avatar') . '</span>';
            }
            $html .= '<span class="uxstudio-ig__who">';
            if ($config['show_user']) {
                $html .= '<strong>' . self::e($user) . '</strong>';
            }
            if ($config['show_date'] && $date !== '') {
                $html .= '<span>' . self::e($date) . '</span>';
            }
            $html .= '</span>';
            if ($config['show_icon'] && $link !== '') {
                $html .= '<a class="uxstudio-ig__iglink" href="' . $link . '" target="_blank" rel="noopener noreferrer" aria-label="' . self::e($viewOn) . '">' . self::icon($network) . '</a>';
            }
            $html .= '</div>';
        }

        // A post reads like on the network: the text first, the picture under it.
        if ($style === 'post' && $config['show_caption'] && $caption !== '') {
            $html .= '<div class="uxstudio-ig__body uxstudio-ig__body--lead">' . $this->caption($caption, (int) $config['caption_length'], $network) . '</div>';
        }

        $click = (string) $config['click'];
        $embed = self::url((string) $item['embed']);
        $count = fn (string $key): string => $config['popup_stats'] && $item[$key] !== null ? $this->short((int) $item[$key]) : '';
        $data  = ' data-caption="' . self::e($config['popup_caption'] ? $caption : '') . '"'
            . ' data-title="' . self::e($config['popup_caption'] ? $title : '') . '"'
            . ' data-date="' . self::e($config['popup_date'] ? $date : '') . '"'
            . ' data-likes="' . self::e($count('likes')) . '" data-comments="' . self::e($count('comments')) . '"'
            . ' data-user="' . self::e($user) . '" data-avatar="' . self::url((string) $profile['avatar']) . '" data-network="' . self::e($network) . '"'
            . ' data-open="' . self::e($config['show_action'] ? $viewOn : '') . '"'
            . ' data-image="' . $image . '" data-video="' . self::url((string) $item['video']) . '" data-embed="' . $embed . '" data-link="' . $link . '"';

        // A single embedded video plays where it stands.
        $inline = $config['theme'] === 'single' && $embed !== '' && $click === 'popup';

        // A text-only post has no picture to click; the other styles put its text where the picture would be.
        if ($image !== '' || $style !== 'post') {
            if ($click === 'none' || ($link === '' && $click !== 'popup')) {
                $html .= '<span class="uxstudio-ig__media">';
                $close = '</span>';
            } else {
                $target = $click === 'same_tab' ? '' : ' target="_blank" rel="noopener noreferrer"';
                $hook   = $click === 'popup' ? ($inline ? ' data-ig-inline' : ' data-ig-popup') . $data : '';
                $html  .= '<a class="uxstudio-ig__media" href="' . ($link !== '' ? $link : $image) . '"' . $target . $hook . '>';
                $close  = '</a>';
            }

            if ($image !== '') {
                $html .= '<img class="uxstudio-ig__image" src="' . $image . '" loading="lazy" referrerpolicy="no-referrer" alt="' . self::e(mb_substr($title !== '' ? $title : $caption, 0, 120)) . '">';
            } else {
                $html .= '<span class="uxstudio-ig__textcard">' . self::e(self::shorten($caption, 160)) . '</span>';
            }
            $isVideo = $item['type'] === 'VIDEO';
            if ($style === 'badge') {
                $html .= '<span class="uxstudio-ig__badge">' . self::icon($network) . '</span>';
            } elseif ($isVideo) {
                $html .= '<span class="uxstudio-ig__badge' . ($style === 'video' || $config['theme'] === 'single' ? ' uxstudio-ig__badge--center' : '') . '">' . self::icon('play') . '</span>';
            } elseif ($item['type'] === 'CAROUSEL_ALBUM') {
                $html .= '<span class="uxstudio-ig__badge">' . self::icon('album') . '</span>';
            }
            if ($isVideo && !empty($item['duration'])) {
                $seconds = (int) $item['duration'];
                $html   .= '<span class="uxstudio-ig__duration">' . ($seconds >= 3600 ? gmdate('G:i:s', $seconds) : sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60)) . '</span>';
            }
            // With several sources a picture says where it is from.
            if ($mixed && !\in_array($style, ['badge', 'card', 'post'], true)) {
                $html .= '<span class="uxstudio-ig__net">' . self::icon($network) . '</span>';
            }
            if (($style === 'user' || $style === 'handle') && $user !== '') {
                $html .= '<span class="uxstudio-ig__strip">';
                $html .= $style === 'user'
                    ? self::avatar($profile, 'uxstudio-ig__avatar') . '<span class="uxstudio-ig__who"><strong>' . self::e($user) . '</strong>' . ($config['show_date'] && $date !== '' ? '<span>' . self::e($date) . '</span>' : '') . '</span>'
                    : self::icon($network) . '<span>@' . self::e($user) . '</span>';
                $html .= '</span>';
            }
            if (\in_array($style, ['overlay', 'user', 'handle', 'badge'], true)) {
                $stats = $this->stats($config, $item, '');
                $text  = $style === 'overlay' && $config['show_caption'] ? ($title !== '' ? $title : $caption) : '';
                if ($stats !== '' || $text !== '' || ($style === 'overlay' && $config['show_icon'])) {
                    $html .= '<span class="uxstudio-ig__overlay">';
                    if ($stats !== '') {
                        $html .= '<span class="uxstudio-ig__stats">' . $stats . '</span>';
                    } elseif ($text === '') {
                        $html .= self::icon($network);
                    }
                    if ($text !== '') {
                        $html .= '<span class="uxstudio-ig__overlay-text">' . self::e(self::shorten($text, (int) $config['caption_length'])) . '</span>';
                    }
                    $html .= '</span>';
                }
            }
            $html .= $close;
        }

        if ($style === 'video') {
            $body = '';
            if ($config['show_title']) {
                $heading = $title !== '' ? $title : self::shorten($caption, 90);
                if ($heading !== '') {
                    $body .= $link !== ''
                        ? '<a class="uxstudio-ig__heading" href="' . $link . '" target="_blank" rel="noopener noreferrer">' . self::e($heading) . '</a>'
                        : '<span class="uxstudio-ig__heading">' . self::e($heading) . '</span>';
                }
            }
            $meta = [];
            if ($config['show_views'] && $item['views'] !== null) {
                $meta[] = $this->t('N_VIEWS', $this->short((int) $item['views']));
            }
            if ($config['show_date'] && $date !== '') {
                $meta[] = $date;
            }
            if ($meta) {
                $body .= '<span class="uxstudio-ig__date">' . self::e(implode(' · ', $meta)) . '</span>';
            }
            if ($config['show_caption'] && $caption !== '' && $caption !== $title) {
                $body .= $this->caption($caption, (int) $config['caption_length'], $network);
            }
            $stats = $this->stats($config, $item, (string) $item['permalink']);
            if ($stats !== '') {
                $body .= '<div class="uxstudio-ig__stats">' . $stats . '</div>';
            }
            if ($body !== '') {
                $html .= '<div class="uxstudio-ig__body">' . $body . '</div>';
            }
        }

        if ($style === 'card' || $style === 'caption' || $style === 'post') {
            $body  = '';
            $stats = $this->stats($config, $item, (string) $item['permalink']);
            if ($stats !== '') {
                $body .= '<div class="uxstudio-ig__stats">' . $stats . '</div>';
            }
            // A text post already shows its text in the card's picture place.
            if ($style !== 'post' && $config['show_caption'] && $caption !== '' && $image !== '') {
                $body .= $this->caption($caption, (int) $config['caption_length'], $network);
            }
            if ($style === 'caption' && $config['show_date'] && $date !== '') {
                $body .= '<span class="uxstudio-ig__date">' . self::e($date) . '</span>';
            }
            if ($body !== '') {
                $html .= '<div class="uxstudio-ig__body">' . $body . '</div>';
            }
        }

        return $html . '</article>';
    }

    /** Caption with links and, when it is longer than the budget, a "more" button. */
    private function caption(string $caption, int $max, string $network): string
    {
        if ($max === 0 || mb_strlen($caption) <= $max) {
            return '<div class="uxstudio-ig__caption">' . self::rich($caption, $network) . '</div>';
        }

        return '<div class="uxstudio-ig__caption"><span data-ig-short>' . self::rich(rtrim(self::shorten($caption, $max), '…'), $network) . '…</span>'
            . '<span data-ig-full hidden>' . self::rich($caption, $network) . '</span> '
            . '<button type="button" class="uxstudio-ig__textbutton" data-ig-expand>' . self::e($this->t('MORE')) . '</button></div>';
    }

    /** Cut a text without leaving half of a #hashtag or @mention behind. */
    private static function shorten(string $text, int $max): string
    {
        if ($max === 0 || mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max);
        if (preg_match('/[\p{L}0-9_.]/u', mb_substr($text, $max, 1))) {
            $cut = (string) preg_replace('/[#@][\p{L}0-9_.]*$/u', '', $cut);
        }

        return rtrim($cut) . '…';
    }

    /** Escaped text whose #hashtags and @mentions link to their network. */
    private static function rich(string $text, string $network): string
    {
        $parts = preg_split('/((?<![\p{L}0-9_])[#@][\p{L}0-9_]+(?:\.[\p{L}0-9_]+)*)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        $html  = '';
        foreach (\is_array($parts) ? $parts : [$text] as $index => $part) {
            $url = $index % 2 === 1 ? Networks::tokenUrl($network, $part) : '';
            $html .= $url !== '' ? '<a class="uxstudio-ig__tag" href="' . self::e($url) . '" target="_blank" rel="noopener noreferrer">' . self::e($part) . '</a>' : self::e($part);
        }

        return $html;
    }

    /** Publication date as the feed wants it, '' when unknown. */
    private function date(array $config, int $time): string
    {
        if ($time <= 0 || $time >= 4102444800) {
            return '';
        }
        $at = (new \DateTimeImmutable('@' . $time))->setTimezone($this->zone);
        if ($config['date_style'] === 'relative') {
            // Calendar days in the site's time zone, not blocks of 24 hours.
            $today = (new \DateTimeImmutable('now', $this->zone))->setTime(0, 0);
            $days  = (int) round(($today->getTimestamp() - $at->setTime(0, 0)->getTimestamp()) / 86400);
            if ($days >= 0 && $days < 7) {
                return $days === 0 ? $this->t('TODAY') : ($days === 1 ? $this->t('YESTERDAY') : $this->t('DAYS_AGO', $days));
            }
        }

        return $at->format($this->t('DATE_FORMAT'));
    }

    /** Counters; with a permalink the icons are links (like, comment) and a share button. */
    private function stats(array $config, array $item, string $link): string
    {
        $html    = '';
        $network = Networks::label((string) $item['profile']['network']);
        $link    = self::url($link);
        foreach (['likes' => ['show_likes', 'heart', 'LIKE_ON'], 'comments' => ['show_comments', 'comment', 'COMMENT_ON']] as $key => [$option, $icon, $label]) {
            if (!$config[$option]) {
                continue;
            }
            $count = $item[$key] !== null ? self::e($this->short((int) $item[$key])) : '';
            // A network that sends no number gets no icon either, except Instagram which may hide the number only.
            if ($link !== '' && ($count !== '' || $network === 'Instagram')) {
                $html .= '<a class="uxstudio-ig__stat" href="' . $link . '" target="_blank" rel="noopener noreferrer" aria-label="' . self::e($this->t($label, $network)) . '">' . self::icon($icon) . $count . '</a>';
            } elseif ($count !== '') {
                $html .= '<span class="uxstudio-ig__stat">' . self::icon($icon) . $count . '</span>';
            }
        }
        if ($link !== '' && $config['show_share']) {
            $html .= '<button type="button" class="uxstudio-ig__stat uxstudio-ig__textbutton" data-ig-share="' . $link . '" aria-label="' . self::e($this->t('SHARE')) . '">' . self::icon('share') . '</button>';
        }

        return $html;
    }

    private function followButton(array $config, array $profile, bool $named): string
    {
        $url = self::url((string) ($profile['url'] ?? ''));
        if ($url === '') {
            return '';
        }
        $network = (string) $profile['network'];
        $text    = $config['follow_text'] !== '' ? $config['follow_text'] : $this->t($network === 'youtube' ? 'SUBSCRIBE' : ($network === 'facebook' ? 'LIKE_PAGE' : 'FOLLOW_BUTTON'));

        return '<a class="uxstudio-ig__button uxstudio-ig__follow uxstudio-ig__follow--' . self::e($network) . '" target="_blank" rel="noopener noreferrer" href="' . $url . '">'
            . self::icon($network) . self::e($named ? $text . ' · ' . Networks::label($network) : $text) . '</a>';
    }

    /** Profile picture, or the initial when there is none. */
    private static function avatar(array $profile, string $classes): string
    {
        $url = self::url((string) ($profile['avatar'] ?? ''));

        return $url !== ''
            ? '<img class="' . $classes . '" src="' . $url . '" alt="" loading="lazy">'
            : '<span class="' . $classes . '" aria-hidden="true">' . self::e(mb_strtoupper(mb_substr((string) ($profile['username'] ?? ''), 0, 1))) . '</span>';
    }

    /** Escaped address: https, a file of this site, or a generated sample picture of the preview. Anything else is ''. */
    private static function url(string $url): string
    {
        return preg_match('#^(https://[^\s"<>]+|/(?!/)[^\s"<>]*|data:image/svg\+xml;base64,[A-Za-z0-9+/=]+)$#i', $url) ? self::e($url) : '';
    }

    private static function icon(string $name): string
    {
        $paths = [
            'heart'   => '<path d="M19 14c1.5-1.5 3-3.2 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.8 0-3 .5-4.5 2-1.5-1.5-2.7-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4 3 5.5l7 7Z"/>',
            'comment' => '<path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/>',
            'share'   => '<path d="m22 2-7 20-4-9-9-4Z"/><path d="M22 2 11 13"/>',
            'play'    => '<path d="m7 4 13 8-13 8Z"/>',
            'album'   => '<rect x="8" y="8" width="13" height="13" rx="2"/><path d="M4 16a2 2 0 0 1-1-2V5a2 2 0 0 1 2-2h9a2 2 0 0 1 2 1"/>',
            'prev'    => '<path d="m15 18-6-6 6-6"/>',
            'next'    => '<path d="m9 18 6-6-6-6"/>',
        ];

        return '<svg class="uxstudio-ig__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($paths[$name] ?? Networks::iconPath($name)) . '</svg>';
    }

    /** 12 400 -> 12.4K. */
    private function short(int $number): string
    {
        $format = fn (float $n, int $decimals): string => number_format($n, $decimals, $this->t('DECIMAL'), $this->t('THOUSANDS'));
        if ($number >= 1000000) {
            return $format($number / 1000000, 1) . 'M';
        }

        return $number >= 10000 ? $format($number / 1000, 1) . 'K' : $format($number, 0);
    }

    private function t(string $key, mixed ...$args): string
    {
        return ($this->t)($key, ...$args);
    }

    /** Per-feed custom CSS: declarations only, no tags, rule blocks or @import. */
    private static function css(string $css): string
    {
        $css = str_replace(['{', '}', '<', '>', '\\'], '', strip_tags(mb_substr($css, 0, 5000)));

        return trim((string) preg_replace('/@import|expression\s*\(|javascript:|behavior\s*:/i', '', $css));
    }

    /** Per-feed script: stored as typed, only kept from closing its own tag. Who may save it is decided by the module. */
    private static function js(string $js): string
    {
        return trim((string) preg_replace(['/<\/(script)/i', '/<!--/'], ['<\/$1', '<\!--'], mb_substr(mb_scrub($js), 0, 20000)));
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
