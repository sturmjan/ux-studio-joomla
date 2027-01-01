<?php
// php tests/wave-guard-units.php
define('_JEXEC', 1);
require __DIR__ . '/../packages/lib_uxstudio/src/Modules/BotThrottle/WaveGuard.php';

use Ux1\UxStudio\Modules\BotThrottle\WaveGuard;

$fail  = 0;
$check = static function (string $name, bool $ok) use (&$fail): void {
    $fail += $ok ? 0 : 1;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
};
$now = 1800000000;
$t   = WaveGuard::token('secret', 'UA', $now);
$check('own token is valid', WaveGuard::valid($t, 'secret', 'UA', $now + 60));
$check('other User-Agent', !WaveGuard::valid($t, 'secret', 'UA2', $now));
$check('other secret', !WaveGuard::valid($t, 'x', 'UA', $now));
$check('expired', !WaveGuard::valid($t, 'secret', 'UA', $now + WaveGuard::TTL + 1));
$check('stretched expiry', !WaveGuard::valid(($now + 10 * WaveGuard::TTL) . strstr($t, '.'), 'secret', 'UA', $now));
$check('garbage', !WaveGuard::valid('abc', 'secret', 'UA', $now) && !WaveGuard::valid('', 'secret', 'UA', $now));
$page = WaveGuard::page($t, true, 'n0nce', 'cs', 'Wait', 'NoScript', '</script><b>');
$check('token not readable in source', !str_contains($page, $t) && str_contains($page, strrev($t)));
$check('text cannot close the script', substr_count($page, '</script>') === 1);
$check('secure cookie', str_contains($page, '; Secure'));
$check('skip path', WaveGuard::skippedPath('/platba/navrat?x=1', ['/platba/']) && !WaveGuard::skippedPath('/clanek', ['/platba/', '']));
exit($fail ? 1 : 0);
