<?php

namespace Ux1\UxStudio\Modules\InstagramFeed;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

\defined('_JEXEC') or die;

/**
 * Database cache of the posts (#__uxstudio_instagram_media) and small key/value state (#__uxstudio_instagram_meta).
 * Dates are UTC. Every value goes through bind() or quote().
 */
final class MediaStore
{
    public const MEDIA = '#__uxstudio_instagram_media';
    public const META  = '#__uxstudio_instagram_meta';

    public function __construct(private DatabaseInterface $db)
    {
    }

    // ---------------------------------------------------------------- meta

    public function getMeta(string $name, string $default = ''): string
    {
        $db  = $this->db;
        $val = $db->setQuery(
            $db->createQuery()->select($db->quoteName('value'))->from($db->quoteName(self::META))
                ->where($db->quoteName('name') . ' = :n')->bind(':n', $name)
        )->loadResult();

        return $val === null ? $default : (string) $val;
    }

    public function setMeta(string $name, string $value): void
    {
        $db  = $this->db;
        $now = Factory::getDate()->toSql();
        $update = static fn () => $db->setQuery(
            $db->createQuery()->update($db->quoteName(self::META))
                ->set($db->quoteName('value') . ' = :v')->set($db->quoteName('updated_at') . ' = :u')->where($db->quoteName('name') . ' = :n')
                ->bind(':v', $value)->bind(':u', $now)->bind(':n', $name)
        )->execute();
        $update();
        if ($db->getAffectedRows() > 0) {
            return;
        }
        try {
            $db->setQuery(
                $db->createQuery()->insert($db->quoteName(self::META))
                    ->columns($db->quoteName(['name', 'value', 'updated_at']))->values(':n, :v, :u')
                    ->bind(':n', $name)->bind(':v', $value)->bind(':u', $now)
            )->execute();
        } catch (\Throwable $e) {
            $update(); // the row exists already (unchanged value, or a concurrent insert)
        }
    }

    /**
     * Atomic lock: the primary key of the meta table decides who gets it. A lock older than $ttl seconds is stale and taken over.
     *
     * @return string the owner's mark for releaseLock(), '' when somebody else holds the lock
     */
    public function acquireLock(string $name, int $ttl): string
    {
        $db  = $this->db;
        $cut = time() - $ttl;
        $db->setQuery(
            $db->createQuery()->delete($db->quoteName(self::META))
                ->where($db->quoteName('name') . ' = :n')->where('CAST(SUBSTRING_INDEX(' . $db->quoteName('value') . ", ':', 1) AS UNSIGNED) < :c")
                ->bind(':n', $name)->bind(':c', $cut, ParameterType::INTEGER)
        )->execute();

        $val = time() . ':' . bin2hex(random_bytes(8));
        $now = Factory::getDate()->toSql();
        try {
            $db->setQuery(
                $db->createQuery()->insert($db->quoteName(self::META))
                    ->columns($db->quoteName(['name', 'value', 'updated_at']))->values(':n, :v, :u')
                    ->bind(':n', $name)->bind(':v', $val)->bind(':u', $now)
            )->execute();
        } catch (\Throwable $e) {
            return ''; // duplicate key = somebody else holds it
        }

        return $val;
    }

    /** Releases the lock only for its owner: a run that outlived the lock must not free the lock of its successor. */
    public function releaseLock(string $name, string $owner): void
    {
        $db = $this->db;
        $db->setQuery(
            $db->createQuery()->delete($db->quoteName(self::META))->where($db->quoteName('name') . ' = :n')->where($db->quoteName('value') . ' = :v')
                ->bind(':n', $name)->bind(':v', $owner)
        )->execute();
    }

    /** Reads a value and removes it; only one of two concurrent callers gets it. */
    public function takeMeta(string $name): string
    {
        $value = $this->getMeta($name);
        if ($value === '') {
            return '';
        }
        $this->deleteMeta($name);

        return $this->db->getAffectedRows() === 1 ? $value : '';
    }

    /** Removes values with this name prefix that were written before $before (UTC, SQL format). */
    public function deleteMetaOlder(string $prefix, string $before): void
    {
        $db   = $this->db;
        $like = $db->escape($prefix, true) . '%';
        $db->setQuery(
            $db->createQuery()->delete($db->quoteName(self::META))->where($db->quoteName('name') . ' LIKE :p')->where($db->quoteName('updated_at') . ' < :b')
                ->bind(':p', $like)->bind(':b', $before)
        )->execute();
    }

