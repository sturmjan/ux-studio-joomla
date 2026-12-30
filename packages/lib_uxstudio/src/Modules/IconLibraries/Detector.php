<?php

namespace Ux1\UxStudio\Modules\IconLibraries;

use Joomla\CMS\Uri\Uri;
use Ux1\UxStudio\Core\ModuleContext;

\defined('_JEXEC') or die;

/**
 * Finds icon libraries the site already loads, by reading its rendered pages (optimisation extensions merge
 * stylesheets, so the list of assets alone is not enough). One page per call. Never runs for a visitor; anything a
 * script adds in the browser cannot be seen.
 */
final class Detector
{
    /** Query parameter that keeps our own library stylesheets out of the scanned page. */
    public const PARAM = 'uxs_icon_scan';

    private const MAX_CSS      = 3145728;
    private const PAGE_TIMEOUT = 25;
    private const JOB_TTL      = 3600;

    private const CSS_SIGNATURES = [
        'font-awesome' => '/font-family\s*:\s*["\']?(?:Font ?Awesome ?(\d)?|FontAwesome\b)/i',
        'lucide'       => '/font-family\s*:\s*["\']?lucide\b/i',
        'tabler'       => '/font-family\s*:\s*["\']?tabler-icons\b/i',
        'bootstrap'    => '/font-family\s*:\s*["\']?bootstrap-icons\b/i',
        'phosphor'     => '/font-family\s*:\s*["\']?Phosphor\b/i',
        'material'     => '/font-family\s*:\s*["\']?Material (?:Icons|Symbols)\b/i',
    ];

    private const URL_SIGNATURES = [
        'font-awesome' => '#font-?awesome|fontawesome\.com#i',
        'lucide'       => '#/lucide[^/]*(\.min)?\.(js|css)\b|/npm/lucide#i',
        'tabler'       => '#tabler-icons|@tabler/icons#i',
        'bootstrap'    => '#bootstrap-icons#i',
        'phosphor'     => '#phosphor-icons#i',
        'material'     => '#family=Material(\+|%20)(Icons|Symbols)|material-(icons|symbols)#i',
        'simple'       => '#simple-icons#i',
    ];

    public function __construct(private ModuleContext $ctx)
    {
    }

    /**
     * Reads the next page of the running scan; $restart begins a new one. The last result stays until it is finished.
     *
     * @return array{done:bool,checked:int,total:int}
     */
    public function step(bool $restart = false): array
    {
        $store = $this->ctx->store();
        $job   = $restart ? null : $store->get('scan_job');
        if (!\is_array($job) || empty($job['queue'])) {
            $urls = $this->targets();
            $job  = ['total' => \count($urls), 'queue' => $urls, 'pages' => [], 'found' => []];
        }
        $url = array_shift($job['queue']);
        if ($url !== null) {
            $html           = $this->fetch((string) $url);
            $job['pages'][] = ['url' => $url, 'ok' => $html !== null];
            if ($html !== null) {
                $job['found'] = $this->merge((array) $job['found'], $this->analyze($html, [$this, 'readLocalCss']), (string) $url);
            }
        }
        $result = ['done' => !$job['queue'], 'checked' => \count($job['pages']), 'total' => (int) $job['total']];
        if ($job['queue']) {
            $store->set('scan_job', $job, self::JOB_TTL);
        } else {
            $found = array_map(static fn (array $entry): array => array_map('array_values', $entry), (array) $job['found']);
            ksort($found);
            $store->set('scan', ['time' => time(), 'pages' => $job['pages'], 'found' => $found]);
            $store->delete('scan_job');
        }

        return $result;
    }

    /**
     * Address of this site that may be requested: live_site, otherwise the one an authenticated administrator scanned
     * from. Never the Host header of an arbitrary request - the fetch is allowed to reach private addresses.
     */
    public function base(): string
    {
        $live = trim((string) $this->ctx->app()->get('live_site', ''));
        $base = $live !== '' ? $live : (string) $this->ctx->store()->get('root', '');

        return $base === '' ? '' : rtrim($base, '/') . '/';
    }

