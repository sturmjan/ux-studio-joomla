<?php

namespace Ux1\UxStudio\Modules\IconLibraries;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Ux1\UxStudio\Core\ApiException;
use Ux1\UxStudio\Core\Http;
use Ux1\UxStudio\Core\SvgSanitizer;

\defined('_JEXEC') or die;

/**
 * The icons this site uses: downloaded one by one, verified against the checksum of the catalogue and kept in
 * #__uxstudio_icons. Visitors never trigger a download: an icon is fetched only when a signed-in user picks it or
 * saves content that uses it.
 */
final class IconStore
{
    public const MAX = 300;

    private const MAX_SVG = 200000;

    private const ATTRS = ['fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin'];

    /** @var array<string,array<string,mixed>|null> */
    private array $cache = [];

    public function __construct(private DatabaseInterface $db)
    {
    }

    /** @return string[] */
    public function refs(): array
    {
        return $this->db->setQuery(
            $this->db->createQuery()->select($this->db->quoteName('ref'))->from($this->db->quoteName('#__uxstudio_icons'))->order($this->db->quoteName('ref'))
        )->loadColumn() ?: [];
    }

    /** @return array{vb:string,a:array<string,string>,i:string}|null */
    public function get(string $ref): ?array
    {
        if (!\array_key_exists($ref, $this->cache)) {
            $data = $this->db->setQuery(
                $this->db->createQuery()->select($this->db->quoteName('data'))->from($this->db->quoteName('#__uxstudio_icons'))
                    ->where($this->db->quoteName('ref') . ' = :ref')->bind(':ref', $ref)
            )->loadResult();
            $icon              = json_decode((string) $data, true);
            $this->cache[$ref] = isset($icon['vb'], $icon['i']) ? $icon : null;
        }

        return $this->cache[$ref];
    }

    /** Makes the icon available on the site. */
    public function add(string $ref): void
    {
        $source = Catalog::source($ref);
        if ($source === null) {
            throw new ApiException(Text::_('UXS_ICON_LIBRARIES_ERR_UNKNOWN'), 404, 'icon_unknown');
        }
        if ($this->get($ref) !== null) {
            return;
        }
        if (\count($this->refs()) >= self::MAX) {
            throw new ApiException(Text::_('UXS_ICON_LIBRARIES_ERR_LIMIT'), 409, 'icon_limit');
        }
        try {
            $response = (new Http())->get($source['url'], ['timeout' => 10, 'follow_redirects' => false, 'max_bytes' => self::MAX_SVG]);
        } catch (\Throwable $e) {
            $response = ['status' => 0, 'body' => ''];
        }
        if ($response['status'] !== 200) {
            throw new ApiException(Text::_('UXS_ICON_LIBRARIES_ERR_DOWNLOAD'), 502, 'icon_download');
        }
        if (!self::verify($response['body'], $source['hash'])) {
            throw new ApiException(Text::_('UXS_ICON_LIBRARIES_ERR_CHECKSUM'), 502, 'icon_checksum');
        }
        $icon = self::normalize($response['body']);
        if ($icon === null) {
            throw new ApiException(Text::_('UXS_ICON_LIBRARIES_ERR_INVALID'), 502, 'icon_invalid');
        }
        $data = (string) json_encode($icon, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $now  = Factory::getDate()->toSql();
        // "REPLACE" is not portable through the query builder: delete and insert.
        $this->delete($ref);
        $this->db->setQuery(
            $this->db->createQuery()->insert($this->db->quoteName('#__uxstudio_icons'))->columns($this->db->quoteName(['ref', 'data', 'created']))
                ->values(':ref, :data, :created')->bind(':ref', $ref)->bind(':data', $data)->bind(':created', $now)
        )->execute();
        $this->cache[$ref] = $icon;
    }

    public function delete(string $ref): void
    {
        $this->db->setQuery(
            $this->db->createQuery()->delete($this->db->quoteName('#__uxstudio_icons'))->where($this->db->quoteName('ref') . ' = :ref')->bind(':ref', $ref)
        )->execute();
        unset($this->cache[$ref]);
    }

    /** Does the content start the expected SHA-256 (base64)? */
    public static function verify(string $body, string $hash): bool
    {
        return \strlen($hash) >= 22 && str_starts_with(base64_encode(hash('sha256', $body, true)), $hash);
    }

    /**
     * Stored form of a library file (viewBox, drawing attributes, inner markup), null when anything outside the
     * allowlist is in it.
     *
     * @return array{vb:string,a:array<string,string>,i:string}|null
     */
    public static function normalize(string $svg): ?array
    {
        $clean = SvgSanitizer::sanitize($svg, self::MAX_SVG);
        if ($clean === '') {
            return null;
        }
        $dom = new \DOMDocument();
        if (!$dom->loadXML($clean, LIBXML_NONET)) {
            return null;
        }
        $root  = $dom->documentElement;
        $attrs = [];
        foreach (self::ATTRS as $name) {
            if ($root->hasAttribute($name)) {
                $attrs[$name] = $root->getAttribute($name);
            }
        }
        // Files without fill and stroke (Material, Simple Icons) would be black on every background.
        if (!isset($attrs['fill']) && !isset($attrs['stroke'])) {
            $attrs['fill'] = 'currentColor';
        }
        $inner = '';
        foreach ($root->childNodes as $child) {
            if ($child instanceof \DOMElement) {
                $inner .= $dom->saveXML($child);
            }
        }
        $viewBox = $root->getAttribute('viewBox');

        return $inner !== '' && preg_match('/^-?[\d.]+( -?[\d.]+){3}$/D', $viewBox) ? ['vb' => $viewBox, 'a' => $attrs, 'i' => $inner] : null;
    }
}
