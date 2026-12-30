<?php

namespace Ux1\UxStudio\Modules\InstagramFeed;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

\defined('_JEXEC') or die;

/** Saved feeds (display definitions) in #__uxstudio_social_feeds. */
final class FeedStore
{
    public const TABLE = '#__uxstudio_social_feeds';
    public const MAX   = 50;

    public function __construct(private DatabaseInterface $db)
    {
    }

    /** @return array<int,array{id:int,name:string,created_at:string,version:string,config:array<string,mixed>}> newest first */
    public function all(): array
    {
        $db = $this->db;

        return array_map([self::class, 'row'], $db->setQuery(
            $db->createQuery()->select('*')->from($db->quoteName(self::TABLE))->order($db->quoteName('id') . ' DESC')
        )->loadAssocList() ?: []);
    }

    /** @return array{id:int,name:string,created_at:string,version:string,config:array<string,mixed>}|null */
    public function get(int $id): ?array
    {
        $db  = $this->db;
        $row = $db->setQuery(
            $db->createQuery()->select('*')->from($db->quoteName(self::TABLE))->where($db->quoteName('id') . ' = :i')->bind(':i', $id, ParameterType::INTEGER)
        )->loadAssoc();

        return \is_array($row) ? self::row($row) : null;
    }

    /** @param array<string,mixed> $config normalised @return int id */
    public function save(?int $id, string $name, array $config): int
    {
        $row = (object) [
            'name'   => $name,
            'config' => (string) json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        ];
        if ($id === null) {
            $row->created_at = Factory::getDate()->toSql();
            $this->db->insertObject(self::TABLE, $row, 'id');

            return (int) $row->id;
        }
        $row->id = $id;
        $this->db->updateObject(self::TABLE, $row, 'id');

        return $id;
    }

    /**
     * Changes a feed only if it is still the version the editor started from.
     *
     * @param callable(array<string,mixed>):array{0:string,1:array<string,mixed>} $change stored feed => [name, config]
     * @return bool false = somebody else saved (or deleted) it meanwhile
     */
    public function update(int $id, string $version, callable $change): bool
    {
        $db = $this->db;
        $db->transactionStart();
        try {
            $row  = $db->setQuery('SELECT * FROM ' . $db->quoteName(self::TABLE) . ' WHERE ' . $db->quoteName('id') . ' = ' . $id . ' FOR UPDATE')->loadAssoc();
            $same = \is_array($row) && hash_equals(self::version($row), $version);
            if ($same) {
                [$name, $config] = $change(self::row($row));
                $this->save($id, $name, $config);
            }
            $db->transactionCommit();

            return $same;
        } catch (\Throwable $e) {
            $db->transactionRollback();
            throw $e;
        }
    }

    public function delete(int $id): void
    {
        $db = $this->db;
        $db->setQuery($db->createQuery()->delete($db->quoteName(self::TABLE))->where($db->quoteName('id') . ' = :i')->bind(':i', $id, ParameterType::INTEGER))->execute();
    }

    /** @param array<string,mixed> $row */
    private static function version(array $row): string
    {
        return substr(sha1($row['name'] . "\0" . $row['config']), 0, 16);
    }

    /** @param array<string,mixed> $row */
    private static function row(array $row): array
    {
        $config = json_decode((string) $row['config'], true);

        return [
            'id'         => (int) $row['id'],
            'name'       => (string) $row['name'],
            'created_at' => (string) $row['created_at'],
            'version'    => self::version($row),
            'config'     => FeedRenderer::normalize(\is_array($config) ? $config : []),
        ];
    }
}
