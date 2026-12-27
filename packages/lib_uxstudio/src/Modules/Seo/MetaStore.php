<?php

namespace Ux1\UxStudio\Modules\Seo;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

\defined('_JEXEC') or die;

/**
 * One row per object in #__uxstudio_seo_meta. Only what Joomla has no field for is stored here: the page title, meta
 * description and robots of articles, categories and menu items stay in Joomla's own fields.
 */
final class MetaStore
{
    public const TYPES = ['article', 'category', 'menu'];

    public const TABLE = '#__uxstudio_seo_meta';

    public function __construct(private DatabaseInterface $db)
    {
    }

    /** @return array<string,mixed> */
    public static function decode(mixed $json): array
    {
        $data = \is_string($json) && $json !== '' ? json_decode($json, true) : null;

        return \is_array($data) ? $data : [];
    }

    /** @return array<string,mixed> */
    public function get(string $type, int $id): array
    {
        return self::decode($this->column('data', $type, $id));
    }

    /**
     * Data and cached sharing image with one query.
     *
     * @return array{0:array<string,mixed>,1:array<string,mixed>}
     */
    public function row(string $type, int $id): array
    {
        $db = $this->db;
        $q  = $db->createQuery()->select($db->quoteName(['data', 'image_cache']))->from($db->quoteName(self::TABLE))
            ->where($db->quoteName('object_type') . ' = :t')->where($db->quoteName('object_id') . ' = :i')
            ->bind(':t', $type)->bind(':i', $id, ParameterType::INTEGER);
        $row = $db->setQuery($q)->loadRow() ?: [null, null];

        return [self::decode($row[0]), self::decode($row[1])];
    }

    private function column(string $column, string $type, int $id): mixed
    {
        $db = $this->db;
        $q  = $db->createQuery()->select($db->quoteName($column))->from($db->quoteName(self::TABLE))
            ->where($db->quoteName('object_type') . ' = :t')->where($db->quoteName('object_id') . ' = :i')
            ->bind(':t', $type)->bind(':i', $id, ParameterType::INTEGER);

        return $db->setQuery($q)->loadResult();
    }

    /** Saves the row (already sanitised); an empty one without a cached image is removed. */
    public function save(string $type, int $id, array $data): void
    {
        $this->write('data', $type, $id, $data ? $this->json($data) : null);
    }

    public function saveImage(string $type, int $id, ?array $image): void
    {
        $this->write('image_cache', $type, $id, $image ? $this->json($image) : null);
    }

    private function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function write(string $column, string $type, int $id, ?string $value): void
    {
        if ($id <= 0 || !\in_array($type, self::TYPES, true)) {
            return;
        }
        $db    = $this->db;
        $name  = $db->quoteName($column);
        $now   = Factory::getDate()->toSql();
        $query = $db->createQuery()->setQuery(
            'INSERT INTO ' . $db->quoteName(self::TABLE) . ' (`object_type`, `object_id`, ' . $name . ', `updated_at`) VALUES (:t, :i, :v, :u) '
            . 'ON DUPLICATE KEY UPDATE ' . $name . ' = VALUES(' . $name . '), `updated_at` = VALUES(`updated_at`)'
        )->bind(':t', $type)->bind(':i', $id, ParameterType::INTEGER)
            ->bind(':v', $value, $value === null ? ParameterType::NULL : ParameterType::STRING)->bind(':u', $now);
        $db->setQuery($query)->execute();
    }

    public function delete(string $type, int $id): void
    {
        $db = $this->db;
        $db->setQuery(
            $db->createQuery()->delete($db->quoteName(self::TABLE))
                ->where($db->quoteName('object_type') . ' = :t')->where($db->quoteName('object_id') . ' = :i')
                ->bind(':t', $type)->bind(':i', $id, ParameterType::INTEGER)
        )->execute();
    }
}
