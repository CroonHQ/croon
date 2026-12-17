<?php

declare(strict_types=1);

namespace Acme\Icons;

use DOMCdataSection;
use DOMComment;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * Checks the markup of an icon. Sites may set it inline in their pages,
 * and an icon field holds the markup it is given, so whoever writes it
 * (a project manager saving the set, or an editor or agent writing a
 * record) must not be able to slip in anything that runs or loads. The
 * markup is parsed as XML, without the network or entities, and read
 * against an allow-list rather than searched for what is known to be
 * dangerous: one `<svg>` element of drawing and grouping elements only,
 * with their geometry and presentation attributes, and no value that
 * points outside the icon. What HTML would read otherwise than XML, a
 * namespace prefix or a CDATA section, is refused too, since sites inline
 * the markup as HTML. Anything else, however harmless, is refused.
 */
final readonly class Svg
{
    public const int MAX_LENGTH = 20_000;

    private const string SVG_NAMESPACE = 'http://www.w3.org/2000/svg';

    private const array ELEMENTS = [
        'svg', 'g', 'defs', 'title', 'desc',
        'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon',
        'linearGradient', 'radialGradient', 'stop', 'clipPath', 'mask',
    ];

    /** Elements whose text is kept: the icon's accessible name and description. */
    private const array TEXT = ['title', 'desc'];

    private const array ATTRIBUTES = [
        'id', 'class', 'role', 'aria-hidden', 'aria-label', 'focusable', 'version',
        'viewBox', 'preserveAspectRatio', 'width', 'height', 'transform',
        'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'fx', 'fy', 'd', 'points', 'pathLength',
        'fill', 'fill-opacity', 'fill-rule', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin',
        'stroke-miterlimit', 'stroke-dasharray', 'stroke-dashoffset', 'stroke-opacity', 'opacity', 'color',
        'clip-path', 'clip-rule', 'mask', 'vector-effect', 'shape-rendering',
        'offset', 'stop-color', 'stop-opacity', 'gradientUnits', 'gradientTransform', 'spreadMethod',
        'clipPathUnits', 'maskUnits', 'maskContentUnits',
    ];

    /**
     * Why `$svg` is not an icon (`too_long`, `not_svg`, `unsafe`), or null
     * when it is.
     */
    public static function problem(string $svg): ?string
    {
        $markup = trim($svg);

        if (strlen($markup) > self::MAX_LENGTH) {
            return 'too_long';
        }

        // A document type could declare entities; an icon never needs one.
        if (preg_match('/<!(DOCTYPE|ENTITY)/i', $markup) === 1) {
            return 'unsafe';
        }

        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $parsed = $markup !== '' && $document->loadXML($markup, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $root = $document->documentElement;

        if (! $parsed || $root === null || $root->localName !== 'svg' || $root->namespaceURI !== self::SVG_NAMESPACE) {
            return 'not_svg';
        }

        foreach ($document->childNodes as $node) {
            if ($node !== $root && ! $node instanceof DOMComment) {
                return 'unsafe';
            }
        }

        return self::isSafe($root) ? null : 'unsafe';
    }

    /** Whether `$element` and everything it holds are on the allow-list. */
    private static function isSafe(DOMElement $element): bool
    {
        // Unprefixed only: a browser reads an inlined `<s:svg>` as HTML, not SVG.
        if ($element->namespaceURI !== self::SVG_NAMESPACE || $element->prefix !== '' || ! in_array($element->localName, self::ELEMENTS, true)) {
            return false;
        }

        foreach ($element->attributes as $attribute) {
            if ($attribute->namespaceURI !== null
                || ! in_array($attribute->localName, self::ATTRIBUTES, true)
                || ! self::isSafeValue($attribute->value)) {
                return false;
            }
        }

        foreach ($element->childNodes as $child) {
            if (! self::isSafeChild($child, in_array($element->localName, self::TEXT, true))) {
                return false;
            }
        }

        return true;
    }

    private static function isSafeChild(DOMNode $child, bool $holdsText): bool
    {
        return match (true) {
            $child instanceof DOMElement => self::isSafe($child),
            $child instanceof DOMComment => true,
            // HTML reads a CDATA section as a comment that ends at its first `>`.
            $child instanceof DOMCdataSection => false,
            $child instanceof DOMText => $holdsText || trim($child->data) === '',
            default => false,
        };
    }

    /** Whether a value loads nothing: its only `url()` names an element of the icon. */
    private static function isSafeValue(string $value): bool
    {
        $compact = strtolower(preg_replace('/\s+/', '', $value) ?? '');

        if (preg_match('/[\\\\<]|javascript:|vbscript:|data:/', $compact) === 1) {
            return false;
        }

        $outside = preg_replace('/url\(#[a-z_][\w.:-]*\)/', '', $compact);

        return $outside !== null && ! str_contains($outside, 'url(');
    }
}
