<?php
/**
 * Test data of tests/e2e/ai-search.mjs on a local site:  php ai-search-fixture.php <site root> setup|cleanup
 * Everything it creates has "uxsais" in the alias (module: in the note), cleanup removes exactly that.
 */
if (PHP_SAPI !== 'cli' || $argc < 3) {
    exit(1);
}
\define('_JEXEC', 1);
\define('JPATH_BASE', rtrim($argv[1], '/\\'));
$_SERVER += ['HTTP_HOST' => 'localhost', 'REQUEST_URI' => '/'];
require JPATH_BASE . '/includes/defines.php';
require JPATH_BASE . '/includes/framework.php';

use Joomla\CMS\Factory;
use Joomla\CMS\Table\Category;
use Joomla\CMS\Table\Content;
use Joomla\CMS\Table\Menu;
use Joomla\CMS\Table\Module;
use Joomla\Database\DatabaseInterface;

$container = Factory::getContainer();
$container->alias('session.cli', 'session.cli')->alias('session', 'session.cli')->alias(\Joomla\Session\SessionInterface::class, 'session.cli');
Factory::$application = $container->get(\Joomla\CMS\Application\ConsoleApplication::class);
$db = $container->get(DatabaseInterface::class);

$run = static function (string $sql) use ($db) {
    return $db->setQuery($sql)->execute();
};
$ids = static function (string $table) use ($db): array {
    return $db->setQuery("SELECT id FROM $table WHERE " . ($table === '#__modules' ? 'note' : 'alias') . " LIKE '%uxsais%'" . ($table === '#__categories' || $table === '#__menu' ? ' ORDER BY lft DESC' : ''))->loadColumn();
};

$cleanup = static function () use ($db, $run, $ids): void {
    foreach ($ids('#__content') as $id) {
        (new Content($db))->delete($id);
        $run('DELETE FROM #__workflow_associations WHERE item_id = ' . (int) $id);
        $run('DELETE FROM #__content_frontpage WHERE content_id = ' . (int) $id);
    }
    // Table\Nested::delete() refuses categories here without saying why: delete the rows and rebuild the trees.
    foreach ([['#__categories', Category::class, "com_content.category."], ['#__menu', Menu::class, '']] as [$table, $class, $asset]) {
        foreach ($ids($table) as $id) {
            $run("DELETE FROM $table WHERE id = " . (int) $id);
            if ($asset !== '') {
                $run('DELETE FROM #__assets WHERE name = ' . $db->quote($asset . (int) $id));
            }
        }
        (new $class($db))->rebuild();
    }
    foreach ($ids('#__modules') as $id) {
        (new Module($db))->delete($id);
        $run('DELETE FROM #__modules_menu WHERE moduleid = ' . (int) $id);
    }
};

$save = static function (object $table, array $data): int {
    if (!$table->bind($data) || !$table->check() || !$table->store()) {
        throw new RuntimeException(get_class($table) . ': ' . $table->getError());
    }

    return (int) $table->id;
};

$cleanup();
if ($argv[2] !== 'setup') {
    exit(0);
}

$category = static function (string $alias, string $title, int $parent = 1, int $published = 1, int $access = 1) use ($db, $save): int {
    $table = new Category($db);
    $table->setLocation($parent, 'last-child');
    $id = $save($table, ['extension' => 'com_content', 'title' => $title, 'alias' => 'uxsais-' . $alias, 'published' => $published, 'access' => $access,
        'parent_id' => $parent, 'language' => '*', 'params' => '{}', 'metadata' => '{}', 'description' => '', 'metadesc' => '', 'metakey' => '']);
    $table->rebuildPath($id);

    return $id;
};
$visible = $category('visible', 'Uxsais Visible');
$second  = $category('second', 'Uxsais Second');
$off     = $category('off', 'Uxsais Off', 1, 0);
$members = $category('members', 'Uxsais Members', 1, 1, 2);
$offKid  = $category('off-kid', 'Uxsais Off Kid', $off);
$memKid  = $category('members-kid', 'Uxsais Members Kid', $members);

$n = 0;
$article = static function (string $key, string $title, int $catid, string $intro, array $extra = []) use ($db, $run, $save, &$n): int {
    $id = $save(new Content($db), $extra + ['title' => $title, 'alias' => 'uxsais-' . $key, 'catid' => $catid, 'introtext' => $intro, 'fulltext' => '', 'state' => 1,
        'access' => 1, 'language' => '*', 'created' => gmdate('Y-m-d H:i:s', time() - 3600 + $n++), 'created_by' => 0, 'images' => '{}', 'urls' => '{}',
        'attribs' => '{}', 'metadata' => '{}', 'metadesc' => '', 'metakey' => '', 'publish_up' => null, 'publish_down' => null]);
    $run('INSERT INTO #__workflow_associations (item_id, stage_id, extension) VALUES (' . $id . ", 1, 'com_content.article')");

    return $id;
};

