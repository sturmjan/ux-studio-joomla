<?php

namespace Ux1\UxStudio\Modules\Tables;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Ux1\UxStudio\Core\InlineHtml;
use Ux1\UxStudio\Core\ModuleContext;
use Ux1\UxStudio\Modules\IconLibraries\Icons;

\defined('_JEXEC') or die;

/**
 * A semantic <table>. The script (sorting, search, pagination) is loaded only for tables that use one of them;
 * without it the table is complete and static.
 */
final class Renderer
{
    public static function render(ModuleContext $ctx, int $id): string
    {
        try {
            $table = $id > 0 ? (new Tables($ctx))->get($id) : null;

            return $table === null ? '' : self::markup($ctx, $table);
        } catch (\Throwable $e) {
            // For example the table does not exist yet (update before the first administrator request).
            Log::add('tables: ' . $e->getMessage(), Log::ERROR, 'uxstudio');

            return '';
        }
    }

    private static function markup(ModuleContext $ctx, array $table): string
    {
        $e     = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $o     = $table['options'];
        $rows  = array_values($table['cells']);
        $head  = $o['head'] && \count($rows) > 1 ? array_shift($rows) : [];
        $foot  = $o['foot'] && \count($rows) > 1 ? array_pop($rows) : [];
        $sort  = $o['sort'] && $head;
        $js    = $sort || $o['search'] || $o['paginate'];
        $stack = $o['responsive'] === 'stack';
        $labels = array_map(static fn ($cell): string => trim((string) preg_replace('#\{uxsicon\b[^{}]*\}#i', '', InlineHtml::plain((string) $cell))), $head);
        // Icon shortcodes are resolved here: the content event of the icons may already have run.
        $cell_html = static fn (string $cell): string => Icons::replace(InlineHtml::sanitize($cell));

        // Cells were sanitised when saved; once more on output, the row may come from a restored or edited database.
        $cells = static function (array $row, bool $withLabels) use ($labels, $e, $cell_html): string {
            $html = '';
            foreach (array_values($row) as $i => $cell) {
                $label = $withLabels && ($labels[$i] ?? '') !== '' ? ' data-label="' . $e($labels[$i]) . '"' : '';
                $html .= '<td' . $label . '>' . $cell_html((string) $cell) . '</td>';
            }

            return $html;
        };

        $classes = 'uxs-tbl' . ($o['striped'] ? ' uxs-tbl--striped' : '') . ($o['hover'] ? ' uxs-tbl--hover' : '') . ($o['extra_class'] !== '' ? ' ' . $o['extra_class'] : '');
        $html    = '<div class="uxs-tbl-root uxs-tbl-root--' . $e($o['responsive']) . '"';
        if ($js) {
            $client = [
                'sort' => $sort, 'search' => $o['search'], 'paginate' => $o['paginate'], 'pageSize' => $o['page_size'],
                'i18n' => [],
            ];
            foreach (['search', 'first', 'prev', 'next', 'last', 'page', 'empty'] as $key) {
                $client['i18n'][$key] = Text::_('UXS_TABLES_FE_' . strtoupper($key));
            }
            $json  = str_replace('@', '\u0040', (string) json_encode($client, JSON_UNESCAPED_UNICODE));
            $html .= ' data-uxs-table="' . $e($json) . '"';
        }
        $html .= '><div class="uxs-tbl-scroll"';
        if ($o['responsive'] === 'scroll') {
            $html .= ' role="region" tabindex="0" aria-label="' . $e($o['caption'] !== '' ? $o['caption'] : $table['title']) . '"';
        }
        $html .= '><table class="' . $e($classes) . '">';
        if ($o['caption'] !== '') {
            $html .= '<caption class="uxs-tbl__caption' . ($o['caption_position'] === 'below' ? ' uxs-tbl__caption--below' : '') . '">' . $e($o['caption']) . '</caption>';
        }
        if ($head) {
            $html .= '<thead><tr>';
            foreach ($head as $cell) {
                $html .= '<th scope="col">' . $cell_html((string) $cell) . '</th>';
            }
            $html .= '</tr></thead>';
        }
        $html .= '<tbody>';
        foreach ($rows as $row) {
            $html .= '<tr>' . $cells((array) $row, $stack) . '</tr>';
        }
        $html .= '</tbody>';
        if ($foot) {
            $html .= '<tfoot><tr>' . $cells((array) $foot, $stack) . '</tr></tfoot>';
        }
        $html .= '</table></div></div>';

        $ctx->useStyle('tables.css');
        if ($js) {
            $ctx->useScript('tables.js');
        }

        return $html;
    }
}
