<?php

namespace Ux1\UxStudio\Modules\IconLibraries;

use Joomla\CMS\Language\Transliterate;

\defined('_JEXEC') or die;

/**
 * A "library" is what the user chooses (Font Awesome), a "set" is one folder of SVG files in it (fa-solid). An icon is
 * addressed as "set:name". The name lists and checksums in data/ are built by the WordPress edition's bin/build-icon-index.mjs (copied here unchanged), so searching
 * needs no network and every downloaded file can be verified.
 */
final class Catalog {

    private const CDN = 'https://cdn.jsdelivr.net/npm/';

    private const LIBRARIES = array(
        'lucide'       => array( 'label' => 'Lucide', 'license' => 'ISC', 'sets' => array( 'lucide' ) ),
        'font-awesome' => array( 'label' => 'Font Awesome Free', 'license' => 'CC BY 4.0 / OFL / MIT', 'sets' => array( 'fa-solid', 'fa-regular', 'fa-brands' ) ),
        'simple'       => array( 'label' => 'Simple Icons', 'license' => 'CC0', 'sets' => array( 'simple' ) ),
        'tabler'       => array( 'label' => 'Tabler Icons', 'license' => 'MIT', 'sets' => array( 'tabler', 'tabler-filled' ) ),
        'bootstrap'    => array( 'label' => 'Bootstrap Icons', 'license' => 'MIT', 'sets' => array( 'bootstrap' ) ),
        'phosphor'     => array( 'label' => 'Phosphor', 'license' => 'MIT', 'sets' => array( 'phosphor', 'phosphor-fill' ) ),
        'material'     => array( 'label' => 'Material Symbols', 'license' => 'Apache 2.0', 'sets' => array( 'material' ) ),
    );

    /** Czech words for the English icon names (accents are removed from the query before the lookup). */
    private const WORDS = array(
        'dum' => array( 'house', 'home' ), 'domu' => array( 'house', 'home' ), 'telefon' => array( 'phone' ),
        'mobil' => array( 'phone', 'mobile', 'smartphone' ), 'email' => array( 'mail', 'envelope' ),
        'posta' => array( 'mail', 'envelope' ), 'obalka' => array( 'mail', 'envelope' ),
        'mapa' => array( 'map' ), 'poloha' => array( 'map-pin', 'location', 'geo' ), 'adresa' => array( 'map-pin', 'location' ),
        'hvezda' => array( 'star' ), 'srdce' => array( 'heart' ), 'uzivatel' => array( 'user', 'person' ),
        'osoba' => array( 'user', 'person' ), 'lide' => array( 'users', 'people' ), 'hledat' => array( 'search', 'magnif' ),
        'lupa' => array( 'search', 'magnif' ), 'kosik' => array( 'cart', 'basket' ), 'nakup' => array( 'cart', 'bag' ),
        'kalendar' => array( 'calendar' ), 'hodiny' => array( 'clock' ), 'cas' => array( 'clock' ),
        'zamek' => array( 'lock' ), 'klic' => array( 'key' ), 'nastaveni' => array( 'settings', 'gear' ),
        'sipka' => array( 'arrow', 'chevron', 'caret' ), 'fajfka' => array( 'check' ), 'krizek' => array( 'x', 'close', 'xmark' ),
        'stahnout' => array( 'download' ), 'nahrat' => array( 'upload' ), 'soubor' => array( 'file' ),
        'obrazek' => array( 'image', 'photo' ), 'foto' => array( 'camera', 'photo', 'image' ),
        'zvonek' => array( 'bell' ), 'informace' => array( 'info' ), 'otaznik' => array( 'question', 'help' ),
        'vykricnik' => array( 'exclamation', 'alert', 'warning' ), 'auto' => array( 'car' ),
        'parkovani' => array( 'parking', 'square-p' ), 'wifi' => array( 'wifi' ), 'postel' => array( 'bed' ),
        'jidlo' => array( 'utensils', 'food', 'restaurant' ), 'kava' => array( 'coffee', 'cup' ), 'pivo' => array( 'beer' ),
        'bazen' => array( 'pool', 'swim', 'waves' ), 'pes' => array( 'dog', 'paw' ), 'kolo' => array( 'bike', 'bicycle' ),
        'strom' => array( 'tree' ), 'slunce' => array( 'sun' ), 'snih' => array( 'snow' ), 'darek' => array( 'gift' ),
        'penize' => array( 'money', 'banknote', 'coin' ), 'karta' => array( 'card' ), 'web' => array( 'globe' ),
    );

    /** @var array<string, array> Decoded index per set. */
    private static array $index = array();

    /**
     * @return array<string, array{label:string,license:string,sets:string[]}>
     */
    public static function libraries(): array {
        return self::LIBRARIES;
    }

    /**
     * Library a set belongs to ('' = unknown set).
     *
     * @param string $set Set id.
     */
    public static function library_of( string $set ): string {
        foreach ( self::LIBRARIES as $id => $library ) {
            if ( in_array( $set, $library['sets'], true ) ) {
                return $id;
            }
        }
        return '';
    }

