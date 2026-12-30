<?php

namespace Ux1\UxStudio\Modules\Forms;

use Joomla\CMS\Factory;
use Joomla\CMS\Log\Log;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\CMS\User\User;

\defined('_JEXEC') or die;

/**
 * Per-form statistics: views, started and submitted forms per day. Only daily totals are stored
 * (form, day, metric) => count: no cookies, no IP address, no user agent and no field value reaches the table
 * (the rate limit of the public route keeps its own temporary keyed hash of the address, see Core\RateLimiter).
 * `view` and `start` come from the public beacon of the form script (so page caching does not matter), `submit` is
 * counted by the server. Bots and signed-in users who may edit content are left out.
 */
final class Stats
{
    public const BEACON_EVENTS = ['view', 'start'];

    public const PERIODS = [7, 30, 90, 365];

    /** How long daily rows are kept (days). */
    public const RETENTION_DAYS = 400;

    /** A single counter never grows past this. */
    private const MAX_HITS = 1000000;

    private const BOT_PATTERN = '/(?<!cu)bot\b|(?<!cu)bot[\/;)-]|crawl|spider|slurp|headless|phantomjs|lighthouse|pagespeed|gtmetrix|pingdom|uptime|monitoring|facebookexternalhit|preview|curl\/|wget|python|go-http|java\/|okhttp|httpclient|axios|node-fetch/i';

    public function __construct(private DatabaseInterface $db)
    {
    }

    public static function isBot(string $userAgent): bool
    {
        return trim($userAgent) === '' || preg_match(self::BOT_PATTERN, $userAgent) === 1;
    }

    /** Is the current request a visitor worth counting? */
    public static function shouldCount(?User $user): bool
    {
        $ua = (string) Factory::getApplication()->getInput()->server->get('HTTP_USER_AGENT', '', 'string');

        return !self::isBot($ua) && !($user && !$user->guest && $user->authorise('core.edit', 'com_content'));
    }

    /** Counts a visitor's event. A failure is only logged: statistics never break the request around them. */
    public static function record(DatabaseInterface $db, int $formId, string $metric, ?User $user): void
    {
        try {
            if (self::shouldCount($user)) {
                (new self($db))->increment($formId, $metric);
            }
        } catch (\Throwable $e) {
            Log::add('Forms: cannot count "' . $metric . '": ' . $e->getMessage(), Log::WARNING, 'uxstudio');
        }
    }

    /** Atomic +1 of one daily counter (UTC days). */
    public function increment(int $formId, string $metric): void
    {
        if (!\in_array($metric, ['view', 'start', 'submit'], true)) {
            return;
        }
        $db = $this->db;
        // The metric is one of the three literals above, the rest are integers and a generated date.
        $db->setQuery(
            'INSERT INTO ' . $db->quoteName('#__uxstudio_forms_stats')
            . ' (' . $db->quoteName('form_id') . ', ' . $db->quoteName('day') . ', ' . $db->quoteName('metric') . ', ' . $db->quoteName('hits') . ')'
            . ' VALUES (' . $formId . ', ' . $db->quote(gmdate('Y-m-d')) . ', ' . $db->quote($metric) . ', 1)'
            . ' ON DUPLICATE KEY UPDATE ' . $db->quoteName('hits') . ' = LEAST(' . $db->quoteName('hits') . ' + 1, ' . self::MAX_HITS . ')'
        )->execute();
    }

    /**
     * Totals and daily series of one form.
     *
     * @return array{days:int,totals:array<string,int>,daily:array<int,array<string,int|string>>}
     */
    public function report(int $formId, int $days): array
    {
        $days = \in_array($days, self::PERIODS, true) ? $days : 30;
        $end  = time();
        $zero = ['views' => 0, 'starts' => 0, 'submissions' => 0];
        $keys = ['view' => 'views', 'start' => 'starts', 'submit' => 'submissions'];

        $daily = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $day         = gmdate('Y-m-d', $end - $i * 86400);
            $daily[$day] = ['day' => $day] + $zero;
        }
        $from = (string) array_key_first($daily);

        $db = $this->db;
        $q  = $db->createQuery()->select($db->quoteName(['day', 'metric', 'hits']))->from($db->quoteName('#__uxstudio_forms_stats'))
            ->where($db->quoteName('form_id') . ' = :f')->where($db->quoteName('day') . ' >= :d')
            ->bind(':f', $formId, ParameterType::INTEGER)->bind(':d', $from);

        $totals = $zero;
        foreach ($db->setQuery($q)->loadAssocList() ?: [] as $row) {
            $day = (string) $row['day'];
            $key = $keys[$row['metric']] ?? '';
            if ($key !== '' && isset($daily[$day])) {
                $totals[$key]      += (int) $row['hits'];
                $daily[$day][$key] += (int) $row['hits'];
            }
        }

        return ['days' => $days, 'totals' => $totals, 'daily' => array_values($daily)];
    }

    public function deleteForForm(int $formId): void
    {
        $db = $this->db;
        $db->setQuery($db->createQuery()->delete($db->quoteName('#__uxstudio_forms_stats'))->where($db->quoteName('form_id') . ' = :f')->bind(':f', $formId, ParameterType::INTEGER))->execute();
    }
}
