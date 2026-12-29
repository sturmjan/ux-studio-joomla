<?php

namespace Ux1\UxStudio\Modules\Seo;

use Joomla\CMS\Factory;
use Joomla\CMS\Uri\Uri;

\defined('_JEXEC') or die;

/**
 * Final title, description, robots, canonical, og and x of one page: object values first (Joomla's native fields, then
 * the stored row), then the template of its kind. Head output, bulk editor and the sharing image all use it.
 */
final class Resolver
{
    /** @var array<string,mixed> */
    private array $cache = [];

    public function __construct(private Config $config, private Page $page)
    {
    }

    private function vars(): Variables
    {
        return $this->cache['vars'] ??= new Variables($this->config);
    }

    /** Title written for the object itself: Joomla's page title, else ours (categories). */
    private function ownTitle(): string
    {
        return $this->page->nativeTitle !== '' ? $this->page->nativeTitle : (string) ($this->page->meta['title'] ?? '');
    }

    private function ownDescription(): string
    {
        return $this->page->nativeDescription;
    }

    /** object | template */
    public function source(string $field): string
    {
        return ($field === 'description' ? $this->ownDescription() : $this->ownTitle()) !== '' ? 'object' : 'template';
    }

    public function title(): string
    {
        if (isset($this->cache['title'])) {
            return $this->cache['title'];
        }
        $p = $this->page;
        if ($p->kind === 'other') {
            return $this->cache['title'] = '';
        }
        $vars  = $this->vars();
        $own   = $this->ownTitle();
        $title = $own !== '' ? $vars->replace($own, $p) : '';
        if ($title !== '' && $p->number > 1 && stripos($own, '%page') === false) {
            $title = trim($title . ' ' . $vars->replace('%page%', $p));
        }
        if ($title === '') {
            $title = $vars->replace($this->config->template($p->kind, 'title'), $p);
        }
        if ($title === '') {
            $title = $vars->replace(Config::defaultTemplate($p->kind, 'title'), $p);
        }
        if ($this->config->on('capitalize')) {
            $title = (string) preg_replace_callback('/(^|\s)(\p{Ll})/u', static fn (array $m): string => $m[1] . mb_strtoupper($m[2]), $title);
        }

        return $this->cache['title'] = $title;
    }

    public function description(): string
    {
        if (!isset($this->cache['description'])) {
            $p   = $this->page;
            $own = $this->ownDescription();
            $this->cache['description'] = $p->kind === 'other' ? '' : $this->vars()->replace($own !== '' ? $own : $this->config->template($p->kind, 'desc'), $p);
        }

        return $this->cache['description'];
    }

    /** @return array{index:bool,follow:bool,noarchive:bool,noimageindex:bool,nosnippet:bool,max_snippet:int,max_video_preview:int,max_image_preview:string} */
    public function robots(): array
    {
        $p      = $this->page;
        $robots = [
            'index' => true, 'follow' => true, 'noarchive' => false, 'noimageindex' => false, 'nosnippet' => false,
            'max_snippet' => -1, 'max_video_preview' => -1, 'max_image_preview' => 'large',
        ];
        if (
            ($p->kind === 'search' && $this->config->on('noindex_search', true))
            || ($p->number > 1 && $this->config->on('noindex_paged'))
            || ($p->empty && $this->config->on('noindex_empty_categories', true))
        ) {
            $robots['index'] = false;
        }
        // The object's own choice beats the automatic rules.
        $robots = array_merge($robots, Clean::robots($p->meta['robots'] ?? []), $p->nativeRobots);
        if (str_contains((string) Factory::getApplication()->get('robots'), 'noindex')) {
            $robots['index'] = false;
        }

        return $robots;
    }

    public function robotsString(): string
    {
        $r   = $this->robots();
        $out = [$r['index'] ? 'index' : 'noindex', $r['follow'] ? 'follow' : 'nofollow'];
        foreach (['noarchive', 'noimageindex', 'nosnippet'] as $flag) {
            if ($r[$flag]) {
                $out[] = $flag;
            }
        }
        if ($r['index']) {
            if (!$r['nosnippet']) {
                $out[] = 'max-snippet:' . $r['max_snippet'];
            }
            $out[] = 'max-image-preview:' . $r['max_image_preview'];
            $out[] = 'max-video-preview:' . $r['max_video_preview'];
        }

        return implode(', ', $out);
    }

