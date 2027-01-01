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
$check('skip path with query', WaveGuard::skippedPath('/?cron=1', ['/?cron=']) && !WaveGuard::skippedPath('/?a=1', ['/?cron=']));
$program = static fn (string $uri, string $format = ''): bool => WaveGuard::programRequest($uri, (static function () use ($uri) {
    parse_str((string) parse_url($uri, PHP_URL_QUERY), $q);

    return $q;
})(), $format);
$check('feed', $program('/novinky?format=feed&type=rss', 'feed'));
$check('com_ajax', $program('/index.php?option=com_ajax&plugin=x', 'json'));
$check('payment callback', $program('/web/index.php?option=com_shop&task=notify') && $program('/index.php?option=com_shop&format=raw', 'raw'));
$check('appended task, format or type opens nothing', !$program('/novinky?task=x') && !$program('/novinky?format=print&tmpl=component', 'print')
    && !$program('/novinky?format=raw', 'raw') && !$program('/novinky?type=rss') && !$program('/novinky?option=com_x&task=y')
    && !$program('/index.php?option=com_easyblog&view=latest&task=x'));
exit($fail ? 1 : 0);
