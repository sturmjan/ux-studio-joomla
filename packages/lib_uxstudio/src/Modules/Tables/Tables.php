<?php

namespace Ux1\UxStudio\Modules\Tables;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\Database\ParameterType;
use Ux1\UxStudio\Core\ApiException;
use Ux1\UxStudio\Core\InlineHtml;
use Ux1\UxStudio\Core\ModuleContext;
use Ux1\UxStudio\Core\Version;
use Ux1\UxStudio\Modules\IconLibraries\Icons;

\defined('_JEXEC') or die;

/**
 * Stored tables (#__uxstudio_tables): the cells are a JSON 2D array of strings limited to a few inline tags, the
 * display options one JSON object. The size is capped and too much is refused, never cut off silently.
 */
final class Tables
{
    public const MAX_ROWS = 500;
    public const MAX_COLS = 50;

    private const MAX_CELL = 20000;

    /** Upper limit of the stored grid (bytes of JSON). */
    private const MAX_BYTES = 4194304;

    private const RESPONSIVE = ['scroll', 'stack', 'none'];

    public function __construct(private ModuleContext $ctx)
    {
    }

    /** @return array<string,mixed> */
    public function defaults(): array
    {
        $responsive = (string) $this->ctx->setting('default_responsive', 'scroll');

        return [
            'head'             => true,
            'foot'             => false,
            'striped'          => (bool) $this->ctx->setting('default_striped', true),
            'hover'            => true,
            'responsive'       => \in_array($responsive, self::RESPONSIVE, true) ? $responsive : 'scroll',
            'sort'             => false,
            'search'           => false,
            'paginate'         => false,
            'page_size'        => 10,
            'caption'          => '',
            'caption_position' => 'above',
            'extra_class'      => '',
        ];
    }

    /** @return array<string,mixed> */
    public function sanitizeOptions(mixed $input): array
    {
        $input   = \is_array($input) ? $input : [];
        $options = $this->defaults();
        foreach (['head', 'foot', 'striped', 'hover', 'sort', 'search', 'paginate'] as $flag) {
            if (\array_key_exists($flag, $input)) {
                $options[$flag] = !empty($input[$flag]);
            }
        }
        if (\in_array($input['responsive'] ?? null, self::RESPONSIVE, true)) {
            $options['responsive'] = $input['responsive'];
        }
        if (isset($input['page_size'])) {
            $options['page_size'] = min(200, max(1, (int) $input['page_size']));
        }
        if (\is_scalar($input['caption'] ?? null)) {
            $options['caption'] = mb_substr(InlineHtml::plain((string) $input['caption']), 0, 300);
        }
        if (isset($input['caption_position'])) {
            $options['caption_position'] = $input['caption_position'] === 'below' ? 'below' : 'above';
        }
        if (\is_scalar($input['extra_class'] ?? null)) {
            $options['extra_class'] = implode(' ', preg_grep('/^[A-Za-z0-9_\-]+$/', preg_split('/\s+/', mb_substr((string) $input['extra_class'], 0, 200)) ?: []) ?: []);
        }

        return $options;
    }

    /** @return array<int,array<int,string>> rectangular grid with at least one cell */
    public function sanitizeCells(mixed $input): array
    {
        $rows  = \is_array($input) ? array_values($input) : [];
        $cols  = 0;
        foreach ($rows as $i => $row) {
            $rows[$i] = \is_array($row) ? array_values($row) : [$row];
            $cols     = max($cols, \count($rows[$i]));
        }
        if (\count($rows) > self::MAX_ROWS || $cols > self::MAX_COLS) {
            $this->tooLarge();
        }
        if (!$rows || !$cols) {
            return [['']];
        }
        $bytes = 0;
        foreach ($rows as $i => $row) {
            foreach ($row as $c => $cell) {
                $cell   = \is_scalar($cell) ? (string) $cell : '';
                $bytes += \strlen($cell);
                if ($bytes > self::MAX_BYTES) {
                    $this->tooLarge();
                }
                if (mb_strlen($cell) > self::MAX_CELL) {
                    throw new ApiException(Text::sprintf('UXS_TABLES_ERR_CELL', self::MAX_CELL), 422, 'cell_too_long');
                }
                $rows[$i][$c] = InlineHtml::sanitize($cell);
            }
            $rows[$i] = array_pad($rows[$i], $cols, '');
        }

        return $rows;
    }

    /** All tables, newest first, without the cells. */
    public function all(): array
    {
        $db   = $this->ctx->db();
        $rows = $db->setQuery(
            $db->createQuery()->select($db->quoteName(['id', 'title', 'description', 'options', 'num_rows', 'num_cols', 'modified']))
                ->from($db->quoteName('#__uxstudio_tables'))->order($db->quoteName('id') . ' DESC')
        )->loadAssocList() ?: [];

        return array_map([$this, 'row'], $rows);
    }

