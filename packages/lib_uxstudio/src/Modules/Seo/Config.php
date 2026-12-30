<?php

namespace Ux1\UxStudio\Modules\Seo;

use Joomla\CMS\Language\Text;

\defined('_JEXEC') or die;

/**
 * Saved settings of the module (read once per request by the core), plus the template defaults.
 */
final class Config
{
    public const KINDS = ['home', 'article', 'category', 'page', 'search'];

    /** @param array<string,mixed> $values */
    public function __construct(private array $values)
    {
    }

    public function get(string $key, mixed $default = ''): mixed
    {
        return $this->values[$key] ?? $default;
    }

    public function on(string $key, bool $default = false): bool
    {
        return filter_var($this->values[$key] ?? $default, FILTER_VALIDATE_BOOLEAN);
    }

    /** Has the site owner allowed the author of content to be published? Off unless switched on. */
    public function authorPublic(): bool
    {
        return $this->on('show_author');
    }

    /** Is there any background work for a changed object: network refresh, IndexNow or a sharing image. */
    public function queueWanted(): bool
    {
        return $this->on('output_enabled') && ($this->on('refresh_enabled', true) || $this->on('indexnow_enabled') || $this->get('og_template', 'off') !== 'off');
    }

    public function separator(): string
    {
        return (string) ($this->values['separator'] ?? '-') ?: '-';
    }

    public static function defaultTemplate(string $kind, string $field): string
    {
        $suffix = ' %page% %sep% %sitename%';
        $map    = [
            'home'     => ['%sitename% %page% %sep% %sitedesc%', '%sitedesc%'],
            'article'  => ['%title%' . $suffix, '%excerpt%'],
            'category' => ['%term%' . $suffix, '%term_description%'],
            'page'     => ['%title%' . $suffix, ''],
            'search'   => ['', ''],
        ];
        $pair  = $map[$kind] ?? $map['page'];
        $value = $pair[$field === 'title' ? 0 : 1];
        if ($kind === 'search' && $field === 'title') {
            // The variable is put in after translating, sprintf would read its % signs.
            $value = str_replace('{query}', '%search_query%', Text::_('UXS_SEO_SEARCH_TITLE')) . $suffix;
        }

        return $value;
    }

    /** @param string $field title|desc */
    public function template(string $kind, string $field): string
    {
        $saved = trim((string) ($this->values[$field . '_' . $kind] ?? ''));

        return $saved !== '' ? $saved : self::defaultTemplate($kind, $field === 'title' ? 'title' : 'description');
    }
}