    /**
     * Split "set:name" ('' parts when the reference is not well formed).
     *
     * @param string $ref Icon reference.
     * @return array{0:string,1:string}
     */
    public static function parse( string $ref ): array {
        if ( ! preg_match( '/^([a-z-]{1,20}):([a-z0-9_-]{1,80})$/D', $ref, $m ) ) {
            return array( '', '' );
        }
        return array( $m[1], $m[2] );
    }

    /**
     * Does the reference name an icon that really exists?
     *
     * @param string $ref Icon reference.
     */
    public static function has( string $ref ): bool {
        list( $set, $name ) = self::parse( $ref );
        return '' !== $set && isset( self::index( $set )['icons'][ $name ] );
    }

    /**
     * Download address and expected checksum of one icon, or null.
     *
     * @param string $ref Icon reference.
     * @return array{url:string,hash:string}|null
     */
    public static function source( string $ref ): ?array {
        list( $set, $name ) = self::parse( $ref );
        if ( ! self::has( $ref ) ) {
            return null;
        }
        $index = self::index( $set );
        return array(
            'url'  => self::CDN . $index['package'] . '@' . $index['version'] . '/' . $index['dir'] . $name . $index['suffix'] . '.svg',
            'hash' => (string) $index['icons'][ $name ],
        );
    }

    /**
     * Stylesheet + fonts of a library for the "whole library" mode, or null when it has none.
     *
     * @param string $library Library id.
     * @return array{package:string,version:string,css:string,files:array<int,array{path:string,hash:string,size:int}>}|null
     */
    public static function full( string $library ): ?array {
        $all = self::read( 'full' );
        return isset( $all[ $library ] ) ? $all[ $library ] : null;
    }

    /**
     * CDN address of a file of a whole library.
     *
     * @param array  $full Entry of full().
     * @param string $path File path inside the package.
     */
    public static function cdn_url( array $full, string $path ): string {
        return self::CDN . $full['package'] . '@' . $full['version'] . '/' . $path;
    }

    /**
     * Icons matching every word of the query, best matches first.
     *
     * @param string $query   Search words (English or common Czech).
     * @param string $library Library id, '' = all.
     * @param int    $limit   Page size.
     * @param int    $offset  First result.
     * @return array{total:int,items:array<int,array{ref:string,name:string,library:string,url:string}>}
     */
    public static function search( string $query, string $library = '', int $limit = 60, int $offset = 0 ): array {
        $query = strtolower( trim( Transliterate::utf8_latin_to_ascii( $query ) ) );
        $words = array_slice( preg_split( '/\s+/', $query, -1, PREG_SPLIT_NO_EMPTY ), 0, 5 );
        $sets  = array();
        foreach ( self::LIBRARIES as $id => $data ) {
            if ( '' === $library || $library === $id ) {
                $sets = array_merge( $sets, $data['sets'] );
            }
        }

        $found = array();
        foreach ( $sets as $order => $set ) {
            foreach ( array_keys( self::index( $set )['icons'] ?? array() ) as $name ) {
                $name  = (string) $name;
                $score = self::score( $name, $words );
                if ( null !== $score ) {
                    $found[] = array( $score, strlen( $name ), $order, $set, $name );
                }
            }
        }
        sort( $found );

        $items = array();
        foreach ( array_slice( $found, max( 0, $offset ), max( 1, min( 120, $limit ) ) ) as $row ) {
            $ref     = $row[3] . ':' . $row[4];
            $items[] = array(
                'ref'     => $ref,
                'name'    => $row[4],
                'library' => self::library_of( $row[3] ),
                'url'     => self::source( $ref )['url'],
            );
        }
        return array( 'total' => count( $found ), 'items' => $items );
    }

    /**
     * 0 = exact name, 1 = a whole part of the name, 2 = contained; null = one of the words does not match.
     *
     * @param string   $name  Icon name.
     * @param string[] $words Query words.
     */
    private static function score( string $name, array $words ): ?int {
        $total = 0;
        $parts = '-' . str_replace( '_', '-', $name ) . '-';
        foreach ( $words as $word ) {
            $best = null;
            foreach ( self::WORDS[ $word ] ?? array( $word ) as $term ) {
                if ( $name === $term ) {
                    $best = 0;
                    break;
                }
                if ( false !== strpos( $parts, '-' . $term . '-' ) ) {
                    $best = null === $best ? 1 : min( $best, 1 );
                } elseif ( strlen( $term ) > 2 && false !== strpos( $name, $term ) ) {
                    $best = null === $best ? 2 : $best;
                }
            }
            if ( null === $best ) {
                return null;
            }
            $total += $best;
        }
        return $total;
    }

    /**
     * @param string $set Set id.
     */
    private static function index( string $set ): array {
        return '' === self::library_of( $set ) ? array() : self::read( $set );
    }

    /**
     * @param string $file File in data/ without extension (only fixed names reach this).
     */
    private static function read( string $file ): array {
        if ( ! isset( self::$index[ $file ] ) ) {
            $path = __DIR__ . '/data/' . $file . '.json';
            $data = is_readable( $path ) ? json_decode( (string) file_get_contents( $path ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
            self::$index[ $file ] = is_array( $data ) ? $data : array();
        }
        return self::$index[ $file ];
    }
}