    /** Only for the administrator API (logged in, CSRF token checked). */
    public function rememberRoot(): void
    {
        if (trim((string) $this->ctx->app()->get('live_site', '')) === '') {
            $this->ctx->store()->set('root', Uri::root());
        }
    }

    /** @return array{time:int,pages:array<int,array{url:string,ok:bool}>,found:array<string,array<string,string[]>>}|null */
    public function last(): ?array
    {
        $scan = $this->ctx->store()->get('scan');

        return \is_array($scan) && isset($scan['found']) ? $scan : null;
    }

    /** Did at least one page load? Without that "nothing found" means nothing. */
    public static function readable(array $scan): bool
    {
        return (bool) array_filter((array) ($scan['pages'] ?? []), static fn ($page): bool => !empty($page['ok']));
    }

    /**
     * Icon libraries in one page.
     *
     * @param callable $readCss fn(string $url): string - content of a stylesheet of this site, '' otherwise
     * @return array<int,array{library:string,version:string,source:string}>
     */
    public function analyze(string $html, callable $readCss): array
    {
        $hits = [];
        $add  = static function (string $library, string $version, string $source) use (&$hits): void {
            $key = $library . '|' . $source;
            if (!isset($hits[$key]) || $hits[$key]['version'] === '') {
                $hits[$key] = ['library' => $library, 'version' => $version, 'source' => $source];
            }
        };
        $css = static function (string $text, string $source) use ($add): void {
            foreach (self::CSS_SIGNATURES as $library => $pattern) {
                if (preg_match_all($pattern, $text, $m)) {
                    // Font Awesome 5 and newer keep the old "FontAwesome" name as an alias; the number wins.
                    $numbers = $library === 'font-awesome' ? array_filter($m[1] ?? []) : [];
                    $add($library, $library === 'font-awesome' ? (string) ($numbers ? max($numbers) : '4') : '', $source);
                }
            }
        };

        $urls = [];
        if (preg_match_all('#<(?:link|script)\b[^>]*>#i', $html, $tags)) {
            foreach ($tags[0] as $tag) {
                // Our own output is marked and must not count.
                if (stripos($tag, 'uxstudio-icons') !== false || stripos($tag, 'data-uxs-icons') !== false) {
                    continue;
                }
                if (preg_match('#\s(?:data-)?(?:href|src)\s*=\s*(["\'])(.*?)\1#i', $tag, $m)) {
                    $url = html_entity_decode($m[2], ENT_QUOTES);
                    if (preg_match('#\.(css|js)(\?|$)|/css\d?\?|fontawesome\.com#i', $url)) {
                        $urls[$url] = true;
                    }
                }
            }
        }
        foreach (array_keys($urls) as $url) {
            $source = $this->owner((string) $url);
            foreach (self::URL_SIGNATURES as $library => $pattern) {
                if (preg_match($pattern, (string) $url)) {
                    $add($library, '', $source);
                }
            }
            if (preg_match('#\.css(\?|$)#i', (string) $url)) {
                $css((string) $readCss((string) $url), $source);
            }
        }
        if (preg_match_all('#<style\b[^>]*>(.*?)</style>#is', $html, $styles)) {
            $css(implode("\n", $styles[1]), 'inline');
        }

        return array_values($hits);
    }

    /** Who ships a file: "template:cassiopeia", "extension:com_x", "core", "cache", "site" or the foreign host. */
    public function owner(string $url): string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        if ($host !== '' && strcasecmp($host, (string) parse_url($this->base(), PHP_URL_HOST)) !== 0) {
            return $host;
        }
        if (preg_match('#/(?:media/)?templates/(?:site/|administrator/)?([^/?]+)/#i', $url, $m)) {
            return 'template:' . $m[1];
        }
        if (preg_match('#/media/cache/|/cache/#i', $url)) {
            return 'cache';
        }
        if (preg_match('#/(?:media|components|modules|plugins)/((?:com|mod|plg)_[^/?]+)/#i', $url, $m)) {
            return 'extension:' . $m[1];
        }

