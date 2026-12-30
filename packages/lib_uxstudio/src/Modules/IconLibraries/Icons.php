<?php

namespace Ux1\UxStudio\Modules\IconLibraries;

use Joomla\CMS\Log\Log;
use Ux1\UxStudio\Core\Kernel;
use Ux1\UxStudio\Core\ModuleContext;
use Ux1\UxStudio\Core\Shortcodes;

\defined('_JEXEC') or die;

/**
 * Inline SVG output of a stored icon. Template helper:
 *   echo \Ux1\UxStudio\Modules\IconLibraries\Icons::render('lucide:house', ['size' => '24', 'label' => 'Home']);
 * It returns '' (never an error) when the module is off or the site does not have the icon.
 */
final class Icons
{
    private static ?IconStore $store = null;

    /** @param array<string,mixed> $args size (number or CSS length), color (#hex), label (empty = decoration), class */
    public static function render(string $ref, array $args = []): string
    {
        try {
            $kernel = Kernel::instance();
            if (!$kernel->registry()->isEnabled('icon-libraries') || Catalog::parse($ref)[0] === '') {
                return '';
            }
            self::$store ??= new IconStore($kernel->db());
            $icon = self::$store->get($ref);
            if ($icon === null) {
                return '';
            }
            (new ModuleContext('icon-libraries', $kernel->app(), $kernel))->useStyle('icons.css');

            return self::markup($icon, $args);
        } catch (\Throwable $e) {
            Log::add('icons: ' . $e->getMessage(), Log::ERROR, 'uxstudio');

            return '';
        }
    }

    /** {uxsicon lucide:house size=24 color=#000000 label="Home" class=x} in HTML; unchanged while the module is off. */
    public static function replace(string $html): string
    {
        if (stripos($html, '{uxsicon') === false || !Kernel::instance()->registry()->isEnabled('icon-libraries')) {
            return $html;
        }

        return Shortcodes::replace(
            $html,
            '\{uxsicon\s+([a-z\-]+:[a-z0-9_\-]+)([^{}]{0,500})\}',
            static fn (array $m): string => self::render(strtolower($m[1]), self::attributes($m[2]))
        );
    }

    /**
     * Downloads the icons named in saved content that the site does not have yet. Only for users who may add media.
     * Never throws: saving the content must not fail because of an icon.
     */
    public static function fetch(ModuleContext $ctx, string $text): void
    {
        try {
            $user = $ctx->app()->getIdentity();
            if (stripos($text, '{uxsicon') === false || !preg_match_all('#\{uxsicon\s+([a-z\-]+:[a-z0-9_\-]+)#i', $text, $m)
                || !$user || !$user->authorise('core.create', 'com_media') || !$ctx->kernel()->registry()->isEnabled('icon-libraries')) {
                return;
            }
            $store = new IconStore($ctx->db());
            // The limit applies to what is missing, so every save gets further.
            foreach (\array_slice(array_diff(array_unique(array_map('strtolower', $m[1])), $store->refs()), 0, 20) as $ref) {
                if (Catalog::has($ref)) {
                    $store->add($ref);
                }
            }
        } catch (\Throwable $e) {
            Log::add('icons: ' . $e->getMessage(), Log::WARNING, 'uxstudio');
        }
    }

    /** @return array<string,string> */
    private static function attributes(string $source): array
    {
        $out = [];
        preg_match_all('#(size|color|label|class)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\']+))#i', html_entity_decode($source, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $found, PREG_SET_ORDER);
        foreach ($found as $m) {
            $out[strtolower($m[1])] = ($m[2] ?? '') !== '' ? $m[2] : (($m[3] ?? '') !== '' ? $m[3] : ($m[4] ?? ''));
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $icon stored form
     * @param array<string,mixed> $args
     */
    public static function markup(array $icon, array $args = []): string
    {
        $e     = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $attrs = '';
        foreach ((array) ($icon['a'] ?? []) as $name => $value) {
            $attrs .= ' ' . preg_replace('/[^a-z\-]/', '', (string) $name) . '="' . $e((string) $value) . '"';
        }
        // Sanitised again: the row may come from a restored or edited database.
        $svg = \Ux1\UxStudio\Core\SvgSanitizer::sanitize('<svg viewBox="' . $e((string) $icon['vb']) . '"' . $attrs . '>' . $icon['i'] . '</svg>');
        if ($svg === '') {
            return '';
        }
        $size  = (string) ($args['size'] ?? '');
        $size  = preg_match('/^\d{1,4}(\.\d{1,3})?(px|em|rem|%)?$/D', $size) ? $size : '1em';
        $class = 'uxs-icon';
        foreach (preg_grep('/^[A-Za-z0-9_\-]+$/', preg_split('/\s+/', (string) ($args['class'] ?? '')) ?: []) ?: [] as $extra) {
            $class .= ' ' . $extra;
        }
        // Presentation attributes instead of a style attribute, which a strict Content Security Policy would refuse.
        $color = (string) ($args['color'] ?? '');
        $color = preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/D', $color) ? ' color="' . $color . '"' : '';
        $label = trim((string) ($args['label'] ?? ''));
        $a11y  = $label === '' ? 'aria-hidden="true"' : 'role="img" aria-label="' . $e(mb_substr($label, 0, 200)) . '"';

        return '<svg class="' . $e($class) . '" width="' . $size . '" height="' . $size . '"' . $color . ' focusable="false" ' . $a11y . substr($svg, 4);
    }
}
