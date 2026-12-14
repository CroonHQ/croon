<?php

declare(strict_types=1);

namespace Croon\Media;

use DOMDocument;
use DOMElement;
use DOMText;
use RuntimeException;

/**
 * Makes an uploaded SVG safe to store and serve. An SVG is a document: on
 * its own address, a browser runs its scripts and follows its links, so the
 * library keeps only what draws. The file is parsed as XML without the
 * network, without loading a DTD or substituting entities, and refused
 * (`UnreadableFile`) when it is not well formed, declares entities or a
 * document type with an internal subset (which could read files or expand
 * without end), or declares an encoding that is not ASCII-compatible. A
 * document type without one, as editors such as Illustrator write, is
 * never read and is left out. A new document is then written from an
 * allow-list:
 *
 * - drawing, text, grouping (`switch` too, where Illustrator puts its
 *   artwork), gradient, pattern, clipping, mask, marker, and filter
 *   elements, with their geometry and presentation attributes; a link
 *   (`a`) goes, but what it holds stays; anything else goes with what it
 *   holds: `script`, `foreignObject`, embedded pictures (`image`, raster
 *   or not), animations (which can change a link to a script),
 *   `metadata`, and elements of other namespaces, such as an editor's;
 * - no event handlers (`on*`) or attributes of other namespaces, but
 *   `xml:space` and `xlink:href`;
 * - links (`href`, `xlink:href`) only to an element of the same document
 *   (`#id`), never to a file, a page, a `javascript:` or `data:` address;
 * - values and style sheets that load nothing: every `url()` names an
 *   element of the document, and `@import`, escapes, `javascript:`,
 *   `data:`, and functions that fetch images are refused;
 * - text only where SVG shows it (`text`, `tspan`, `textPath`, `title`,
 *   `desc`) and in style sheets; comments and processing instructions go.
 *
 * A file left with nothing to draw is refused. This is the defence that
 * counts; where the web server sends headers (`media/.htaccess` with
 * `mod_headers`, the nginx rules, `index.php`), SVG also comes with a
 * policy that runs and loads nothing, a second layer should a mistake slip
 * through here.
 */