        return preg_match('#/media/(?:system|vendor)/#i', $url) ? 'core' : 'site';
    }

    /** Content of a stylesheet that is a file of this installation; no network. */
    public function readLocalCss(string $url): string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $path = rawurldecode((string) parse_url($url, PHP_URL_PATH));
        $root = rtrim((string) parse_url($this->base(), PHP_URL_PATH), '/') . '/';
        if (($host !== '' && strcasecmp($host, (string) parse_url($this->base(), PHP_URL_HOST)) !== 0) || !str_starts_with($path, $root)
            || preg_match('#(^|[/\\\\])\.\.([/\\\\]|$)|\x00#', $path) || strtolower(substr($path, -4)) !== '.css') {
            return '';
        }
        $file = JPATH_ROOT . '/' . substr($path, \strlen($root));

        return is_file($file) && filesize($file) <= self::MAX_CSS ? (string) file_get_contents($file) : '';
    }

    /** @return array<string,array<string,array<string,string>>> */
    private function merge(array $found, array $hits, string $url): array
    {
        foreach ($hits as $hit) {
            $entry = $found[$hit['library']] ?? ['versions' => [], 'sources' => [], 'pages' => []];
            if ($hit['version'] !== '') {
                $entry['versions'][$hit['version']] = $hit['version'];
            }
            $entry['sources'][$hit['source']] = $hit['source'];
            $entry['pages'][$url]             = $url;
            $found[$hit['library']]           = $entry;
        }

        return $found;
    }

    /**
     * Home page, two public menu pages (a contact page first) and the newest article.
     *
     * @return string[]
     */
    private function targets(): array
    {
        $db   = $this->ctx->db();
        $base = $this->base();
        if ($base === '') {
            return [];
        }
        $urls  = [$base . 'index.php'];
        $menus = $db->setQuery(
            $db->createQuery()->select($db->quoteName(['id', 'link', 'alias']))->from($db->quoteName('#__menu'))
                ->where($db->quoteName('client_id') . ' = 0')->where($db->quoteName('published') . ' = 1')->where($db->quoteName('access') . ' = 1')
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'))->where($db->quoteName('home') . ' = 0')
                ->order('CASE WHEN ' . $db->quoteName('alias') . ' IN (' . $db->quote('kontakt') . ',' . $db->quote('kontakty') . ',' . $db->quote('contact') . ') THEN 0 ELSE 1 END, ' . $db->quoteName('lft'))
                ->setLimit(2)
        )->loadAssocList() ?: [];
        foreach ($menus as $menu) {
            $urls[] = $base . $menu['link'] . '&Itemid=' . (int) $menu['id'];
        }
        $article = $db->setQuery(
            $db->createQuery()->select($db->quoteName(['id', 'catid']))->from($db->quoteName('#__content'))
                ->where($db->quoteName('state') . ' = 1')->where($db->quoteName('access') . ' = 1')->order($db->quoteName('id') . ' DESC')->setLimit(1)
        )->loadAssoc();
        if ($article) {
            $urls[] = $base . 'index.php?option=com_content&view=article&id=' . (int) $article['id'] . '&catid=' . (int) $article['catid'];
        }

        return array_values(array_unique($urls));
    }

    /** Page markup as a visitor gets it, or null. Only this site is requested: redirects elsewhere are refused. */
    private function fetch(string $url): ?string
    {
        try {
            $response = $this->ctx->http()->get(
                $url . (str_contains($url, '?') ? '&' : '?') . self::PARAM . '=1',
                ['timeout' => self::PAGE_TIMEOUT, 'allow_private' => true, 'max_bytes' => self::MAX_CSS]
            );
        } catch (\Throwable $e) {
            return null;
        }

        return $response['status'] === 200 ? $response['body'] : null;
    }
}