    public function permalink(): string
    {
        $url = (new Urls())->absolute($this->page);
        if ($url !== '' && $this->page->start > 0) {
            $url .= (str_contains($url, '?') ? '&' : '?') . 'start=' . $this->page->start;
        }

        return $url;
    }

    public function canonical(): string
    {
        $own = Clean::url($this->page->meta['canonical'] ?? '');

        return $own !== '' && $this->page->number < 2 ? $own : $this->permalink();
    }

    /**
     * Image for sharing without the generated copy: own image of the page, image of the object, default image of the
     * site, first image of the content.
     *
     * @return array{value:string,source:string}
     */
    public function imageSource(): array
    {
        $p = $this->page;
        foreach ([
            'custom'  => (string) ($p->meta['og']['image_url'] ?? ''),
            'object'  => $p->image,
            'default' => (string) $this->config->get('default_image'),
            'content' => Images::first($p->content),
        ] as $source => $value) {
            if ($value !== '' && Images::parse($value)) {
                return ['value' => $value, 'source' => $source];
            }
        }

        return ['value' => '', 'source' => 'none'];
    }

    /** @return array{url:string,width:int,height:int,alt:string}|null */
    public function image(): ?array
    {
        if (\array_key_exists('image', $this->cache)) {
            return $this->cache['image'];
        }
        $source = $this->imageSource();
        $alt    = $source['source'] === 'object' ? $this->page->imageAlt : '';
        $cached = $this->page->imageCache;
        // The generated copy is used only while what it was made from is unchanged (no file is touched here).
        if (!empty($cached['file']) && ($cached['key'] ?? '') === Social\Generator::key($this->config, $this, $this->page)) {
            return $this->cache['image'] = [
                'url'    => Uri::root() . Social\Generator::DIR . '/' . basename((string) $cached['file']),
                'width'  => 1200,
                'height' => 630,
                'alt'    => $alt,
            ];
        }
        $image = $source['value'] !== '' ? Images::parse($source['value']) : null;

        return $this->cache['image'] = $image ? ['url' => $image['url'], 'width' => $image['width'], 'height' => $image['height'], 'alt' => $alt] : null;
    }

    /** @return array<string,mixed> */
    public function og(): array
    {
        $own  = (array) ($this->page->meta['og'] ?? []);
        $pick = fn (string $key, string $fallback): string => ($own[$key] ?? '') !== '' && ($v = $this->vars()->replace((string) $own[$key], $this->page)) !== '' ? $v : $fallback;

        return [
            'type'        => $this->page->kind === 'article' ? 'article' : 'website',
            'locale'      => str_replace('-', '_', (string) Factory::getApplication()->getLanguage()->getTag()),
            'title'       => $pick('title', $this->title()),
            'description' => $pick('description', $this->description()),
            'url'         => $this->canonical(),
            'site_name'   => (string) Factory::getApplication()->get('sitename'),
            'image'       => $this->image(),
        ];
    }

    /** @return array<string,mixed> */
    public function x(): array
    {
        $og  = $this->og();
        $own = (array) ($this->page->meta['x'] ?? []);
        $x   = [
            'card'        => (string) ($own['card'] ?? '') ?: (string) $this->config->get('twitter_card', 'summary_large_image'),
            'title'       => $og['title'],
            'description' => $og['description'],
            'image'       => $og['image'],
            'site'        => trim((string) $this->config->get('twitter_site')),
        ];
        if (($own['use_og'] ?? true) === false) {
            foreach (['title', 'description'] as $key) {
                if (($own[$key] ?? '') !== '') {
                    $x[$key] = $this->vars()->replace((string) $own[$key], $this->page);
                }
            }
            $image = Images::parse((string) ($own['image_url'] ?? ''));
            if ($image) {
                $x['image'] = ['url' => $image['url'], 'width' => $image['width'], 'height' => $image['height'], 'alt' => ''];
            }
        }
        if ($x['site'] !== '') {
            $x['site'] = '@' . ltrim((string) preg_replace('#^.*/#', '', rtrim($x['site'], '/')), '@');
        }

        return $x;
    }
}
