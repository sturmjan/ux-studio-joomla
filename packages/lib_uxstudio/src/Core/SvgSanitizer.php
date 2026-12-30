<?php

namespace Ux1\UxStudio\Core;

\defined('_JEXEC') or die;

/**
 * Strict allowlist sanitizer for SVG that is printed inline (icons). Anything outside the allowed elements rejects the
 * whole file; disallowed attributes are removed. No scripts, no styles, no links, no external references, no DTD.
 */
final class SvgSanitizer
{
    private const SHAPE = ['fill', 'fill-rule', 'clip-rule', 'opacity', 'fill-opacity', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'transform'];

    private const ALLOWED = [
        'svg'      => ['viewbox', 'width', 'height'],
        'path'     => ['d'],
        'g'        => [],
        'circle'   => ['cx', 'cy', 'r'],
        'ellipse'  => ['cx', 'cy', 'rx', 'ry'],
        'rect'     => ['x', 'y', 'width', 'height', 'rx', 'ry'],
        'line'     => ['x1', 'y1', 'x2', 'y2'],
        'polyline' => ['points'],
        'polygon'  => ['points'],
    ];

    /** @return string the sanitized <svg> element, '' when the input cannot be used */
    public static function sanitize(string $raw, int $maxLength = 200000): string
    {
        $raw = trim($raw);
        if ($raw === '' || \strlen($raw) > $maxLength || !class_exists(\DOMDocument::class)) {
            return '';
        }
        // A doctype could define entities; an icon never needs one.
        if (stripos($raw, '<!DOCTYPE') !== false || stripos($raw, '<!ENTITY') !== false) {
            return '';
        }

        $dom      = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded   = $dom->loadXML($raw, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded || !$dom->documentElement || $dom->documentElement->nodeName !== 'svg') {
            return '';
        }

        // Licence comments, titles and descriptions are normal in library files: they are dropped.
        $xpath = new \DOMXPath($dom);
        foreach (iterator_to_array($xpath->query('//comment() | //*[local-name()="title" or local-name()="desc" or local-name()="metadata"]')) as $node) {
            $node->parentNode?->removeChild($node);
        }
        if (!self::clean($dom->documentElement)) {
            return '';
        }
        $out = $dom->saveXML($dom->documentElement);

        return \is_string($out) ? $out : '';
    }

    private static function clean(\DOMElement $element): bool
    {
        $tag = $element->nodeName;
        if (!isset(self::ALLOWED[$tag])) {
            return false;
        }
        $allowed = array_merge(self::ALLOWED[$tag], self::SHAPE);
        foreach (iterator_to_array($element->attributes) as $attribute) {
            $name  = strtolower($attribute->nodeName);
            $value = (string) $attribute->nodeValue;
            if (!\in_array($name, $allowed, true) || !preg_match('/^[A-Za-z0-9#.,()%+\-\s]*$/', $value) || stripos($value, 'url') !== false) {
                $element->removeAttributeNode($attribute);
            }
        }
        foreach (iterator_to_array($element->childNodes) as $child) {
            if ($child instanceof \DOMElement) {
                if (!self::clean($child)) {
                    return false;
                }
            } elseif ($child->nodeType === XML_TEXT_NODE && trim((string) $child->nodeValue) === '') {
                continue;
            } else {
                return false;
            }
        }

        return true;
    }
}
