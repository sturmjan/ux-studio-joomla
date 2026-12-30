<?php

namespace Ux1\UxStudio\Modules\InstagramFeed;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Language;
use Joomla\CMS\Language\LanguageFactoryInterface;
use Ux1\UxStudio\Core\ModuleContext;

\defined('_JEXEC') or die;

/** A saved feed on the site and in the preview of the editor: cached posts and profiles into FeedRenderer. */
final class FeedFront
{
    private const TEXT_COLORS = ['#4f46e5', '#db2777', '#0891b2', '#16a34a', '#ea580c', '#7c3aed'];

    public function __construct(private ModuleContext $ctx, private Service $service)
    {
    }

    /**
     * @param array<string,mixed> $config normalised
     * @return array{html:string,css:string,js:string}|null null = nothing to show
     */
    public function render(array $config): ?array
    {
        $allowRemote = !$this->ctx->setting('store_images', true);
        $profiles    = $this->service->profiles($allowRemote);
        $wanted      = $config['sources'] !== '' ? explode(',', $config['sources']) : [];
        if ($wanted) {
            $profiles = array_intersect_key($profiles, array_flip($wanted));
        }
        if (!$profiles) {
            return null;
        }
        $items = $this->items($config, $profiles, $allowRemote);

        return $items ? $this->renderer($config)->render($config, $items, $profiles) : null;
    }

    /**
     * Preview of the editor. With nothing cached yet it shows sample posts.
     *
     * @param array<string,mixed> $config normalised
     * @return array{html:string,css:string,js:string,sample:bool}
     */
    public function preview(array $config): array
    {
        $result = $this->render($config);
        if ($result !== null) {
            return $result + ['sample' => false];
        }
        $renderer = $this->renderer($config);
        $network  = 'instagram';
        foreach (explode(',', $config['sources']) as $key) {
            $head = explode('-', $key)[0];
            if (\in_array($head, Networks::ALL, true)) {
                $network = $head;
                break;
            }
        }
        $profile = [
            'network' => $network, 'username' => $this->phrase($config, 'SAMPLE_PROFILE'), 'name' => Networks::label($network),
            'avatar' => self::picture(1, 160, 160), 'banner' => self::picture(3, 1200, 300), 'url' => 'https://www.' . $network . '.com/',
            'posts' => 128, 'followers' => 12400, 'follows' => 87, 'views' => null,
        ];
        $items = [];
        for ($i = 0; $i < min(24, (int) $config['item_limit'] + 4); $i++) {
            $video   = $i % 4 === 1;
            $items[] = [
                'source' => $network, 'profile' => $profile, 'image' => self::picture($i, 600, $config['aspect'] === 'original' && $i % 3 === 0 ? 750 : 600),
                'video' => '', 'embed' => '', 'permalink' => 'https://www.' . $network . '.com/', 'title' => $this->phrase($config, 'SAMPLE_VIDEO') . ' ' . ($i + 1),
                'caption' => $this->phrase($config, 'SAMPLE_CAPTION'), 'type' => $video ? 'VIDEO' : ($i % 5 === 2 ? 'CAROUSEL_ALBUM' : 'IMAGE'),
                'time' => time() - $i * 90000, 'likes' => 240 - $i * 7, 'comments' => 18 - $i % 9, 'views' => 5200 - $i * 130, 'duration' => $video ? 95 : null,
            ];
        }

        return $renderer->render($config, $items, [$network => $profile]) + ['sample' => true];
    }

    /** Adds what render() returned to the page: the shared assets and the per-feed style and script. */
    public function enqueue(array $result): string
    {
        $this->ctx->useStyle('feed.css');
        $this->ctx->useScript('feed.js');
        $document = $this->ctx->app()->getDocument();
        if ($document instanceof \Joomla\CMS\Document\HtmlDocument) {
            $assets = $document->getWebAssetManager();
            $assets->addInlineStyle($result['css']);
            if ($result['js'] !== '') {
                $assets->addInlineScript($result['js']);
            }
        }

        return $result['html'];
    }

