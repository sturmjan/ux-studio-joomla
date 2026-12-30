<?php
/**
 * Timing of the search on a local site:  php tests/e2e/ai-search-bench.php <joomla5|joomla6> [articles]
 * Inserts generated articles (alias uxsaisperf-*, about 8 kB each), times searches of the service and removes them.
 */
if (PHP_SAPI !== 'cli' || $argc < 2 || !preg_match('/^joomla\w+$/', $argv[1])) {
    exit(1);
}
$count = (int) ($argv[2] ?? 2000);
\define('_JEXEC', 1);
\define('JPATH_BASE', 'D:/xampp/htdocs/' . $argv[1]);
$_SERVER += ['HTTP_HOST' => 'localhost', 'REQUEST_URI' => '/'];
require JPATH_BASE . '/includes/defines.php';
require JPATH_BASE . '/includes/framework.php';
$dir = __DIR__ . '/../../packages/lib_uxstudio/src/Modules/AiSearch/';
foreach (['QueryPlanner', 'PublicText', 'SearchService'] as $class) {
    require $dir . $class . '.php';
}

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use Ux1\UxStudio\Modules\AiSearch\QueryPlanner;
use Ux1\UxStudio\Modules\AiSearch\SearchService;

$container = Factory::getContainer();
$container->alias('session', 'session.cli')->alias(\Joomla\Session\SessionInterface::class, 'session.cli');
Factory::$application = $container->get(\Joomla\CMS\Application\ConsoleApplication::class);
$db = $container->get(DatabaseInterface::class);

$db->setQuery("SET SESSION query_cache_type = OFF")->execute();
$delete = static fn () => $db->setQuery("DELETE FROM #__content WHERE alias LIKE 'uxsaisperf-%'")->execute();
$delete();
$category = (int) $db->setQuery("SELECT id FROM #__categories WHERE extension = 'com_content' AND published = 1 AND access = 1 LIMIT 1")->loadResult();
$text = '<p class="lead">' . str_repeat('Půjčovna nabízí zimní vybavení pro celou rodinu a servis na počkání. ', 110) . '</p>';
for ($i = 0; $i < $count; $i += 200) {
    $rows = [];
    for ($j = $i; $j < min($count, $i + 200); $j++) {
        $rows[] = '(0, ' . $db->quote("Clanek cislo $j") . ', ' . $db->quote("uxsaisperf-$j") . ', ' . $db->quote($text . ($j % 500 === 7 ? ' <p>vzacnyvyraz</p>' : '')) . ", '', 1, $category, "
            . "NOW(), NOW(), '{}', '{}', '{}', '', '{}', '*', 1)";
    }
    $db->setQuery('INSERT INTO #__content (asset_id, title, alias, introtext, ' . $db->quoteName('fulltext') . ', state, catid, created, modified, images, urls, attribs, metadesc, metadata, language, access) VALUES ' . implode(',', $rows))->execute();
}

try {
    $synonyms = QueryPlanner::parseSynonyms("lyze, sjezdovky, skialpy, snowboard, prkno\nbezky, bezkovani, stopa, trate");
    foreach (['neexistujici', 'vzacnyvyraz', 'clanek', 'pujcovna', 'lyze bezky servis rodina zimni vybaveni'] as $q) {
        foreach ([6 => 'suggest', 40 => 'results'] as $limit => $label) {
            $service = new SearchService($db, null, $synonyms);
            $start   = microtime(true);
            $found   = $label === 'suggest' && method_exists($service, 'suggest') ? $service->suggest($q, $limit) : $service->search($q, $limit);
            printf("%-8s %-40s %6.0f ms, %d items\n", $label, $q, 1000 * (microtime(true) - $start), count($found['items']));
        }
    }
} finally {
    $delete();
}