    /** Runs $work in a transaction while the value of $name is locked and still $expected. */
    public function whileMeta(string $name, string $expected, callable $work): bool
    {
        $db = $this->db;
        $db->transactionStart();
        try {
            $sql  = 'SELECT ' . $db->quoteName('value') . ' FROM ' . $db->quoteName(self::META) . ' WHERE ' . $db->quoteName('name') . ' = ' . $db->quote($name) . ' FOR UPDATE';
            $same = (string) $db->setQuery($sql)->loadResult() === $expected;
            if ($same) {
                $work();
            }
            $db->transactionCommit();

            return $same;
        } catch (\Throwable $e) {
            $db->transactionRollback();
            throw $e;
        }
    }

    public function deleteMeta(string $name): void
    {
        $db = $this->db;
        $db->setQuery($db->createQuery()->delete($db->quoteName(self::META))->where($db->quoteName('name') . ' = :n')->bind(':n', $name))->execute();
    }

    /** @return array<string,mixed> */
    public function getJson(string $name): array
    {
        $data = json_decode($this->getMeta($name), true);

        return \is_array($data) ? $data : [];
    }

    // ---------------------------------------------------------------- posts

    /**
     * Inserts or updates a normalised post. The moderation flag (is_hidden) and an already downloaded local copy survive
     * an update. @return 'new'|'updated'
     */
    public function upsert(array $row): string
    {
        $db       = $this->db;
        $source   = (string) ($row['source_key'] ?? 'instagram');
        $existing = $this->byInstagramId($row['instagram_id'], $source);
        $now      = Factory::getDate()->toSql();

        $values = [
            'media_type'      => $row['media_type'],
            'media_url'       => $row['media_url'],
            'thumbnail_url'   => $row['thumbnail_url'],
            'permalink'       => $row['permalink'],
            'caption'         => $row['caption'],
            'hashtags'        => $row['hashtags'] === [] ? null : json_encode($row['hashtags'], JSON_UNESCAPED_UNICODE),
            'media_timestamp' => $row['media_timestamp'],
            'like_count'      => $row['like_count'],
            'comments_count'  => $row['comments_count'],
            'synced_at'       => $now,
            'title'           => (string) ($row['title'] ?? ''),
            'embed_url'       => (string) ($row['embed_url'] ?? ''),
            'view_count'      => $row['view_count'] ?? null,
            'duration'        => $row['duration'] ?? null,
        ];

        if ($existing === null) {
            $values['instagram_id'] = $row['instagram_id'];
            $values['source_key']   = $source;
            $values['local_file']   = '';
            // insertObject() binds every value; null properties are skipped (the columns are nullable).
            $object = (object) $values;
            $db->insertObject(self::MEDIA, $object);

            return 'new';
        }

        $values['id'] = (int) $existing['id'];
        $object = (object) $values;
        $db->updateObject(self::MEDIA, $object, 'id', true);

        return 'updated';
    }

    /** @return array<string,mixed>|null */
    public function byInstagramId(string $instagramId, string $source = 'instagram'): ?array
    {
        $db  = $this->db;
        $row = $db->setQuery(
            $db->createQuery()->select('*')->from($db->quoteName(self::MEDIA))->where($db->quoteName('instagram_id') . ' = :i')
                ->where($db->quoteName('source_key') . ' = :s')->bind(':i', $instagramId)->bind(':s', $source)
        )->loadAssoc();

        return \is_array($row) ? $this->format($row) : null;
    }

    /** @return array<string,mixed>|null */
    public function get(int $id): ?array
    {
        $db  = $this->db;
        $row = $db->setQuery(
            $db->createQuery()->select('*')->from($db->quoteName(self::MEDIA))->where($db->quoteName('id') . ' = :i')->bind(':i', $id, ParameterType::INTEGER)
        )->loadAssoc();

        return \is_array($row) ? $this->format($row) : null;
    }

    /** @return bool false when the post was removed meanwhile (the file then belongs to nobody) */
    public function setLocalFile(int $id, string $file): bool
    {
        $db = $this->db;
        $db->setQuery(
            $db->createQuery()->update($db->quoteName(self::MEDIA))->set($db->quoteName('local_file') . ' = :f')->set($db->quoteName('dl_fail') . ' = 0')
                ->where($db->quoteName('id') . ' = :i')->bind(':f', $file)->bind(':i', $id, ParameterType::INTEGER)
        )->execute();

        return $this->get($id) !== null;
    }

    public function setHidden(int $id, bool $hidden): void
    {
        $db = $this->db;
        $h  = $hidden ? 1 : 0;
        $db->setQuery(
            $db->createQuery()->update($db->quoteName(self::MEDIA))->set($db->quoteName('is_hidden') . ' = :h')
                ->where($db->quoteName('id') . ' = :i')->bind(':h', $h, ParameterType::INTEGER)->bind(':i', $id, ParameterType::INTEGER)
        )->execute();
    }

