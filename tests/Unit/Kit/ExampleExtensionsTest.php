<?php

declare(strict_types=1);

use Acme\Hello\HelloExtension;
use Acme\Hello\SayHello;
use Acme\Icons\IconsExtension;
use Acme\Icons\IconType;
use Acme\Icons\Operations\SaveIcon;
use Acme\Icons\Svg;
use Croon\Auth\Actor;
use Croon\Extension\Extension;
use Croon\Extension\Registrations;
use Croon\Extension\ScopedRegistry;
use Croon\Operations\NoInput;
use Croon\Operations\OperationContext;
use Croon\Validation\ValidationFailed;

const ICON = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="M2 2h20v20H2z"/></svg>';

it('registers each example under its own name, as Pro loads it', function (string $name, Extension $extension): void {
    $registrations = new Registrations();
    $extension->register(new ScopedRegistry($registrations, $name));

    expect($registrations->catalogs()->panelModules())->toBe(["extensions/{$name}/panel/main.js"]);
})->with([
    'hello' => ['hello', new HelloExtension()],
    'icons' => ['icons', new IconsExtension()],
]);

it('says hello to whoever calls, with the time it answered', function (): void {
    $answer = (new SayHello())->execute(new NoInput(), new OperationContext(Actor::system(), new DateTimeImmutable('2026-12-09T10:00:00Z')));

    expect($answer)->toBe(['name' => 'Croon', 'answeredAt' => '2026-12-09T10:00:00+00:00']);
});

it('takes an icon only as one SVG element with nothing that runs', function (string $svg, ?string $problem): void {
    expect(Svg::problem($svg))->toBe($problem);
})->with([
    'an icon' => [ICON, null],
    'with an XML declaration' => ['<?xml version="1.0"?>' . ICON, null],
    'not SVG' => ['<p>Star</p>', 'not_svg'],
    'a script' => [str_replace('<path', '<script>alert(1)</script><path', ICON), 'unsafe'],
    'an event handler' => [str_replace('<path', '<path onload="alert(1)"', ICON), 'unsafe'],
    'a link' => [str_replace('</svg>', '<a href="https://example.com"><path d="M0 0h1v1z"/></a></svg>', ICON), 'unsafe'],
    'an external image' => [str_replace('<path', '<image xlink:href="x.png"/><path', ICON), 'unsafe'],
    'an event handler after a slash' => ['<svg/onload="alert(1)" xmlns="http://www.w3.org/2000/svg"></svg>', 'not_svg'],
    'markup after the icon' => [ICON . '<img src="x" onerror="alert(1)">', 'not_svg'],
    'a second icon' => [ICON . ICON, 'not_svg'],
    'a link with an entity' => [str_replace('<path', '<path clip-path="&#x6a;avascript:alert(1)"', ICON), 'unsafe'],
    'a style that loads' => [str_replace('<path', '<path style="fill:url(https://example.com/x.svg)"', ICON), 'unsafe'],
    'a fill from outside' => [str_replace('<path', '<path fill="url(https://example.com/x.svg#a)"', ICON), 'unsafe'],
    'a gradient of its own' => [str_replace('<path d', '<defs><linearGradient id="a"><stop offset="0" stop-color="red"/></linearGradient></defs><path fill="url(#a)" d', ICON), null],
    'a title' => [str_replace('<path', '<title>Star</title><path', ICON), null],
    'an entity' => ['<!DOCTYPE svg [<!ENTITY x "y">]>' . ICON, 'unsafe'],
    'a prefixed icon with a CDATA section' => ['<s:svg xmlns:s="http://www.w3.org/2000/svg"><s:title><![CDATA[><img src=x onerror=alert(1)>]]></s:title></s:svg>', 'unsafe'],
    'a CDATA section' => [str_replace('<path', '<title><![CDATA[Star]]></title><path', ICON), 'unsafe'],
    'not XML' => ['<svg xmlns="http://www.w3.org/2000/svg"><path></svg>', 'not_svg'],
    'too long' => ['<svg>' . str_repeat(' ', Svg::MAX_LENGTH) . '</svg>', 'too_long'],
]);

it('holds an icon of the set with its markup in an icon field', function (): void {
    $type = new IconType();

    expect($type->validate(['name' => 'star', 'svg' => ICON], []))->toBeNull()
        ->and($type->validate(['name' => 'Star', 'svg' => ICON], []))->toBe('invalid')
        ->and($type->validate(['name' => 'star'], []))->toBe('invalid')
        ->and($type->validate(['name' => 'star', 'svg' => '<svg xmlns="http://www.w3.org/2000/svg" onload="x()"></svg>'], []))->toBe('unsafe')
        ->and($type->index(['name' => 'star', 'svg' => ICON], [])[0]->text)->toBe('star')
        ->and($type->indexQuery('No such icon', []))->toBeNull();
});

it('reports every problem of an icon at once', function (): void {
    try {
        (new SaveIcon())->parse(['name' => 'Big Star', 'label' => '', 'svg' => '<svg xmlns="http://www.w3.org/2000/svg" onload="x()"></svg>']);
    } catch (ValidationFailed $failed) {
        expect($failed->errors)->toBe(['name' => 'invalid', 'label' => 'required', 'svg' => 'unsafe']);

        return;
    }

    throw new RuntimeException('The icon was accepted.');
});
