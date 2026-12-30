<?php

namespace Ux1\UxStudio\Core;

\defined('_JEXEC') or die;

/** "modified" as the version of a row edited in the administration (optimistic locking). */
final class Version
{
    /** The new value: now, but always later than the previous one, so two saves within a second still differ. */
    public static function next(string $previous, string $now): string
    {
        if ($previous === '' || $now > $previous) {
            return $now;
        }
        $date = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $previous, new \DateTimeZone('UTC'));

        return $date ? $date->modify('+1 second')->format('Y-m-d H:i:s') : $now;
    }
}