    /** @param int[] $ids */
    public function delete(array $ids): void
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $i) => $i > 0));
        if (!$ids) {
            return;
        }
        $db = $this->db;
        $db->setQuery($db->createQuery()->delete($db->quoteName(self::MEDIA))->whereIn($db->quoteName('id'), $ids))->execute();
    }

    /** Removes all posts, or those of one source. Before the source_key column exists everything is Instagram. */
    public function clear(?string $source = null): void
    {
        $db = $this->db;
        $q  = $db->createQuery()->delete($db->quoteName(self::MEDIA));
        if ($source !== null && $this->hasSources()) {
            $q->where($db->quoteName('source_key') . ' = :s')->bind(':s', $source);
        }
        $db->setQuery($q)->execute();
    }

    /** False on a site whose migration has not run yet (public pages must keep working then). */
    public function hasSources(): bool
    {
        static $has = false;
        if (!$has) {
            $db = $this->db;
            try {
                $db->setQuery($db->createQuery()->select($db->quoteName('source_key'))->from($db->quoteName(self::MEDIA)), 0, 1)->loadResult();
                $has = true;
            } catch (\Throwable $e) {
                return false;
            }
        }

        return true;
    }

    /**
     * Posts for the admin list.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int,page:int,pages:int}
     */
    public function page(int $page, int $perPage): array
    {
        $db      = $this->db;
        $perPage = max(1, min(100, $perPage));
        $total   = $this->count();
        $pages   = max(1, (int) ceil($total / $perPage));
        $page    = max(1, min($pages, $page));
        $offset  = ($page - 1) * $perPage;

        $rows = $db->setQuery(
            $db->createQuery()->select('*')->from($db->quoteName(self::MEDIA))
                ->order($db->quoteName('media_timestamp') . ' DESC, ' . $db->quoteName('id') . ' DESC'),
            $offset,
            $perPage
        )->loadAssocList() ?: [];

        return ['items' => array_map(fn (array $r) => $this->format($r), $rows), 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /**
     * Visible posts for the front end (hashtag filtering is done by the caller on this window).
     *
     * @param string[]      $types   allowed media types, empty = all
     * @param string[]|null $sources source keys, null = all sources
     * @return array<int,array<string,mixed>>
     */
    public function visible(array $types, int $limit, ?array $sources = null, string $sort = 'newest'): array
    {
        $db = $this->db;
        $q  = $db->createQuery()->select('*')->from($db->quoteName(self::MEDIA))->where($db->quoteName('is_hidden') . ' = 0');
        if ($types) {
            $q->whereIn($db->quoteName('media_type'), $types, ParameterType::STRING);
        }
        if ($sources !== null) {
            if ($this->hasSources()) {
                $q->whereIn($db->quoteName('source_key'), $sources ?: [''], ParameterType::STRING);
            } elseif (!\in_array('instagram', $sources, true)) {
                return [];
            }
        }
        $time   = $db->quoteName('media_timestamp');
        $newest = $time . ' DESC, ' . $db->quoteName('id') . ' DESC';
        $q->order(match ($sort) {
            'oldest'   => $time . ' ASC, ' . $db->quoteName('id') . ' ASC',
            'likes'    => $db->quoteName('like_count') . ' DESC, ' . $newest,
            'comments' => $db->quoteName('comments_count') . ' DESC, ' . $newest,
            'random'   => 'RAND()',
            default    => $newest,
        });
        $rows = $db->setQuery($q, 0, max(1, min(200, $limit)))->loadAssocList() ?: [];

        return array_map(fn (array $r) => $this->format($r), $rows);
    }

    /**
     * Posts that have an image address but no local copy yet (see Item::imageUrl()). Posts whose download failed $maxFail times are left out (they are
     * given another chance by resetDownloadFailures()), the others with fewer failures come first.
     *
     * @return array<int,array<string,mixed>>
     */
    public function withoutLocalFile(int $limit, int $maxFail = 3): array
    {
        $db   = $this->db;
        $rows = $db->setQuery(
            $db->createQuery()->select('*')->from($db->quoteName(self::MEDIA))->where($db->quoteName('local_file') . " = ''")
                ->where($db->quoteName('dl_fail') . ' < :m')->bind(':m', $maxFail, ParameterType::INTEGER)
                // Text posts would otherwise fill the whole window and block the queue for good.
                ->where('(' . $db->quoteName('thumbnail_url') . " <> '' OR (" . $db->quoteName('media_type') . " <> 'VIDEO' AND " . $db->quoteName('media_url') . " <> ''))")
                ->order($db->quoteName('dl_fail') . ' ASC, ' . $db->quoteName('media_timestamp') . ' DESC'),
            0,
            max(1, $limit)
        )->loadAssocList() ?: [];

        return array_map(fn (array $r) => $this->format($r), $rows);
    }

    public function markDownloadFailed(int $id): void
    {
        $db = $this->db;
        $db->setQuery(
            $db->createQuery()->update($db->quoteName(self::MEDIA))->set($db->quoteName('dl_fail') . ' = ' . $db->quoteName('dl_fail') . ' + 1')
                ->where($db->quoteName('id') . ' = :i')->bind(':i', $id, ParameterType::INTEGER)
        )->execute();
    }

    public function resetDownloadFailures(): void
    {
        $db = $this->db;
        $db->setQuery($db->createQuery()->update($db->quoteName(self::MEDIA))->set($db->quoteName('dl_fail') . ' = 0')->where($db->quoteName('dl_fail') . ' > 0'))->execute();
    }

    /** @return array<int,array{id:int,instagram_id:string,media_timestamp:?string,local_file:string}> posts of one source, newest first */
    public function index(string $source = 'instagram'): array
    {
        $db   = $this->db;
        $rows = $db->setQuery(
            $db->createQuery()->select($db->quoteName(['id', 'instagram_id', 'media_timestamp', 'local_file']))->from($db->quoteName(self::MEDIA))
                ->where($db->quoteName('source_key') . ' = :s')->bind(':s', $source)
                ->order($db->quoteName('media_timestamp') . ' DESC, ' . $db->quoteName('id') . ' DESC')
        )->loadAssocList() ?: [];

        return array_map(static fn (array $r) => [
            'id'              => (int) $r['id'],
            'instagram_id'    => (string) $r['instagram_id'],
            'media_timestamp' => $r['media_timestamp'] === null ? null : (string) $r['media_timestamp'],
            'local_file'      => (string) $r['local_file'],
        ], $rows);
    }

    /** @return array<string,int> number of posts by source key, empty before the migration ran */
    public function countBySource(): array
    {
        if (!$this->hasSources()) {
            return [];
        }
        $db  = $this->db;
        $out = [];
        foreach ($db->setQuery(
            $db->createQuery()->select([$db->quoteName('source_key'), 'COUNT(*) AS ' . $db->quoteName('n')])->from($db->quoteName(self::MEDIA))->group($db->quoteName('source_key'))
        )->loadAssocList() ?: [] as $row) {
            $out[(string) $row['source_key']] = (int) $row['n'];
        }

        return $out;
    }

    public function count(bool $hiddenOnly = false): int
    {
        $db = $this->db;
        $q  = $db->createQuery()->select('COUNT(*)')->from($db->quoteName(self::MEDIA));
        if ($hiddenOnly) {
            $q->where($db->quoteName('is_hidden') . ' = 1');
        }

        return (int) $db->setQuery($q)->loadResult();
    }

    public function countWithLocalFile(): int
    {
        $db = $this->db;

        return (int) $db->setQuery(
            $db->createQuery()->select('COUNT(*)')->from($db->quoteName(self::MEDIA))->where($db->quoteName('local_file') . " <> ''")
        )->loadResult();
    }

    /** @return string[] file names of all stored local copies */
    public function localFiles(): array
    {
        $db = $this->db;

        return array_map('strval', $db->setQuery(
            $db->createQuery()->select($db->quoteName('local_file'))->from($db->quoteName(self::MEDIA))->where($db->quoteName('local_file') . " <> ''")
        )->loadColumn() ?: []);
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function format(array $row): array
    {
        $tags = json_decode((string) ($row['hashtags'] ?? ''), true);

        return [
            'id'              => (int) $row['id'],
            'instagram_id'    => (string) $row['instagram_id'],
            'media_type'      => (string) $row['media_type'],
            'media_url'       => (string) $row['media_url'],
            'thumbnail_url'   => (string) $row['thumbnail_url'],
            'permalink'       => (string) $row['permalink'],
            'caption'         => (string) ($row['caption'] ?? ''),
            'hashtags'        => \is_array($tags) ? array_map('strval', $tags) : [],
            'media_timestamp' => $row['media_timestamp'] === null ? null : (string) $row['media_timestamp'],
            'like_count'      => $row['like_count'] === null ? null : (int) $row['like_count'],
            'comments_count'  => $row['comments_count'] === null ? null : (int) $row['comments_count'],
            'local_file'      => (string) $row['local_file'],
            'is_hidden'       => (bool) $row['is_hidden'],
            'synced_at'       => (string) $row['synced_at'],
            'source_key'      => (string) ($row['source_key'] ?? 'instagram'),
            'title'           => (string) ($row['title'] ?? ''),
            'embed_url'       => (string) ($row['embed_url'] ?? ''),
            'view_count'      => isset($row['view_count']) ? (int) $row['view_count'] : null,
            'duration'        => isset($row['duration']) ? (int) $row['duration'] : null,
        ];
    }
}
