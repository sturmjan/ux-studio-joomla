<?php

namespace Ux1\UxStudio\Modules\Forms;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;
use Ux1\UxStudio\Core\ApiException;

\defined('_JEXEC') or die;

/**
 * Closing a form: opening date, closing date, response limit and the message shown instead of the form.
 * The rules live in the form settings under `closing` and are enforced on the server twice: when the form is drawn
 * and again when it is submitted, so a cached page or a direct POST cannot get through. Dates are whole days in the
 * time zone of the site, both ends included.
 */
final class Availability
{
    public const NOT_OPEN = 'not_open';
    public const ENDED    = 'ended';
    public const FULL     = 'full';

    /** Seconds a submission waits for its turn on a form with a response limit. */
    private const LOCK_TIMEOUT = 10;

    public function __construct(private DatabaseInterface $db)
    {
    }

    /** @return array{opens_on:string,closes_on:string,limit:int|null,message:string} */
    public static function sanitize(mixed $raw): array
    {
        $raw     = \is_array($raw) ? $raw : [];
        $limit   = $raw['limit'] ?? null;
        $message = \is_scalar($raw['message'] ?? null) ? (string) $raw['message'] : '';

        return [
            'opens_on'  => self::date($raw['opens_on'] ?? ''),
            'closes_on' => self::date($raw['closes_on'] ?? ''),
            'limit'     => is_numeric($limit) && (int) $limit > 0 ? min(1000000, (int) $limit) : null,
            'message'   => mb_substr(trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $message)), 0, 1000),
        ];
    }

    /** Y-m-d, or '' when it is not a real date. */
    private static function date(mixed $value): string
    {
        if (!\is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
            return '';
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : '';
    }

    /** Today in the time zone of the site. */
    public static function today(): string
    {
        $zone = (string) Factory::getApplication()->get('offset', 'UTC');
        try {
            $tz = new \DateTimeZone($zone ?: 'UTC');
        } catch (\Exception $e) {
            $tz = new \DateTimeZone('UTC');
        }

        return (new \DateTimeImmutable('now', $tz))->format('Y-m-d');
    }

    /**
     * @param array<string,mixed> $form
     *
     * @return string '' when the form takes responses, else one of the class constants
     */
    public function state(array $form): string
    {
        $rules = self::sanitize($form['settings']['closing'] ?? null);
        $today = self::today();

        if ($rules['opens_on'] !== '' && $today < $rules['opens_on']) {
            return self::NOT_OPEN;
        }
        if ($rules['closes_on'] !== '' && $today > $rules['closes_on']) {
            return self::ENDED;
        }
        if ($rules['limit'] !== null && (new Submissions($this->db))->countForForm((int) $form['id']) >= $rules['limit']) {
            return self::FULL;
        }

        return '';
    }

    /** Plain text: the form's own message, else a default for the state. */
    public static function message(array $form, string $state): string
    {
        $custom = self::sanitize($form['settings']['closing'] ?? null)['message'];
        if ($custom !== '') {
            return $custom;
        }

        return Text::_($state === self::NOT_OPEN ? 'UXS_FORMS_FE_NOT_OPEN' : 'UXS_FORMS_FE_CLOSED');
    }

    public static function exception(array $form, string $state): ApiException
    {
        return new ApiException(self::message($form, $state), 403, 'closed');
    }

    /**
     * Takes the form's turn before a response is stored, so two requests arriving together cannot both take the last
     * place: a database lock held around "count, then insert". Forms without a limit need none.
     *
     * @return string lock name to hand to release() ('' = no lock needed)
     *
     * @throws ApiException when the form is closed or busy
     */
    public function reserve(array $form): string
    {
        if (self::sanitize($form['settings']['closing'] ?? null)['limit'] === null) {
            return '';
        }
        $db = $this->db;
        // Lock names are server-wide and limited to 64 characters.
        $lock = 'uxs_form_' . md5((string) Factory::getApplication()->get('db') . '|' . $db->getPrefix() . '|' . (int) $form['id']);
        if ((int) $db->setQuery('SELECT GET_LOCK(' . $db->quote($lock) . ', ' . self::LOCK_TIMEOUT . ')')->loadResult() !== 1) {
            throw new ApiException(Text::_('UXS_FORMS_ERR_BUSY'), 503, 'busy');
        }
        $state = $this->state($form);
        if ($state !== '') {
            $this->release($lock);
            throw self::exception($form, $state);
        }

        return $lock;
    }

    public function release(string $lock): void
    {
        if ($lock !== '') {
            $this->db->setQuery('SELECT RELEASE_LOCK(' . $this->db->quote($lock) . ')')->loadResult();
        }
    }
}
