<?php

namespace Ux1\UxStudio\Modules\Tables;

use Joomla\CMS\Language\Text;
use Joomla\Event\Event;
use Ux1\UxStudio\Core\ApiException;
use Ux1\UxStudio\Core\ApiRequest;
use Ux1\UxStudio\Core\BaseModule;
use Ux1\UxStudio\Core\ModuleContext;
use Ux1\UxStudio\Core\Shortcodes;

\defined('_JEXEC') or die;

/**
 * Tables built in a grid editor. Embedding: {uxstable N} in content and the mod_uxstudio_table module.
 */
final class Module extends BaseModule
{
    public function boot(ModuleContext $ctx): void
    {
        if ($ctx->isSite()) {
            $ctx->on('onContentPrepare', [$this, 'shortcode']);
        }
    }

    /** Replaces {uxstable 3} (also {uxstable id=3}) in articles, custom modules and other content. */
    public function shortcode(Event $event): void
    {
        $context = (string) ($event->getArgument('context') ?? $event->getArgument(0) ?? '');
        $item    = $event->getArgument('subject') ?? $event->getArgument(1);
        if ($context === 'com_finder.indexer' || !\is_object($item)) {
            return;
        }
        foreach (['text', 'introtext', 'fulltext'] as $prop) {
            if (!isset($item->$prop) || !\is_string($item->$prop) || stripos($item->$prop, '{uxstable') === false) {
                continue;
            }
            $item->$prop = Shortcodes::replace(
                $item->$prop,
                '(<p>\s*)?\{uxstable\s+(?:id\s*=\s*)?(\d+)\s*\}(\s*</p>)?',
                fn (array $m): string => Shortcodes::block(Renderer::render($this->ctx(), (int) $m[2]), $m[1], $m[3] ?? '')
            );
        }
    }

    public function settingsSchema(): array
    {
        return [
            ['key' => 'default_striped', 'type' => 'toggle', 'label' => 'UXS_TABLES_SET_STRIPED', 'help' => 'UXS_TABLES_SET_STRIPED_HELP', 'default' => true],
            ['key' => 'default_responsive', 'type' => 'select', 'label' => 'UXS_TABLES_SET_RESPONSIVE', 'default' => 'scroll',
             'options' => ['scroll' => 'UXS_TABLES_RESPONSIVE_SCROLL', 'stack' => 'UXS_TABLES_RESPONSIVE_STACK', 'none' => 'UXS_TABLES_RESPONSIVE_NONE']],
        ];
    }

    public function routes(): array
    {
        return [
            'GET list'                  => [$this, 'listTables'],
            'GET config'                => [$this, 'editorConfig'],
            'GET table/{id}'            => [$this, 'getTable'],
            'POST table'                => [$this, 'createTable'],
            'POST table/{id}'           => [$this, 'updateTable'],
            'POST table/{id}/duplicate' => [$this, 'duplicateTable'],
            'POST table/{id}/delete'    => ['handler' => [$this, 'deleteTable'], 'acl' => 'core.admin'],
        ];
    }

    public function migrations(): array
    {
        return [
            1 => [
                'CREATE TABLE IF NOT EXISTS `#__uxstudio_tables` ('
                . '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT, `title` VARCHAR(190) NOT NULL DEFAULT \'\', `description` TEXT NOT NULL, '
                . '`cells` MEDIUMTEXT NOT NULL, `options` TEXT NOT NULL, `num_rows` SMALLINT UNSIGNED NOT NULL DEFAULT 0, `num_cols` SMALLINT UNSIGNED NOT NULL DEFAULT 0, '
                . '`created` DATETIME NOT NULL, `modified` DATETIME NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci',
            ],
        ];
    }

    /* ---- administrator API ---- */

    public function listTables(ApiRequest $r): array
    {
        return ['tables' => $this->tables()->all()];
    }

    public function editorConfig(ApiRequest $r): array
    {
        return ['defaults' => $this->tables()->defaults(), 'max_rows' => Tables::MAX_ROWS, 'max_cols' => Tables::MAX_COLS];
    }

    public function getTable(ApiRequest $r): array
    {
        return ['table' => $this->requireTable((int) $r->param('id'))];
    }

    public function createTable(ApiRequest $r): array
    {
        return ['table' => $this->tables()->save(0, $r->body())];
    }

    public function updateTable(ApiRequest $r): array
    {
        $id = (int) $r->param('id');
        $this->requireTable($id);

        return ['table' => $this->tables()->save($id, $r->body())];
    }

    public function duplicateTable(ApiRequest $r): array
    {
        $table = $this->requireTable((int) $r->param('id'));
        $table['title'] = Text::sprintf('UXS_TABLES_COPY_OF', $table['title']);
        unset($table['modified']);

        return ['table' => $this->tables()->save(0, $table)];
    }

    public function deleteTable(ApiRequest $r): array
    {
        $id = (int) $r->param('id');
        $this->requireTable($id);
        $this->tables()->delete($id);

        return ['deleted' => true];
    }

    private function tables(): Tables
    {
        return new Tables($this->ctx());
    }

    private function requireTable(int $id): array
    {
        $table = $this->tables()->get($id);
        if ($table === null) {
            throw new ApiException(Text::_('UXS_TABLES_ERR_NOT_FOUND'), 404, 'table_not_found');
        }

        return $table;
    }
}