    /**
     * @param array<string,mixed>               $config
     * @param array<string,array<string,mixed>> $profiles
     * @return array<int,array<string,mixed>>
     */
    private function items(array $config, array $profiles, bool $allowRemote): array
    {
        $media   = new MediaStore($this->ctx->db());
        $types   = array_values(array_intersect(explode(',', $config['media_types']), Item::TYPES));
        $include = Item::tagList($config['include_hashtags']);
        $exclude = Item::tagList($config['exclude_hashtags']);
        $count   = FeedRenderer::revealsMore($config) ? max((int) $config['item_limit'], FeedRenderer::LOAD_MORE_MAX) : (int) $config['item_limit'];
        // With all three types chosen nothing is filtered out, so text posts of other networks stay too.
        $rows = $media->visible(\count($types) === \count(Item::TYPES) ? [] : ($types ?: ['-']), 200, array_map('strval', array_keys($profiles)), $config['sort']);

        $items = [];
        foreach ($rows as $row) {
            if (($exclude && array_intersect($row['hashtags'], $exclude)) || ($include && !array_intersect($row['hashtags'], $include))) {
                continue;
            }
            $source = $row['source_key'];
            $image  = Renderer::imageUrl($row, $allowRemote);
            // A picture that could not be copied leaves the post out (a visitor's browser must not fetch it from the network).
            if ($image === '' && $row['media_type'] !== 'TEXT') {
                continue;
            }
            if (!isset($profiles[$source])) {
                continue;
            }
            $items[] = [
                'source'    => $source,
                'profile'   => $profiles[$source],
                'image'     => $image,
                // Instagram videos are not copied; they play in the popup only when pictures are not copied either.
                'video'     => $allowRemote && $row['media_type'] === 'VIDEO' && str_starts_with($row['media_url'], 'https://') ? $row['media_url'] : '',
                'embed'     => $row['embed_url'],
                'permalink' => str_starts_with($row['permalink'], 'https://') ? $row['permalink'] : '',
                'title'     => $row['title'],
                'caption'   => $row['caption'],
                'type'      => $row['media_type'],
                'time'      => $row['media_timestamp'] === null ? 0 : (int) strtotime($row['media_timestamp'] . ' UTC'),
                'likes'     => $row['like_count'],
                'comments'  => $row['comments_count'],
                'views'     => $row['view_count'],
                'duration'  => $row['duration'],
            ];
            if (\count($items) >= $count) {
                break;
            }
        }

        return $items;
    }

    /** @param array<string,mixed> $config */
    private function renderer(array $config): FeedRenderer
    {
        $app = $this->ctx->app();
        try {
            $zone = new \DateTimeZone((string) $app->get('offset', 'UTC'));
        } catch (\Throwable $e) {
            $zone = new \DateTimeZone('UTC');
        }

        return new FeedRenderer(fn (string $key, mixed ...$args): string => $this->phrase($config, $key, ...$args), $zone);
    }

    /** A front-end phrase in the language of the feed (or of the page). */
    private function phrase(array $config, string $key, mixed ...$args): string
    {
        static $languages = [];
        $tag = $config['language'] === 'auto' ? '' : str_replace('_', '-', (string) $config['language']);
        if ($tag === '') {
            $language = $this->ctx->app()->getLanguage();
        } else {
            if (!isset($languages[$tag])) {
                /** @var Language $other */
                $other = Factory::getContainer()->get(LanguageFactoryInterface::class)->createLanguage($tag);
                $other->load('uxs_instagram-feed', __DIR__);
                $languages[$tag] = $other;
            }
            $language = $languages[$tag];
        }
        $text = $language->_('UXS_INSTAGRAM_FEED_F_' . $key);

        return $args ? sprintf($text, ...$args) : $text;
    }

    /** Generated sample picture (no file, no request). */
    private static function picture(int $index, int $width, int $height): string
    {
        $color = self::TEXT_COLORS[$index % \count(self::TEXT_COLORS)];
        $svg   = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $width . ' ' . $height . '" width="' . $width . '" height="' . $height . '"><rect width="100%" height="100%" fill="' . $color . '"/>'
            . '<circle cx="' . intdiv($width * 7, 10) . '" cy="' . intdiv($height * 3, 10) . '" r="' . intdiv($height, 6) . '" fill="#ffffff55"/>'
            . '<path d="M0 ' . $height . ' L' . intdiv($width * 4, 10) . ' ' . intdiv($height * 5, 10) . ' L' . intdiv($width * 7, 10) . ' ' . intdiv($height * 8, 10) . ' L' . $width . ' ' . intdiv($height * 6, 10) . ' V' . $height . ' Z" fill="#00000033"/></svg>';

        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }
}
