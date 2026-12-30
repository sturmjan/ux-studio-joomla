<?php

namespace Ux1\UxStudio\Modules\Seo;

use Joomla\CMS\Application\CMSWebApplicationInterface;
use Joomla\CMS\Document\HtmlDocument;
use Joomla\CMS\Uri\Uri;

\defined('_JEXEC') or die;

/**
 * One JSON-LD @graph. It never repeats what Joomla already prints: with the graph of plg_system_schemaorg on the page
 * only a missing BreadcrumbList is added, and the breadcrumbs module's own list is respected too.
 */
final class Schema
{
    public function __construct(private Config $config)
    {
    }

    public function add(HtmlDocument $doc, CMSWebApplicationInterface $app, Page $page, Resolver $resolver): void
    {
        $registry = $doc->getWebAssetManager()->getRegistry();
        $core     = $registry->exists('script', 'inline.schemaorg');
        $crumbs   = $registry->exists('script', 'inline.breadcrumbs-schemaorg') || $registry->exists('script', 'inline.mod_breadcrumbs-schemaorg');
        $url      = $resolver->canonical();
        if ($url === '') {
            return;
        }
        $pathway = [];
        foreach ($app->getPathway()->getPathway() as $item) {
            $link      = (string) ($item->link ?? '');
            $pathway[] = ['name' => Variables::plain((string) $item->name), 'url' => $link !== '' ? Urls::route($link) : ''];
        }
        $graph = $this->graph($page, $resolver, $url, $crumbs ? [] : $pathway, $core, (string) $app->get('sitename'), Uri::root(), (string) $app->getLanguage()->getTag());
        if (!$graph) {
            return;
        }
        $doc->getWebAssetManager()->addInlineScript(
            self::encode(['@context' => 'https://schema.org', '@graph' => $graph]),
            ['name' => 'inline.uxstudio-seo-schema'],
            ['type' => 'application/ld+json', 'class' => 'uxstudio-schema']
        );
    }

    public static function encode(array $data): string
    {
        return (string) json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * @param array<int,array{name:string,url:string}> $pathway
     * @param bool $core Joomla's schema.org plugin already printed Organization, WebSite and WebPage
     *
     * @return array<int,array<string,mixed>>
     */
    public function graph(Page $page, Resolver $resolver, string $url, array $pathway, bool $core, string $siteName, string $home, string $language): array
    {
        $graph = [];
        $list  = [];
        if ($pathway && $page->kind !== 'home') {
            $items = array_merge([['name' => $siteName, 'url' => $home]], $pathway);
            foreach ($items as $i => $item) {
                $entry = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $item['name']];
                $link  = $i === \count($items) - 1 ? $url : $item['url'];
                if ($link !== '') {
                    $entry['item'] = $link;
                }
                $list[] = $entry;
            }
        }
        if ($list) {
            $graph[] = ['@type' => 'BreadcrumbList', '@id' => $url . '#breadcrumb', 'itemListElement' => $list];
        }
        if ($core) {
            return $graph;
        }

        $person = $this->config->get('entity_type', 'organization') === 'person';
        $type   = !$person && $this->config->get('business_type') !== '' ? (string) preg_replace('/[^A-Za-z]/', '', (string) $this->config->get('business_type')) : ($person ? 'Person' : 'Organization');
        $entityId = $home . ($person ? '#person' : '#organization');
        $entity = ['@type' => $type ?: 'Organization', '@id' => $entityId, 'name' => (string) ($this->config->get('entity_name') ?: $siteName), 'url' => (string) ($this->config->get('entity_url') ?: $home)];
        $logo   = Images::parse((string) $this->config->get('entity_logo'));
        if ($logo) {
            $entity[$person ? 'image' : 'logo'] = array_filter(['@type' => 'ImageObject', '@id' => $home . '#logo', 'url' => $logo['url'], 'width' => $logo['width'], 'height' => $logo['height']]);
        }
        foreach (['email' => 'entity_email', 'telephone' => 'entity_phone'] as $key => $setting) {
            if ($this->config->get($setting) !== '') {
                $entity[$key] = (string) $this->config->get($setting);
            }
        }
        $address = array_filter([
            'streetAddress' => (string) $this->config->get('street'), 'addressLocality' => (string) $this->config->get('city'),
            'addressRegion' => (string) $this->config->get('region'), 'postalCode' => (string) $this->config->get('zip'),
            'addressCountry' => (string) $this->config->get('country'),
        ], 'strlen');
        if ($address) {
            $entity['address'] = ['@type' => 'PostalAddress'] + $address;
        }
        if ($type !== 'Organization' && !$person) {
            if (is_numeric($this->config->get('lat')) && is_numeric($this->config->get('lng'))) {
                $entity['geo'] = ['@type' => 'GeoCoordinates', 'latitude' => (float) $this->config->get('lat'), 'longitude' => (float) $this->config->get('lng')];
            }
            if ($this->config->get('price_range') !== '') {
                $entity['priceRange'] = (string) $this->config->get('price_range');
            }
        }
        $profiles = array_values(array_filter(array_map([Clean::class, 'url'], preg_split('/\s+/', (string) $this->config->get('profiles')) ?: [])));
        if ($profiles) {
            $entity['sameAs'] = $profiles;
        }
        $graph[] = $entity;
        $graph[] = ['@type' => 'WebSite', '@id' => $home . '#website', 'url' => $home, 'name' => $siteName, 'publisher' => ['@id' => $entityId], 'inLanguage' => $language];

        $webPage = [
            '@type' => $page->kind === 'category' ? 'CollectionPage' : ($page->kind === 'search' ? 'SearchResultsPage' : 'WebPage'),
            '@id' => $url . '#webpage', 'url' => $url, 'name' => $resolver->title(), 'isPartOf' => ['@id' => $home . '#website'], 'inLanguage' => $language,
        ];
        if ($resolver->description() !== '') {
            $webPage['description'] = $resolver->description();
        }
        if ($list) {
            $webPage['breadcrumb'] = ['@id' => $url . '#breadcrumb'];
        }
        $image = $resolver->image();
        if ($image) {
            $graph[] = array_filter(['@type' => 'ImageObject', '@id' => $url . '#primaryimage', 'url' => $image['url'], 'width' => $image['width'], 'height' => $image['height']]);
            $webPage['primaryImageOfPage'] = ['@id' => $url . '#primaryimage'];
        }
        $graph[] = $webPage;

        if ($page->kind === 'article') {
            $article = [
                '@type' => 'BlogPosting', '@id' => $url . '#article', 'headline' => mb_substr($page->title, 0, 110),
                'mainEntityOfPage' => ['@id' => $url . '#webpage'], 'publisher' => ['@id' => $entityId], 'inLanguage' => $language,
            ];
            foreach (['datePublished' => $page->created, 'dateModified' => $page->modified ?: $page->created] as $key => $date) {
                if ($date !== '' && !str_starts_with($date, '0000')) {
                    $article[$key] = str_replace(' ', 'T', $date) . '+00:00';
                }
            }
            // Without the owner's consent the article names the organization or person of the site, not its author.
            $article['author'] = $this->config->authorPublic() && $page->author !== ''
                ? ['@type' => 'Person', 'name' => $page->author]
                : ['@id' => $entityId];
            if ($image) {
                $article['image'] = ['@id' => $url . '#primaryimage'];
            }
            $graph[] = $article;
        }

        return $graph;
    }
}