final readonly class SvgSanitizer
{
    public const string MIME = 'image/svg+xml';

    /** Largest SVG accepted, in bytes: it is read whole into memory to be parsed. */
    public const int MAX_BYTES = 5_242_880;

    private const string SVG = 'http://www.w3.org/2000/svg';

    private const string XLINK = 'http://www.w3.org/1999/xlink';

    private const string XML = 'http://www.w3.org/XML/1998/namespace';

    /** Encodings whose bytes for `<!DOCTYPE` are those of ASCII, so the check before parsing sees them. */
    private const array ENCODINGS = ['utf-8', 'us-ascii', 'iso-8859-1', 'windows-1252'];

    /** @var list<string> */
    private const array ELEMENTS = [
        'svg', 'g', 'switch', 'defs', 'symbol', 'use', 'title', 'desc', 'style',
        'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon',
        'text', 'tspan', 'textPath',
        'linearGradient', 'radialGradient', 'stop', 'pattern', 'clipPath', 'mask', 'marker',
        'filter', 'feBlend', 'feColorMatrix', 'feComponentTransfer', 'feComposite', 'feConvolveMatrix',
        'feDiffuseLighting', 'feDisplacementMap', 'feDistantLight', 'feDropShadow', 'feFlood',
        'feFuncA', 'feFuncB', 'feFuncG', 'feFuncR', 'feGaussianBlur', 'feMerge', 'feMergeNode',
        'feMorphology', 'feOffset', 'fePointLight', 'feSpecularLighting', 'feSpotLight', 'feTile', 'feTurbulence',
    ];

    /** Elements that draw: a file without any is refused, since nothing would show. */
    private const array DRAWN = ['path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'text', 'use'];

    /** Elements whose text is kept. */
    private const array TEXT = ['text', 'tspan', 'textPath', 'title', 'desc', 'style'];

    /** @var list<string> */
    private const array ATTRIBUTES = [
        'id', 'class', 'style', 'lang', 'role', 'aria-hidden', 'aria-label', 'aria-labelledby', 'aria-describedby',
        'version', 'baseProfile', 'viewBox', 'preserveAspectRatio', 'width', 'height', 'transform',
        'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'fx', 'fy', 'fr', 'd', 'points', 'pathLength',
        'fill', 'fill-opacity', 'fill-rule', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin',
        'stroke-miterlimit', 'stroke-dasharray', 'stroke-dashoffset', 'stroke-opacity', 'opacity', 'color',
        'display', 'visibility', 'overflow', 'clip-path', 'clip-rule', 'mask', 'filter',
        'marker-start', 'marker-mid', 'marker-end', 'paint-order', 'vector-effect', 'mix-blend-mode', 'isolation',
        'shape-rendering', 'text-rendering', 'image-rendering', 'color-interpolation', 'color-interpolation-filters',
        'font-family', 'font-size', 'font-size-adjust', 'font-weight', 'font-style', 'font-variant', 'font-stretch',
        'text-anchor', 'dominant-baseline', 'alignment-baseline', 'baseline-shift', 'letter-spacing',
        'word-spacing', 'text-decoration', 'writing-mode', 'direction', 'unicode-bidi',
        'dx', 'dy', 'rotate', 'textLength', 'lengthAdjust', 'startOffset', 'method', 'spacing', 'side',
        'offset', 'stop-color', 'stop-opacity', 'gradientUnits', 'gradientTransform', 'spreadMethod',
        'patternUnits', 'patternContentUnits', 'patternTransform', 'clipPathUnits', 'maskUnits', 'maskContentUnits',
        'markerUnits', 'markerWidth', 'markerHeight', 'refX', 'refY', 'orient',
        'filterUnits', 'primitiveUnits', 'in', 'in2', 'result', 'stdDeviation', 'mode', 'operator',
        'k1', 'k2', 'k3', 'k4', 'values', 'type', 'tableValues', 'slope', 'intercept', 'amplitude', 'exponent',
        'kernelMatrix', 'order', 'divisor', 'bias', 'targetX', 'targetY', 'edgeMode', 'preserveAlpha',
        'surfaceScale', 'diffuseConstant', 'specularConstant', 'specularExponent', 'kernelUnitLength',
        'lighting-color', 'flood-color', 'flood-opacity', 'scale', 'xChannelSelector', 'yChannelSelector',
        'radius', 'azimuth', 'elevation', 'z', 'pointsAtX', 'pointsAtY', 'pointsAtZ', 'limitingConeAngle',
        'baseFrequency', 'numOctaves', 'seed', 'stitchTiles',
    ];

    /** What a value or style sheet may never hold, once lowercased and without white space. */
    private const string UNSAFE = '/\\\\|<|javascript:|vbscript:|data:|@import|expression\(|-moz-binding|behavior:|image-set\(|image\(|cross-fade\(|element\(|src\(/';

    /** A link to an element of the same document. */
    private const string LOCAL = '/^#[A-Za-z_][\w.:-]*$/';

    /** A length in user units or pixels. */
    private const string LENGTH = '/^\s*(\d*\.?\d+(?:e[+-]?\d+)?)\s*(?:px)?\s*$/i';

    /** Largest width or height read as the image's, in pixels. */
    private const int MAX_SIZE = 100_000;

    /**
     * Writes to `$target` what is safe of the SVG at `$source`.
     *
     * @throws UnreadableFile when it is not an SVG that can be read safely
     */
    public function sanitize(string $source, string $target): void
    {
        $from = self::parse($source)->documentElement ?? throw new UnreadableFile('The SVG has no root.');
        $clean = new DOMDocument('1.0', 'UTF-8');
        $root = $clean->createElementNS(self::SVG, 'svg');
        $clean->appendChild($root);
        self::fill($from, $root);

        if (array_filter(self::DRAWN, static fn(string $name): bool => $clean->getElementsByTagName($name)->length > 0) === []) {
            throw new UnreadableFile('The SVG draws nothing.');
        }

        $xml = $clean->saveXML($root);

        if ($xml === false || file_put_contents($target, $xml . "\n") === false) {
            throw new RuntimeException('Could not store the SVG.');
        }
    }

    /**
     * The SVG's width and height in pixels, from its `width` and `height`
     * when they are in pixels, or else in proportion to its `viewBox`;
     * nulls when neither says.
     *
     * @return array{0: int|null, 1: int|null}
     *
     * @throws UnreadableFile
     */
    public function dimensions(string $path): array
    {
        $root = self::parse($path)->documentElement ?? throw new UnreadableFile('The SVG has no root.');
        $width = self::length($root->getAttribute('width'));
        $height = self::length($root->getAttribute('height'));
        $box = preg_split('/[\s,]+/', trim($root->getAttribute('viewBox')));
        $box = is_array($box) && count($box) === 4 && array_filter($box, is_numeric(...)) === $box && (float) $box[2] > 0 && (float) $box[3] > 0
            ? [(float) $box[2], (float) $box[3]]
            : null;

        [$width, $height] = match (true) {
            $width !== null && $height !== null => [$width, $height],
            $box === null => [null, null],
            $width !== null => [$width, $width * $box[1] / $box[0]],
            $height !== null => [$height * $box[0] / $box[1], $height],
            default => $box,
        };

        if ($width === null || $height === null || $width > self::MAX_SIZE || $height > self::MAX_SIZE) {
            return [null, null];
        }

        return [max(1, (int) round($width)), max(1, (int) round($height))];
    }

    /**
     * @throws UnreadableFile
     */
    private static function parse(string $path): DOMDocument
    {
        $size = filesize($path);
        $xml = $size !== false && $size <= self::MAX_BYTES ? file_get_contents($path) : false;

        // Entities, and a document type's internal subset that declares them: refused before libxml reads them.
        if (! is_string($xml) || preg_match('/<!ENTITY|<!DOCTYPE[^>]*\[/i', $xml) === 1) {
            throw new UnreadableFile('The SVG cannot be read safely.');
        }

        $document = new DOMDocument();
        $errors = libxml_use_internal_errors(true);

        try {
            // No network, no entities substituted, no DTD loaded or applied.
            $parsed = $document->loadXML($xml, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($errors);
        }

        $root = $document->documentElement;
        $encoding = strtolower($document->xmlEncoding ?? 'utf-8');
        $doctype = $document->doctype;

        if (! $parsed || ($doctype !== null && ((string) $doctype->internalSubset !== '' || $doctype->entities->length > 0))
            || ! in_array($encoding, self::ENCODINGS, true)
            || $root === null || $root->localName !== 'svg' || ! self::isSvg($root)) {
            throw new UnreadableFile('The file is not an SVG that can be read safely.');
        }

        return $document;
    }

    /**
     * Copies to `$to` the attributes and content of `$from` that are safe.
     */
    private static function fill(DOMElement $from, DOMElement $to): void
    {
        foreach ($from->attributes as $attribute) {
            $name = (string) $attribute->localName;
            $value = $attribute->value;

            if ($name === 'href' && in_array($attribute->namespaceURI, [null, self::XLINK], true)) {
                if (preg_match(self::LOCAL, trim($value)) === 1 && $attribute->namespaceURI === null) {
                    $to->setAttribute('href', trim($value));
                } elseif (preg_match(self::LOCAL, trim($value)) === 1) {
                    $to->setAttributeNS(self::XLINK, 'xlink:href', trim($value));
                }
            } elseif ($attribute->namespaceURI === self::XML) {
                if ($name === 'space' && in_array($value, ['default', 'preserve'], true)) {
                    $to->setAttributeNS(self::XML, 'xml:space', $value);
                }
            } elseif ($attribute->namespaceURI === null && in_array($name, self::ATTRIBUTES, true) && self::isSafe($value)) {
                $to->setAttribute($name, $value);
            }
        }

        self::copyChildren($from, $to, in_array($from->localName, self::TEXT, true));

        // A style sheet that would load anything goes as a whole.
        if ($from->localName === 'style' && ! self::isSafe($to->textContent)) {
            $to->parentNode?->removeChild($to);
        }
    }

    /**
     * Copies to `$to` the children of `$from` that are safe, and their text
     * where `$keepsText`. A link's children take its place.
     */
    private static function copyChildren(DOMElement $from, DOMElement $to, bool $keepsText): void
    {
        $document = $to->ownerDocument ?? throw new RuntimeException('The SVG has no document.');

        foreach ($from->childNodes as $child) {
            if ($child instanceof DOMElement && self::isSvg($child) && $child->localName === 'a') {
                self::copyChildren($child, $to, $keepsText);
            } elseif ($child instanceof DOMElement && self::isSvg($child) && in_array($child->localName, self::ELEMENTS, true)) {
                // Created without a namespace: it takes the root's, without declaring it again.
                $element = $document->createElement((string) $child->localName);
                $to->appendChild($element);
                self::fill($child, $element);
            } elseif ($child instanceof DOMText && $keepsText) {
                $to->appendChild($document->createTextNode($child->data));
            }
        }
    }

    private static function isSvg(DOMElement $element): bool
    {
        return $element->namespaceURI === self::SVG || $element->namespaceURI === null;
    }

    /**
     * Whether an attribute's value or a style sheet loads nothing: each
     * `url()` names an element of the document, and nothing that runs or
     * fetches appears, escapes included, since they could spell either.
     */
    private static function isSafe(string $value): bool
    {
        $folded = strtolower((string) preg_replace('/[\s\x00-\x1F\x7F]+/', '', $value));

        if (preg_match(self::UNSAFE, $folded) === 1) {
            return false;
        }

        // An unclosed `url(` runs to the end of the value, as CSS reads it.
        preg_match_all('/url\(([^)]*)/', $folded, $urls);

        foreach ($urls[1] as $url) {
            if (preg_match('/^([\'"]?)#[^\'"]+\1$/', $url) !== 1) {
                return false;
            }
        }

        return true;
    }

    private static function length(string $value): ?float
    {
        return preg_match(self::LENGTH, $value, $match) === 1 && (float) $match[1] > 0 ? (float) $match[1] : null;
    }
}
