<?php

namespace Ux1\UxStudio\Modules\InstagramFeed;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use Ux1\UxStudio\Core\Crypto;

\defined('_JEXEC') or die;

/**
 * Connected sources (#__uxstudio_social_sources), one row each, so writing one account can never touch another. Tokens
 * are encrypted and only leave through tokens(). `generation` changes with every connect: work started for an older
 * generation (a long synchronisation) is thrown away instead of bringing back a removed or replaced account.
 */
final class SourceStore
{
    public const TABLE = '#__uxstudio_social_sources';

    public function __construct(private DatabaseInterface $db)
    {
    }

    public static function key(string $network, string $ref): string
    {
        return $network . '-' . substr(md5($ref), 0, 10);
    }

    /**
     * Every source without its tokens. Empty before the migration ran; any other failure to read is thrown, it must not look
     * like "nothing connected".
     *
     * @return array<string,array<string,mixed>>
     */
    public function all(): array
    {
        $db = $this->db;
        try {
            $rows = $db->setQuery(
                $db->createQuery()->select($db->quoteName(['source_key', 'network', 'generation', 'data']))->from($db->quoteName(self::TABLE))
                    ->order($db->quoteName('created_at') . ', ' . $db->quoteName('source_key'))
            )->loadAssocList() ?: [];
        } catch (\Throwable $e) {
            if (\in_array($db->replacePrefix(self::TABLE), $db->getTableList(), true)) {
                throw $e;
            }

            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $data = json_decode((string) $row['data'], true);
            $out[(string) $row['source_key']] = [
                'type'       => (string) $row['network'],
                'generation' => (string) $row['generation'],
            ] + (\is_array($data) ? $data : []);
        }
        // Instagram first.
        if (isset($out['instagram'])) {
            $out = ['instagram' => $out['instagram']] + $out;
        }

        return $out;
    }

    /** @return array<string,mixed>|null */
    public function get(string $key): ?array
    {
        return $this->all()[$key] ?? null;
    }

    /**
     * Creates or replaces one source (a new generation).
     *
     * @param array<string,mixed> $data
     */
    public function put(string $key, string $network, array $data, string $access = '', string $refresh = ''): string
    {
        $db         = $this->db;
        $generation = bin2hex(random_bytes(8));
        $json       = self::json($data);
        $tokens     = self::seal($access, $refresh);
        $now        = Factory::getDate()->toSql();
        $db->setQuery(
            'REPLACE INTO ' . $db->quoteName(self::TABLE) . ' (' . implode(',', $db->quoteName(['source_key', 'network', 'generation', 'data', 'tokens', 'created_at'])) . ')'
            . ' VALUES (' . implode(',', array_map([$db, 'quote'], [$key, $network, $generation, $json, $tokens, $now])) . ')'
        )->execute();

        return $generation;
    }

    /** @param array<string,mixed> $data @return bool false = the source was removed or reconnected meanwhile */
    public function save(string $key, string $generation, array $data): bool
    {
        unset($data['type'], $data['generation']);

        return $this->ifCurrent($key, $generation, function () use ($key, $data): void {
            $this->set($key, 'data', self::json($data));
        });
    }

    public function saveTokens(string $key, string $generation, string $access, string $refresh): bool
    {
        return $this->ifCurrent($key, $generation, function () use ($key, $access, $refresh): void {
            $this->set($key, 'tokens', self::seal($access, $refresh));
        });
    }

    /** @return array{access:string,refresh:string} '' when there is none or it cannot be decrypted */
    public function tokens(string $key): array
    {
        $db    = $this->db;
        $value = (string) $db->setQuery(
            $db->createQuery()->select($db->quoteName('tokens'))->from($db->quoteName(self::TABLE))->where($db->quoteName('source_key') . ' = :k')->bind(':k', $key)
        )->loadResult();
        $plain = $value === '' ? null : json_decode(Crypto::decrypt($value), true);

        return ['access' => (string) ($plain['a'] ?? ''), 'refresh' => (string) ($plain['r'] ?? '')];
    }

    /** Removes the source and its posts in one transaction. */
    public function delete(string $key): void
    {
        $this->transaction(function () use ($key): bool {
            $db = $this->db;
            $db->setQuery($db->createQuery()->delete($db->quoteName(self::TABLE))->where($db->quoteName('source_key') . ' = :k')->bind(':k', $key))->execute();
            (new MediaStore($db))->clear($key);

            return true;
        });
    }

    /** Runs $work while the row of this generation is locked, so a disconnect waits and then removes what was written. */
    public function ifCurrent(string $key, string $generation, callable $work): bool
    {
        return $this->transaction(function () use ($key, $generation, $work): bool {
            $db = $this->db;
            // A plain string: a query object would lose its bound values once FOR UPDATE is appended.
            $sql = 'SELECT ' . $db->quoteName('generation') . ' FROM ' . $db->quoteName(self::TABLE) . ' WHERE ' . $db->quoteName('source_key') . ' = ' . $db->quote($key) . ' FOR UPDATE';
            if ((string) $db->setQuery($sql)->loadResult() !== $generation) {
                return false;
            }
            $work();

            return true;
        });
    }

    private function transaction(callable $work): bool
    {
        $this->db->transactionStart();
        try {
            $done = $work();
            $this->db->transactionCommit();

            return $done;
        } catch (\Throwable $e) {
            $this->db->transactionRollback();
            throw $e;
        }
    }

    private function set(string $key, string $column, string $value): void
    {
        $db = $this->db;
        $db->setQuery(
            $db->createQuery()->update($db->quoteName(self::TABLE))->set($db->quoteName($column) . ' = :v')->where($db->quoteName('source_key') . ' = :k')->bind(':v', $value)->bind(':k', $key)
        )->execute();
    }

    /** @param array<string,mixed> $data */
    private static function json(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private static function seal(string $access, string $refresh): string
    {
        return $access === '' && $refresh === '' ? '' : Crypto::encrypt((string) json_encode(['a' => $access, 'r' => $refresh]));
    }
}
