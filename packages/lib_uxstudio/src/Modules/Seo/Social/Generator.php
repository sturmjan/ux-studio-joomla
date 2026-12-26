<?php

namespace Ux1\UxStudio\Modules\Seo\Social;

use Joomla\CMS\Factory;
use Ux1\UxStudio\Modules\Seo\Config;
use Ux1\UxStudio\Modules\Seo\Images;
use Ux1\UxStudio\Modules\Seo\MetaStore;
use Ux1\UxStudio\Modules\Seo\Page;
use Ux1\UxStudio\Modules\Seo\Resolver;

\defined('_JEXEC') or die;

/**
 * Makes the sharing image of one object. The file name carries a hash of everything it was made from, so a changed
 * picture or title always has a new address. Never runs on a public page view.
 */
final class Generator
{
    public const DIR = 'images/uxstudio-seo/og';

    public function __construct(private Config $config, private MetaStore $store)
    {
    }

    public static function layout(Config $config): string
    {
        $layout = (string) $config->get('og_template', 'off');

        return \in_array($layout, Template::LAYOUTS, true) ? $layout : '';
    }

    private static function title(Page $page): string
    {
        $own = (string) ($page->meta['og']['title'] ?? '');

        // Variables in an own social title are kept out: the picture shows the plain object title then.
        return $own !== '' && !str_contains($own, '%') ? $own : $page->title;
    }

    /** What the picture is made from, compared on public pages without touching any file. */
    public static function key(Config $config, Resolver $resolver, Page $page): string
    {
        $layout = self::layout($config);
        if ($layout === '') {
            return '';
        }
        $parts = [$layout, $resolver->imageSource()['value']];
        if ($layout !== 'crop') {
            array_push($parts, self::title($page), (string) Factory::getApplication()->get('sitename'));
            foreach (['og_bg', 'og_fg', 'og_accent', 'og_overlay', 'og_logo', 'og_font', 'og_show_site'] as $name) {
                $parts[] = (string) $config->get($name);
            }
        }

        return sha1(implode("\n", $parts));
    }

    /**
     * Generates (when something changed) and remembers the image.
     *
     * @return string '' when nothing was made: the original image is shared then
     */
    public function build(Page $page): string
    {
        $layout = self::layout($this->config);
        if ($layout === '' || $page->type === '' || $page->id <= 0) {
            return '';
        }
        $page->imageCache = [];
        $resolver         = new Resolver($this->config, $page);
        $key              = self::key($this->config, $resolver, $page);
        $source           = Images::parse($resolver->imageSource()['value']);
        $photo            = $source ? Images::file($source['path']) : '';
        $logo             = Images::parse((string) $this->config->get('og_logo'));
        $title            = self::title($page);
        $file             = substr(sha1($key . '|' . ($photo !== '' ? md5_file($photo) : '')), 0, 20) . '.jpg';
        $path             = JPATH_ROOT . '/' . self::DIR . '/' . $file;

        if (!is_file($path)) {
            $image = Template::render([
                'layout' => $layout,
                'title'  => $title,
                'site'   => filter_var($this->config->get('og_show_site', true), FILTER_VALIDATE_BOOLEAN) ? (string) Factory::getApplication()->get('sitename') : '',
                'bg'     => (string) $this->config->get('og_bg', '#1f2937'),
                'fg'     => (string) $this->config->get('og_fg', '#ffffff'),
                'accent' => (string) $this->config->get('og_accent', '#2563eb'),
                'overlay' => (int) $this->config->get('og_overlay', 55),
                'logo'   => $logo ? Images::file($logo['path']) : '',
                'photo'  => $photo,
                'font'   => Template::font((string) $this->config->get('og_font')),
            ]);
            if (!$image || (!is_dir(\dirname($path)) && !@mkdir(\dirname($path), 0755, true))) {
                $this->store->saveImage($page->type, $page->id, null);

                return '';
            }
            if (@file_put_contents($path, Template::jpeg($image)) === false) {
                return '';
            }
        }
        $page->imageCache = ['key' => $key, 'file' => $file];
        $this->store->saveImage($page->type, $page->id, $page->imageCache);

        return $file;
    }

    /**
     * Removes generated files nobody uses for 30 days (old shares may still point at them until then).
     *
     * @param string[] $used
     */
    public static function cleanup(array $used): void
    {
        foreach (glob(JPATH_ROOT . '/' . self::DIR . '/*.jpg') ?: [] as $file) {
            if (!\in_array(basename($file), $used, true) && filemtime($file) < time() - 30 * 86400) {
                @unlink($file);
            }
        }
    }
}
