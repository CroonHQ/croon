<?php

declare(strict_types=1);

use Croon\Media\SvgSanitizer;
use Croon\Media\UnreadableFile;

/**
 * Sanitizes `$svg` and returns what would be stored.
 */
function sanitizedSvg(string $svg): string
{
    $source = (string) tempnam(sys_get_temp_dir(), 'svg');
    $target = $source . '.clean';
    file_put_contents($source, $svg);

    try {
        (new SvgSanitizer())->sanitize($source, $target);

        return (string) file_get_contents($target);
    } finally {
        foreach ([$source, $target] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}

/**
 * The width and height the sanitizer reads from `$svg`.
 *
 * @return array{0: int|null, 1: int|null}
 */
function svgDimensions(string $svg): array
{
    $path = (string) tempnam(sys_get_temp_dir(), 'svg');
    file_put_contents($path, $svg);

    try {
        return (new SvgSanitizer())->dimensions($path);
    } finally {
        unlink($path);
    }
}

const SVG_OPEN = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 24 24">';

it('keeps what an icon draws, its gradients, styles, texts, and links within itself', function (): void {
    $icon = '<?xml version="1.0" encoding="UTF-8"?><!-- Made by an editor -->' . SVG_OPEN
        . '<title>Home</title><defs><linearGradient id="sky"><stop offset="0" stop-color="#09f"/></linearGradient>'
        . '<symbol id="roof"><path d="M2 12 12 2l10 10"/></symbol></defs>'
        . '<style><![CDATA[.wall { fill: url(#sky); }]]></style>'
        . '<g class="wall" transform="translate(1 1)"><rect x="4" y="12" width="16" height="10" rx="1"/></g>'
        . '<use xlink:href="#roof"/><use href="#roof" x="1"/><text x="2" y="23" xml:space="preserve">Home &amp; away</text></svg>';
    $clean = sanitizedSvg($icon);

    expect($clean)->toStartWith('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24">')
        ->and($clean)->toContain('<title>Home</title>')
        ->and($clean)->toContain('<linearGradient id="sky"><stop offset="0" stop-color="#09f"/></linearGradient>')
        ->and($clean)->toContain('<style>.wall { fill: url(#sky); }</style>')
        ->and($clean)->toContain('<rect x="4" y="12" width="16" height="10" rx="1"/>')
        ->and($clean)->toContain('xlink:href="#roof"')
        ->and($clean)->toContain('<use href="#roof" x="1"/>')
        ->and($clean)->toContain('<text x="2" y="23" xml:space="preserve">Home &amp; away</text>')
        ->and($clean)->not->toContain('editor');

    $document = new DOMDocument();

    expect($document->loadXML($clean))->toBeTrue();
});

it('removes what runs, embeds, or loads anything', function (string $svg, string $removed): void {
    $clean = sanitizedSvg($svg);

    expect(strtolower($clean))->not->toContain(strtolower($removed))
        ->and($clean)->toContain('<circle r="4"/>');
})->with([
    'a script' => [SVG_OPEN . '<script>alert(document.cookie)</script><circle r="4"/></svg>', 'alert'],
    'a script in CDATA, in another namespace' => [SVG_OPEN . '<x:script xmlns:x="http://www.w3.org/2000/svg"><![CDATA[alert(1)]]></x:script><circle r="4"/></svg>', 'alert'],
    'an onload handler' => ['<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><circle r="4"/></svg>', 'onload'],
    'an event handler on a shape' => [SVG_OPEN . '<circle r="4" onclick="alert(1)"/></svg>', 'onclick'],
    'a javascript: link' => [SVG_OPEN . '<a href="javascript:alert(1)"><text>Go</text></a><circle r="4"/></svg>', 'javascript'],
    'a javascript: link with entities and spaces' => [SVG_OPEN . '<use href=" jav&#x09;ascript&#58;alert(1)"/><circle r="4"/></svg>', 'ascript'],
    'an external xlink:href' => [SVG_OPEN . '<use xlink:href="https://evil.example/sprite.svg#icon"/><circle r="4"/></svg>', 'evil'],
    'a data: image' => [SVG_OPEN . '<image href="data:image/png;base64,iVBORw0KGgo="/><circle r="4"/></svg>', 'data:'],
    'a foreignObject with HTML' => [SVG_OPEN . '<foreignObject><iframe xmlns="http://www.w3.org/1999/xhtml" src="https://evil.example"/></foreignObject><circle r="4"/></svg>', 'evil'],
    'an animation that turns a link into a script' => [SVG_OPEN . '<a href="#x"><set attributeName="href" to="javascript:alert(1)"/></a><circle r="4"/></svg>', 'javascript'],
    'a style sheet that imports another' => [SVG_OPEN . '<style>@import url(https://evil.example/x.css); circle { fill: red; }</style><circle r="4"/></svg>', 'evil'],
    'a style sheet with an escaped url' => [SVG_OPEN . '<style>circle { fill: u\72l(https://evil.example/x) }</style><circle r="4"/></svg>', 'evil'],
    'a style attribute with an external url' => [SVG_OPEN . '<rect style="fill: url(https://evil.example/x.svg#g)"/><circle r="4"/></svg>', 'evil'],
    'a presentation attribute with an unclosed external url' => [SVG_OPEN . '<rect fill="url(https://evil.example/x.svg#g"/><circle r="4"/></svg>', 'evil'],
    'a processing instruction' => ['<?xml-stylesheet href="https://evil.example/x.css"?>' . SVG_OPEN . '<circle r="4"/></svg>', 'evil'],
]);

it('accepts a document type without an internal subset, as editors write it, and leaves it out', function (): void {
    $exported = '<?xml version="1.0" encoding="utf-8"?>' . "\n"
        . '<!-- Generator: Adobe Illustrator 27.0.0, SVG Export Plug-In . SVG Version: 6.00 Build 0)  -->' . "\n"
        . '<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd">' . "\n"
        . '<svg version="1.1" id="Layer_1" xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" x="0px" y="0px" viewBox="0 0 24 24" xml:space="preserve">'
        . '<circle cx="12" cy="12" r="10"/></svg>';
    $clean = sanitizedSvg($exported);

    expect($clean)->toStartWith('<svg xmlns="http://www.w3.org/2000/svg" version="1.1" id="Layer_1" x="0px" y="0px" viewBox="0 0 24 24" xml:space="preserve">')
        ->and($clean)->toContain('<circle cx="12" cy="12" r="10"/>')
        ->and($clean)->not->toContain('DOCTYPE')
        ->and($clean)->not->toContain('w3.org/Graphics')
        ->and(svgDimensions($exported))->toBe([24, 24]);
});

it('keeps the artwork Illustrator wraps in a switch, without its private data', function (): void {
    $exported = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:x="http://ns.adobe.com/Extensibility/1.0/" xmlns:i="http://ns.adobe.com/AdobeIllustrator/10.0/" viewBox="0 0 24 24">'
        . '<switch><foreignObject requiredExtensions="http://ns.adobe.com/AdobeIllustrator/10.0/" x="0" y="0" width="1" height="1"><i:pgfRef xlink:href="#adobe_illustrator_pgf" xmlns:xlink="http://www.w3.org/1999/xlink"/></foreignObject>'
        . '<g i:extraneous="self"><rect x="2" y="2" width="20" height="20"/><path d="M4 4h16"/></g></switch>'
        . '<i:pgf id="adobe_illustrator_pgf"><![CDATA[eJzLSM3JyQcABiwCFQ==]]></i:pgf></svg>';
    $clean = sanitizedSvg($exported);

    expect($clean)->toContain('<switch><g><rect x="2" y="2" width="20" height="20"/><path d="M4 4h16"/></g></switch>')
        ->and($clean)->not->toContain('pgf')
        ->and($clean)->not->toContain('foreignObject');
});

it('keeps what a link holds, without the link', function (): void {
    $clean = sanitizedSvg(SVG_OPEN . '<a href="https://example.com" target="_blank"><circle r="4"/><text>Visit <a href="#x"><tspan>us</tspan></a></text></a></svg>');

    expect($clean)->toContain('<circle r="4"/><text>Visit <tspan>us</tspan></text>')
        ->and($clean)->not->toContain('<a')
        ->and($clean)->not->toContain('example.com')
        ->and($clean)->not->toContain('_blank');
});

it('refuses an SVG left with nothing to draw', function (string $svg): void {
    expect(static fn() => sanitizedSvg($svg))->toThrow(UnreadableFile::class);
})->with([
    'empty' => ['<svg xmlns="http://www.w3.org/2000/svg"/>'],
    'only what is removed' => [SVG_OPEN . '<script>alert(1)</script><foreignObject><p>Hi</p></foreignObject><image href="photo.png"/></svg>'],
    'only definitions' => [SVG_OPEN . '<defs><linearGradient id="g"/></defs><title>Nothing</title></svg>'],
]);

it('refuses entities and document types with an internal subset, which could read files or expand without end', function (string $svg): void {
    expect(static fn() => sanitizedSvg($svg))->toThrow(UnreadableFile::class);
})->with([
    'an external entity (XXE)' => ['<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg"><text>&xxe;</text></svg>'],
    'nested entities' => ['<!DOCTYPE svg [<!ENTITY a "aaaa"><!ENTITY b "&a;&a;&a;&a;">]><svg xmlns="http://www.w3.org/2000/svg"><text>&b;</text></svg>'],
    'an empty internal subset' => ['<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd" []><svg xmlns="http://www.w3.org/2000/svg"/>'],
    'an internal subset after an external one' => ['<!DOCTYPE svg SYSTEM "svg11.dtd" [<!ATTLIST svg onload CDATA "alert(1)">]><svg xmlns="http://www.w3.org/2000/svg"/>'],
    'an undeclared entity' => ['<svg xmlns="http://www.w3.org/2000/svg"><text>&nbsp;</text></svg>'],
    'an encoding that hides markup from the check' => ['<?xml version="1.0" encoding="UTF-7"?><svg xmlns="http://www.w3.org/2000/svg"/>'],
    'XML that is not well formed' => ['<svg xmlns="http://www.w3.org/2000/svg"><g></svg>'],
    'another root' => ['<html xmlns="http://www.w3.org/1999/xhtml"><svg xmlns="http://www.w3.org/2000/svg"/></html>'],
]);

it('reads the size from width and height in pixels, or else from the view box', function (string $root, array $size): void {
    expect(svgDimensions("<svg xmlns=\"http://www.w3.org/2000/svg\" {$root}/>"))->toBe($size);
})->with([
    'width and height' => ['width="48" height="32px"', [48, 32]],
    'the view box' => ['viewBox="0 0 24 12.4"', [24, 12]],
    'a width and the view box' => ['width="48" viewBox="0,0,24,12"', [48, 24]],
    'relative lengths and the view box' => ['width="100%" height="2em" viewBox="0 0 16 16"', [16, 16]],
    'nothing' => ['', [null, null]],
    'an invalid view box' => ['viewBox="0 0 -1 10"', [null, null]],
]);
