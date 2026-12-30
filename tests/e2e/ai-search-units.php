<?php
/** Pure logic of the AI Search module (no database):  php tests/e2e/ai-search-units.php */
\define('_JEXEC', 1);
$dir = __DIR__ . '/../../packages/lib_uxstudio/src/Modules/AiSearch/';
require $dir . 'QueryPlanner.php';
require $dir . 'PublicText.php';

use Ux1\UxStudio\Modules\AiSearch\PublicText as T;
use Ux1\UxStudio\Modules\AiSearch\QueryPlanner as Q;

$fail = 0;
$ok   = static function (bool $cond, string $what) use (&$fail): void {
    $fail += $cond ? 0 : 1;
    echo ($cond ? 'PASS ' : 'FAIL ') . $what . PHP_EOL;
};

$ok(Q::stem('běžky') === 'bezk' && Q::stem('půjčovna') === 'pujcov', 'stems are accent insensitive');
$ok(Q::keywords('kde jsou běžky') === ['běžky'], 'stop words dropped');
$ok(Q::terms('ab') === [['ab']], 'a short query stays one term');
$ok(\count(Q::terms(implode(' ', array_fill(0, 30, 'slovo')) . ' alpha beta gamma delta epsilon zeta eta theta')) <= Q::MAX_TERMS, 'terms are bounded');
$many = Q::terms('lyze brusle', Q::parseSynonyms("lyze, " . implode(', ', array_map(static fn (int $i): string => "synonymum$i" . str_repeat('x', $i), range(1, 60)))));
$ok(array_sum(array_map('count', $many)) <= Q::MAX_STEMS + 1, 'synonym stems are bounded');
$ok(\in_array('sjezdov', Q::terms('lyže', Q::parseSynonyms('lyže, sjezdovky'))[0], true), 'synonyms expand a term');

$clean = T::clean('<p class="aa"><!-- bb --><a href="cc">dd</a></p><script>ee</script>{loadposition ff}{restrict}gg{/restrict}[members x="1"]hh[/members]<td>ii</td><td>jj</td>&nbsp;kk');
$ok($clean === 'dd ii jj kk', 'only visible text remains: ' . $clean);
$ok(T::clean('aa {protected} bb') === 'aa', 'an unclosed restriction cuts the rest');
$ok(T::clean('aa <!-- bb') === 'aa', 'an unclosed comment cuts the rest');
$ok(T::cleanQuery(['a']) === '' && T::cleanQuery("\xff") === '' && mb_strlen(T::cleanQuery(str_repeat('ž', 500))) === 100, 'query is bounded and valid');
$ok(T::cleanQuery("  <b>a</b>\n\0 b ") === 'a b', 'query is plain text');
$ok(T::highlight('<a> (x)', '(x) <a') === '<mark>&lt;a</mark>&gt; <mark>(x)</mark>', 'highlight escapes and takes regex characters literally');
$ok(mb_strlen(T::snippet(str_repeat('slovo ', 100) . 'jehla konec', 'jehla')) <= 182, 'snippet is bounded');

exit($fail ? 1 : 0);