// Visible to everybody.
$article('title', 'Fialkomat overview uxsais', $visible, '<p>Plain introduction of the machine.</p>', ['images' => json_encode(['image_intro' => 'images/joomla_black.png'])]);
$article('body', 'Pumps', $second, '<p>Nothing here.</p>', ['fulltext' => '<p>The fialkomat is described far down.</p>']);
$article('accent', 'Půjčovna běžek', $visible, '<p>Zapůjčíme běžky i hůlky.</p>');
$article('xss', 'Fialkomat <img src=x onerror=alert(1)>', $visible, '<p>&lt;script&gt;alert(2)&lt;/script&gt; fialkomat</p>');
// Never visible: each has its own marker word as well as the common one.
$future = gmdate('Y-m-d H:i:s', time() + 86400);
$past   = gmdate('Y-m-d H:i:s', time() - 86400);
$article('unpublished', 'Fialkomat tajemstvi1', $visible, 'x', ['state' => 0]);
$article('archived', 'Fialkomat tajemstvi2', $visible, 'x', ['state' => 2]);
$article('trashed', 'Fialkomat tajemstvi3', $visible, 'x', ['state' => -2]);
$article('scheduled', 'Fialkomat tajemstvi4', $visible, 'x', ['publish_up' => $future]);
$article('expired', 'Fialkomat tajemstvi5', $visible, 'x', ['publish_down' => $past]);
$article('registered', 'Fialkomat tajemstvi6', $visible, 'x', ['access' => 2]);
$article('cat-off', 'Fialkomat tajemstvi7', $off, 'x');
$article('cat-members', 'Fialkomat tajemstvi8', $members, 'x');
$article('cat-off-kid', 'Fialkomat tajemstvi9', $offKid, 'x');
$article('cat-members-kid', 'Fialkomat tajemstvi10', $memKid, 'x');
// Visible articles with words that are not part of their visible text.
$article('markup', 'Markup only', $visible, '<p class="skrytatrida"><!-- skrytykomentar --><a href="http://example.com/skrytaadresa">link</a></p>'
    . '<p>{restrict}skrytyobsah{/restrict}</p><p>{loadposition skrytapozice}</p><p>[members]skrytyclen[/members]</p>');
// Plugin syntax in a title; two equally good hits where only the older one also holds the second word in hidden text.
$article('plugin', 'Plugintitul {loadmodule mod_login}', $second, 'x');
$article('older', 'Starsi clanek', $second, '<p>poradnik</p><p>{restrict}tajneslovo{/restrict}</p>');
$article('newer', 'Novejsi clanek', $second, '<p>poradnik</p>');
// Czech only.
$article('czech', 'Fialkomat cesky', $visible, 'x', ['language' => 'cs-CZ']);
// Pages that embed the search.
$results = $article('results', 'Uxsais results page', $visible, '<p>{uxssearchresults layout=cards}</p><pre>{uxssearch}</pre><p><a title="{uxssearch}">attr</a></p>');
$designs = $article('designs', 'Uxsais designs', $visible, '<p>{uxssearch design=pill placeholder="Najdi &amp; uvidis"}</p><p>{uxssearch&nbsp;design=overlay}</p><p>{uxssearch design="hero"}</p>');

$component = (int) $db->setQuery("SELECT extension_id FROM #__extensions WHERE type = 'component' AND element = 'com_content'")->loadResult();
$item = static function (string $alias, int $article) use ($db, $save, $component): int {
    $table = new Menu($db);
    $table->setLocation(1, 'last-child');
    $id = $save($table, ['menutype' => 'mainmenu', 'title' => $alias, 'alias' => $alias, 'path' => $alias, 'link' => 'index.php?option=com_content&view=article&id=' . $article,
        'type' => 'component', 'component_id' => $component, 'published' => 1, 'access' => 1, 'language' => '*', 'client_id' => 0, 'parent_id' => 1, 'params' => '{}', 'img' => '']);
    $table->rebuildPath($id);

    return $id;
};
$menu    = $item('uxsais-results', $results);
$designM = $item('uxsais-designs', $designs);

// A header field on every page, next to the results block.
$module = new Module($db);
$save($module, ['title' => 'Uxsais header search', 'note' => 'uxsais', 'module' => 'mod_uxstudio_search', 'position' => 'search', 'published' => 1, 'access' => 1,
    'showtitle' => 0, 'language' => '*', 'client_id' => 0, 'params' => json_encode(['display' => 'field', 'design' => 'command'])]);
$run('INSERT INTO #__modules_menu (moduleid, menuid) VALUES (' . (int) $module->id . ', 0)');

echo json_encode(['menu' => $menu, 'designs' => $designM]);