    /** @return array<string,mixed>|null */
    public function get(int $id): ?array
    {
        $db  = $this->ctx->db();
        $row = $db->setQuery(
            $db->createQuery()->select('*')->from($db->quoteName('#__uxstudio_tables'))->where($db->quoteName('id') . ' = :id')->bind(':id', $id, ParameterType::INTEGER)
        )->loadAssoc();
        if (!$row) {
            return null;
        }
        $cells = json_decode((string) $row['cells'], true);

        return $this->row($row) + ['cells' => \is_array($cells) && $cells ? $cells : [['']]];
    }

    /**
     * Creates (id 0) or updates a table from editor input.
     *
     * @param array<string,mixed> $input {title, description, cells, options, modified} - modified: the version the
     *        editor started from; a missing title, description or options keeps the stored value
     * @return array<string,mixed>
     */
    public function save(int $id, array $input): array
    {
        // A request without its data (empty or cut body) must never empty a table.
        if (!\is_array($input['cells'] ?? null) || !$input['cells']) {
            throw new ApiException(Text::_('UXS_TABLES_ERR_NO_DATA'), 422, 'no_data');
        }
        $db    = $this->ctx->db();
        if ($id > 0) {
            $input += array_intersect_key((array) $this->get($id), ['title' => 1, 'description' => 1, 'options' => 1]);
        }
        $cells = $this->sanitizeCells($input['cells']);
        $json  = (string) json_encode($cells, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (\strlen($json) > self::MAX_BYTES) {
            $this->tooLarge();
        }
        $title = mb_substr(\is_scalar($input['title'] ?? null) ? InlineHtml::plain((string) $input['title']) : '', 0, 190);
        $data  = [
            'title'       => $title !== '' ? $title : Text::_('UXS_TABLES_UNTITLED'),
            'description' => trim(strip_tags(mb_substr(\is_scalar($input['description'] ?? null) ? (string) $input['description'] : '', 0, 2000))),
            'cells'       => $json,
            'options'     => (string) json_encode($this->sanitizeOptions($input['options'] ?? []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'num_rows'    => \count($cells),
            'num_cols'    => \count($cells[0]),
            'modified'    => Factory::getDate()->toSql(),
        ];
        $loaded = \is_string($input['modified'] ?? null) ? $input['modified'] : '';
        if ($id === 0) {
            $data['created'] = $data['modified'];
        } else {
            $data['modified'] = Version::next($loaded, $data['modified']);
        }

        $query = $db->createQuery();
        $names = [];
        foreach (array_keys($data) as $column) {
            $names[$column] = ':' . $column;
            $query->bind(':' . $column, $data[$column], \is_int($data[$column]) ? ParameterType::INTEGER : ParameterType::STRING);
        }
        if ($id > 0) {
            $query->update($db->quoteName('#__uxstudio_tables'))->where($db->quoteName('id') . ' = :id')->bind(':id', $id, ParameterType::INTEGER)
                ->where($db->quoteName('modified') . ' = :loaded')->bind(':loaded', $loaded);
            foreach ($names as $column => $placeholder) {
                $query->set($db->quoteName($column) . ' = ' . $placeholder);
            }
            $db->setQuery($query)->execute();
            if ($db->getAffectedRows() === 0) {
                throw new ApiException(Text::_('UXS_TABLES_ERR_CONFLICT'), 409, 'conflict');
            }
        } else {
            $query->insert($db->quoteName('#__uxstudio_tables'))->columns($db->quoteName(array_keys($names)))->values(implode(', ', $names));
            $db->setQuery($query)->execute();
            $id = (int) $db->insertid();
        }

        // Icons written into cells are fetched now, as when an article is saved.
        Icons::fetch($this->ctx, $json);

        return (array) $this->get($id);
    }

    public function delete(int $id): void
    {
        $db = $this->ctx->db();
        $db->setQuery(
            $db->createQuery()->delete($db->quoteName('#__uxstudio_tables'))->where($db->quoteName('id') . ' = :id')->bind(':id', $id, ParameterType::INTEGER)
        )->execute();
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function row(array $row): array
    {
        return [
            'id'          => (int) $row['id'],
            'title'       => (string) $row['title'],
            'description' => (string) $row['description'],
            'options'     => $this->sanitizeOptions(json_decode((string) $row['options'], true)),
            'rows'        => (int) $row['num_rows'],
            'cols'        => (int) $row['num_cols'],
            'modified'    => (string) $row['modified'],
            'shortcode'   => '{uxstable ' . (int) $row['id'] . '}',
        ];
    }

    private function tooLarge(): never
    {
        throw new ApiException(Text::sprintf('UXS_TABLES_ERR_TOO_LARGE', self::MAX_ROWS, self::MAX_COLS), 422, 'table_too_large');
    }
}
