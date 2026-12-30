<?php

namespace Ux1\UxStudio\Modules\InstagramFeed;

use Joomla\CMS\Factory;

\defined('_JEXEC') or die;

/**
 * The database side of a synchronisation: posts of one source into the cache, removal of posts that are gone, and local
 * image copies.
 */
final class Syncer
{
    /** Posts kept per source, so the cache cannot grow without end. */
    private const MAX_PER_SOURCE = 200;

    /** Failed downloads of one post after which it is skipped. */
    private const MAX_FAILS = 3;

    public function __construct(private MediaStore $store)
    {
    }

    /**
     * Normalises the raw Instagram posts of a MediaSource. What the source throws passes through.
     *
     * @return array{rows:array<int,array<string,mixed>>,skipped:int,raw:int}
     */
    public static function instagramRows(array $raw): array
    {
        $rows    = [];
        $skipped = 0;
        foreach ($raw as $item) {
            $row = \is_array($item) ? Item::normalize($item) : null;
            if ($row === null) {
                ++$skipped;
                continue;
            }
            $rows[] = ['source_key' => 'instagram'] + $row;
        }

        return ['rows' => $rows, 'skipped' => $skipped, 'raw' => \count($raw)];
    }

    /**
     * Writes one source. The caller guards it (SourceStore::ifCurrent for a connected source).
     *
     * @param array<int,array<string,mixed>> $rows     normalised posts
     * @param bool                           $complete the answer is the whole source, not just its newest posts
     * @return array{fetched:int,new:int,updated:int,removed:int,files:string[]} files = copies of the removed posts
     */
    public function apply(string $source, array $rows, bool $complete): array
    {
        $stats = ['fetched' => \count($rows), 'new' => 0, 'updated' => 0, 'removed' => 0, 'files' => []];
        $seen  = [];
        $times = [];
        foreach ($rows as $row) {
            $seen[$row['instagram_id']] = true;
            if ($row['media_timestamp'] !== null) {
                $times[] = $row['media_timestamp'];
            }
            ++$stats[$this->store->upsert($row) === 'new' ? 'new' : 'updated'];
        }
        // An empty answer never deletes anything (safer than wiping the cache because of a hiccup). Otherwise posts
        // inside the fetched window that were not returned are gone, and the oldest ones over the cap are dropped.
        if ($stats['fetched'] === 0) {
            return $stats;
        }
        $oldest = $times ? min($times) : null;
        $gone   = [];
        $kept   = 0;
        foreach ($this->store->index($source) as $cached) {
            $missing = !isset($seen[$cached['instagram_id']])
                && ($complete || ($oldest !== null && $cached['media_timestamp'] !== null && $cached['media_timestamp'] >= $oldest));
            if ($missing || ++$kept > self::MAX_PER_SOURCE) {
                $gone[] = $cached['id'];
                if ($cached['local_file'] !== '') {
                    $stats['files'][] = $cached['local_file'];
                }
            }
        }
        if ($gone) {
            $this->store->delete($gone);
            $stats['removed'] = \count($gone);
        }

        return $stats;
    }

    /** Stores the images that have no local copy yet, within the budget of $images. @return int number downloaded */
    public function downloadMissing(ImageCache $images, int $deadline): int
    {
        // Links that failed repeatedly (not an image, 403, expired) are skipped, but get a fresh chance once a week.
        if (time() - (int) $this->store->getMeta('dl_reset_at') > 7 * 86400) {
            $this->store->resetDownloadFailures();
            $this->store->setMeta('dl_reset_at', (string) time());
        }

        $done = 0;
        foreach ($this->store->withoutLocalFile(100, self::MAX_FAILS) as $row) {
            if ($images->exhausted() || time() >= $deadline) {
                break;
            }
            $url = Item::imageUrl($row);
            if ($url === '') {
                continue;
            }
            // Instagram keeps the key of earlier versions, so their file names stay.
            $key  = ($row['source_key'] === 'instagram' ? '' : $row['source_key'] . '|') . $row['instagram_id'];
            $file = '';
            // The standard YouTube thumbnail has black bars; the widescreen one does not exist for every video.
            if (str_contains($url, '//i.ytimg.com/')) {
                $file = $images->store($key, str_replace('/hqdefault.', '/maxresdefault.', $url));
            }
            $file = $file !== '' ? $file : $images->store($key, $url);
            if ($file !== '') {
                if ($this->store->setLocalFile($row['id'], $file)) {
                    ++$done;
                } else {
                    ImageCache::remove($file);
                }
            } elseif ($images->isFull()) {
                break; // not the post's fault
            } else {
                $this->store->markDownloadFailed($row['id']);
            }
        }

        return $done;
    }

    /**
     * Runs $one for every source, the longest not synchronised first, so that sources left out for lack of time get their
     * turn next time. A source that fails or is left out does not stop the others.
     *
     * @param array<string,array<string,mixed>>                        $sources
     * @param callable(string,array<string,mixed>):array<string,int> $one
     * @return array{totals:array<string,int>,done:int,errors:array<int,array{source:string,message:string}>,skipped:int,failure:?\Throwable}
     */
    public static function each(array $sources, int $deadline, callable $one, string $skippedMessage): array
    {
        uasort($sources, static fn (array $a, array $b): int => strcmp((string) ($a['synced_at'] ?? ''), (string) ($b['synced_at'] ?? '')));
        $out = ['totals' => ['fetched' => 0, 'new' => 0, 'updated' => 0, 'removed' => 0, 'skipped' => 0], 'done' => 0, 'errors' => [], 'skipped' => 0, 'failure' => null];
        foreach ($sources as $key => $source) {
            if (time() >= $deadline) {
                ++$out['skipped'];
                $out['errors'][] = ['source' => (string) $key, 'message' => $skippedMessage];
                continue;
            }
            try {
                foreach ($one((string) $key, $source) as $name => $value) {
                    $out['totals'][$name] += $value;
                }
                ++$out['done'];
            } catch (\Throwable $e) {
                $out['failure'] ??= $e;
                $out['errors'][] = ['source' => (string) $key, 'message' => mb_substr($e->getMessage(), 0, 250)];
            }
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $p
     * @return array<string,mixed>
     */
    public static function cleanProfile(array $p): array
    {
        $num = static fn (mixed $v): ?int => is_numeric($v) ? (int) $v : null;

        return [
            'username'        => mb_substr(preg_replace('/[^A-Za-z0-9._]/', '', (string) ($p['username'] ?? '')) ?? '', 0, 60),
            'name'            => mb_substr(Item::text($p['name'] ?? ''), 0, 120),
            'account_type'    => mb_substr(preg_replace('/[^A-Za-z_]/', '', (string) ($p['account_type'] ?? '')) ?? '', 0, 30),
            'followers_count' => $num($p['followers_count'] ?? null),
            'follows_count'   => $num($p['follows_count'] ?? null),
            'media_count'     => $num($p['media_count'] ?? null),
            'synced_at'       => Factory::getDate()->toSql(),
        ];
    }
}
