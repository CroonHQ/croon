<?php

declare(strict_types=1);

use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\FieldTypes\IndexKind;
use Croon\Schema\FieldTypes\IndexValue;
use Croon\Schema\FieldTypes\Toolbar;
use Croon\Validation\ValidationFailed;

/**
 * @param  array<mixed>  $settings
 * @return array<string, mixed>
 */
function fieldTypeSettings(string $type, array $settings = []): array
{
    return FieldTypes::core()->find($type)?->normalizeSettings($settings) ?? throw new LogicException("No {$type} type.");
}

/**
 * @param  array<mixed>  $settings
 * @return array<string, string>
 */
function fieldTypeSettingsErrors(string $type, array $settings): array
{
    try {
        fieldTypeSettings($type, $settings);
    } catch (ValidationFailed $exception) {
        return $exception->errors;
    }

    return [];
}

/**
 * @param  array<mixed>  $settings
 */
function fieldTypeCheck(string $type, mixed $value, array $settings = []): ?string
{
    return FieldTypes::core()->find($type)?->validate($value, fieldTypeSettings($type, $settings));
}

it('ships the core field types', function (): void {
    expect(FieldTypes::core()->names())->toBe([
        'text', 'longText', 'number', 'boolean', 'dateTime', 'select', 'multiSelect', 'url', 'email', 'relation', 'relations', 'link',
        'slug', 'color', 'json', 'location', 'media', 'gallery', 'blocks', 'seo',
    ]);
});

it('fills in default settings in canonical order', function (string $type, array $settings, array $expected): void {
    expect(fieldTypeSettings($type, $settings))->toBe($expected);
})->with([
    ['text', [], []],
    ['longText', [], ['format' => 'plain']],
    ['longText', ['format' => 'markdown'], ['format' => 'markdown', 'toolbar' => ['bold', 'italic', 'link', 'heading2', 'heading3', 'bulletList', 'numberedList']]],
    ['longText', ['toolbar' => ['link', 'bold', 'code'], 'format' => 'html'], ['format' => 'html', 'toolbar' => ['bold', 'code', 'link']]],
    ['longText', ['format' => 'html', 'toolbar' => []], ['format' => 'html', 'toolbar' => []]],
    ['number', ['integer' => true], ['integer' => true]],
    ['boolean', [], []],
    ['dateTime', [], ['includeTime' => true]],
    ['select', ['options' => [['label' => ' Draft ', 'value' => 'draft']]], ['options' => [['value' => 'draft', 'label' => 'Draft']]]],
    ['relation', ['models' => ['m_abcdefghijkl']], ['models' => ['m_abcdefghijkl']]],
    ['slug', [], []],
    ['slug', ['source' => 'f_title0000000'], ['source' => 'f_title0000000']],
    ['color', [], ['alpha' => false]],
    ['color', ['alpha' => true], ['alpha' => true]],
    ['json', [], []],
    ['location', [], []],
    ['media', [], ['kinds' => ['image']]],
    ['gallery', ['aspectRatio' => '4:3', 'maxSize' => 2048, 'kinds' => ['video', 'image']], ['kinds' => ['image', 'video'], 'maxSize' => 2048, 'aspectRatio' => '4:3']],
]);

it('refuses invalid or unknown settings', function (string $type, array $settings, array $errors): void {
    expect(fieldTypeSettingsErrors($type, $settings))->toBe($errors);
})->with([
    ['text', ['maxLenght' => 10], ['maxLenght' => 'unknown']],
    ['number', ['integer' => 1], ['integer' => 'invalid']],
    ['select', [], ['options' => 'required']],
    ['select', ['options' => [['value' => 'a', 'label' => 'A'], ['value' => 'a', 'label' => 'B']]], ['options' => 'invalid']],
    ['select', ['options' => [['value' => 'has space', 'label' => 'A']]], ['options' => 'invalid']],
    ['relations', ['models' => []], ['models' => 'invalid']],
    ['relation', ['models' => ['news']], ['models' => 'invalid']],
    ['longText', ['format' => 'rich'], ['format' => 'invalid']],
    ['longText', ['toolbar' => ['bold']], ['toolbar' => 'unsupported']],
    ['longText', ['format' => 'plain', 'toolbar' => []], ['toolbar' => 'unsupported']],
    ['longText', ['format' => 'markdown', 'toolbar' => ['bold', 'bold']], ['toolbar' => 'invalid']],
    ['longText', ['format' => 'html', 'toolbar' => ['underline']], ['toolbar' => 'invalid']],
    ['slug', ['source' => 'title'], ['source' => 'invalid']],
    ['slug', ['separator' => '_'], ['separator' => 'unknown']],
    ['color', ['alpha' => 'yes'], ['alpha' => 'invalid']],
    ['json', ['schema' => []], ['schema' => 'unknown']],
    ['location', ['map' => true], ['map' => 'unknown']],
]);

it('accepts values that fit the field', function (string $type, mixed $value, array $settings = []): void {
    expect(fieldTypeCheck($type, $value, $settings))->toBeNull();
})->with([
    ['text', 'Hello'],
    ['media', '019a8b7c-0000-7000-8000-000000000000'],
    ['gallery', ['019a8b7c-0000-7000-8000-000000000000', '019a8b7c-0000-7000-8000-000000000001']],
    ['longText', "Line one\nLine two"],
    ['longText', '**Bold** text', ['format' => 'markdown']],
    ['longText', '<p>Hello</p>', ['format' => 'html']],
    ['number', 3.5],
    ['number', 7, ['integer' => true]],
    ['text', str_repeat('a', 10_000)],
    ['boolean', false],
    ['dateTime', '2026-11-14T09:30:00Z'],
    ['dateTime', '2026-11-14', ['includeTime' => false]],
    ['select', 'draft', ['options' => [['value' => 'draft', 'label' => 'Draft']]]],
    ['multiSelect', ['a', 'b'], ['options' => [['value' => 'a', 'label' => 'A'], ['value' => 'b', 'label' => 'B']]]],
    ['url', 'https://example.com/path?q=1'],
    ['email', 'ada@example.com'],
    ['relation', '019a8b7c-0000-7000-8000-000000000000', ['models' => ['m_abcdefghijkl']]],
    ['relations', ['019a8b7c-0000-7000-8000-000000000000'], ['models' => ['m_abcdefghijkl']]],
    ['slug', 'hello-world-2026'],
    ['slug', str_repeat('a', 255)],
    ['color', '#1a2B3c'],
    ['color', '#1a2b3c80', ['alpha' => true]],
    ['color', '#1a2b3c', ['alpha' => true]],
    ['json', ['nested' => ['list' => [1, 2.5, true, 'text']]]],
    ['json', 'text'],
    ['json', 0],
    ['json', false],
    ['location', ['latitude' => 41.3874, 'longitude' => 2.1686]],
    ['location', ['longitude' => -180, 'latitude' => 90]],
]);

it('refuses values that do not fit the field', function (string $type, mixed $value, string $error, array $settings = []): void {
    expect(fieldTypeCheck($type, $value, $settings))->toBe($error);
})->with([
    ['text', "Two\nlines", 'invalid'],
    ['media', ['019a8b7c-0000-7000-8000-000000000000'], 'invalid'],
    ['gallery', ['019a8b7c-0000-7000-8000-000000000000', '019a8b7c-0000-7000-8000-000000000000'], 'invalid'],
    ['text', str_repeat('a', 10_001), 'too_long'],
    ['longText', ['<p>Hello</p>'], 'invalid', ['format' => 'html']],
    ['number', '3', 'invalid'],
    ['number', 2.5, 'invalid', ['integer' => true]],
    ['boolean', 1, 'invalid'],
    ['dateTime', '2026-02-30T09:30:00Z', 'invalid'],
    ['dateTime', '2026-11-14T09:30:00+01:00', 'invalid'],
    ['select', 'published', 'invalid', ['options' => [['value' => 'draft', 'label' => 'Draft']]]],
    ['multiSelect', ['a', 'a'], 'invalid', ['options' => [['value' => 'a', 'label' => 'A']]]],
    ['url', 'javascript:alert(1)', 'invalid'],
    ['url', 'ftp://example.com', 'invalid'],
    ['email', 'not an email', 'invalid'],
    ['relations', ['019a8b7c-0000-7000-8000-000000000000', '019a8b7c-0000-7000-8000-000000000000'], 'invalid', ['models' => ['m_abcdefghijkl']]],
    ['slug', 'Hello-world', 'invalid'],
    ['slug', 'hello--world', 'invalid'],
    ['slug', '-hello', 'invalid'],
    ['slug', 'hello_world', 'invalid'],
    ['slug', 'café', 'invalid'],
    ['slug', str_repeat('a', 256), 'too_long'],
    ['color', '#1a2b3c80', 'invalid'],
    ['color', '#1a2b3', 'invalid'],
    ['color', 'red', 'invalid'],
    ['color', '1a2b3c', 'invalid'],
    ['json', null, 'invalid'],
    ['json', str_repeat('a', 100_000), 'too_long'],
    ['json', array_reduce(range(1, 40), static fn(mixed $carry): array => [$carry], 1), 'too_deep'],
    ['location', ['latitude' => 91, 'longitude' => 0], 'invalid'],
    ['location', ['latitude' => 0, 'longitude' => -180.5], 'invalid'],
    ['location', ['latitude' => '41.3', 'longitude' => 2], 'invalid'],
    ['location', ['latitude' => 41.3], 'invalid'],
    ['location', ['latitude' => 41.3, 'longitude' => 2, 'altitude' => 0], 'invalid'],
    ['location', [41.3, 2.1], 'invalid'],
]);

it('declares the validations, editors, and titles each type offers', function (string $type, array $validations, array $editors, bool $canBeTitle, array $settings = []): void {
    $fieldType = FieldTypes::core()->find($type) ?? throw new LogicException("No {$type} type.");

    expect($fieldType->validations())->toBe($validations)
        ->and($fieldType->editors(fieldTypeSettings($type, $settings)))->toBe($editors)
        ->and($fieldType->canBeTitle())->toBe($canBeTitle);
})->with([
    ['text', ['unique', 'length', 'pattern', 'values'], ['input'], true],
    ['longText', ['length'], ['textarea'], false],
    ['longText', ['length'], ['markdown'], false, ['format' => 'markdown']],
    ['longText', ['length'], ['wysiwyg'], false, ['format' => 'html']],
    ['number', ['unique', 'range'], ['input'], false],
    ['boolean', ['accepted'], ['switch', 'checkbox'], false],
    ['dateTime', [], ['input'], false],
    ['select', [], ['dropdown', 'radios'], false, ['options' => [['value' => 'a', 'label' => 'A']]]],
    ['multiSelect', [], ['checkboxes'], false, ['options' => [['value' => 'a', 'label' => 'A']]]],
    ['url', ['unique'], ['input'], true],
    ['email', ['unique'], ['input'], true],
    ['relation', [], ['picker'], false, ['models' => ['m_abcdefghijkl']]],
    ['relations', [], ['picker'], false, ['models' => ['m_abcdefghijkl']]],
    ['slug', ['unique', 'length'], ['input'], false],
    ['color', [], ['picker'], false],
    ['json', [], ['code'], false],
    ['location', [], ['coordinates'], false],
]);

it('stores values as their type cleans them', function (string $type, mixed $value, mixed $stored, array $settings = []): void {
    $fieldType = FieldTypes::core()->find($type) ?? throw new LogicException("No {$type} type.");

    expect($fieldType->normalizeValue($value, fieldTypeSettings($type, $settings)))->toBe($stored);
})->with([
    ['color', '#1A2B3C', '#1a2b3c'],
    ['location', ['longitude' => 2, 'latitude' => 41.5], ['latitude' => 41.5, 'longitude' => 2]],
    ['longText', '<script>alert(1)</script>Plain', '<script>alert(1)</script>Plain'],
    ['longText', '<b>Markdown</b> **as written**', '<b>Markdown</b> **as written**', ['format' => 'markdown']],
    ['text', 'As given', 'As given'],
]);

it('sanitizes HTML to the elements of the toolbar', function (string $html, ?string $clean, array $toolbar): void {
    $longText = FieldTypes::core()->find('longText') ?? throw new LogicException('No longText type.');

    expect($longText->normalizeValue($html, fieldTypeSettings('longText', ['format' => 'html', 'toolbar' => $toolbar])))->toBe($clean);
})->with([
    'scripts go with their content' => ['<p>Hi<script>alert(1)</script></p>', '<p>Hi</p>', ['bold']],
    'event handlers' => ['<p onclick="steal()">Hi</p>', '<p>Hi</p>', ['bold']],
    'javascript links' => ['<p><a href="javascript:alert(1)">Hi</a></p>', '<p><a rel="noopener noreferrer">Hi</a></p>', ['link']],
    'safe links' => ['<p><a href="https://example.com" target="_blank" class="x">Hi</a></p>', '<p><a href="https://example.com" rel="noopener noreferrer">Hi</a></p>', ['link']],
    'relative and mail links' => ['<p><a href="/about">A</a><a href="mailto:ada@example.com">B</a></p>', '<p><a href="/about" rel="noopener noreferrer">A</a><a href="mailto:ada&#64;example.com" rel="noopener noreferrer">B</a></p>', ['link']],
    'links without the option' => ['<p><a href="https://example.com">Hi</a></p>', '<p>Hi</p>', ['bold']],
    'tags outside the toolbar keep their text' => ['<h2>Title</h2><p><strong>Bold</strong> <em>it</em> <u>under</u></p>', '<h2>Title</h2><p><strong>Bold</strong> it under</p>', ['bold', 'heading2']],
    'every option' => [
        '<h2>A</h2><h3>B</h3><h4>C</h4><p><strong>b</strong><em>i</em><s>s</s><code>c</code><br></p><pre><code>x</code></pre><ul><li>u</li></ul><ol><li>o</li></ol><blockquote><p>q</p></blockquote><hr>',
        '<h2>A</h2><h3>B</h3><h4>C</h4><p><strong>b</strong><em>i</em><s>s</s><code>c</code><br /></p><pre><code>x</code></pre><ul><li>u</li></ul><ol><li>o</li></ol><blockquote><p>q</p></blockquote><hr />',
        ['bold', 'italic', 'strikethrough', 'code', 'link', 'heading2', 'heading3', 'heading4', 'bulletList', 'numberedList', 'blockquote', 'horizontalRule'],
    ],
    'divs become paragraphs' => ['<div>One</div><div>Two</div>', '<p>One</p><p>Two</p>', ['bold']],
    'headings outside the toolbar become paragraphs' => ['<p>a</p><h4>Sub</h4><p>b</p>', '<p>a</p><p>Sub</p><p>b</p>', ['bold', 'heading2']],
    'lists outside the toolbar become one paragraph per item' => ['<ul><li>One</li><li>Two <strong>bold</strong></li></ul>', '<p>One</p><p>Two <strong>bold</strong></p>', ['bold']],
    'tables become one paragraph per cell' => ['<table><tr><th>A</th><td>B</td></tr><tr><td>C</td></tr></table>', '<p>A</p><p>B</p><p>C</p>', ['bold']],
    'quotes and code blocks outside the toolbar' => ['<blockquote><p>Said</p></blockquote><pre>Code</pre>', '<p>Said</p><p>Code</p>', ['bold']],
    'loose text between blocks' => ['Loose <strong>text</strong><section>Block</section>tail', '<p>Loose <strong>text</strong></p><p>Block</p><p>tail</p>', ['bold']],
    'blocks inside a heading never nest' => ['<h2>Title<div>More</div></h2>', '<h2>Title<br />More</h2>', ['heading2']],
    'stray blocks in a list become items' => ['<ul><p>Stray</p><li>Item</li></ul>', '<ul><li><p>Stray</p></li><li>Item</li></ul>', ['bulletList']],
    'list items outside a list' => ['<li>Orphan</li>', '<p>Orphan</p>', ['bulletList']],
    'numbered lists keep their start and type' => ['<ol start="3" type="a" reversed><li><p>Third</p></li></ol>', '<ol start="3" type="a"><li><p>Third</p></li></ol>', ['numberedList']],
    'code blocks lose their language class' => ['<pre><code class="language-js">x</code></pre>', '<pre><code>x</code></pre>', ['code']],
    'head and raw text elements go with their content' => ['<title>T</title><xmp>x</xmp><noembed>n</noembed><noframes>f</noframes><p>Kept</p><plaintext>rest', '<p>Kept</p>', ['bold']],
    'links that leave the site through //' => ['<p><a href="//evil.example/x">A</a><a href="/\\evil.example">B</a></p>', '<p><a rel="noopener noreferrer">A</a><a rel="noopener noreferrer">B</a></p>', ['link']],
    'bold around blocks is repeated in each' => ['<strong><div>a</div><div>b</div></strong>', '<p><strong>a</strong></p><p><strong>b</strong></p>', Toolbar::DEFAULT],
    'a link around headings is repeated in each' => ['<a href="https://e.com"><h1>x</h1><h1>y</h1></a>', '<p><a href="https://e.com" rel="noopener noreferrer">x</a></p><p><a href="https://e.com" rel="noopener noreferrer">y</a></p>', Toolbar::DEFAULT],
    'other inline elements around blocks are dropped' => ['<span>a<div>b</div>c</span>', '<p>a</p><p>b</p><p>c</p>', Toolbar::DEFAULT],
    'inline elements around blocks in a list item' => ['<ul><li><em><p>a</p><p>b</p></em></li></ul>', '<ul><li><p><em>a</em></p><p><em>b</em></p></li></ul>', Toolbar::DEFAULT],
    'comments are not content' => ['<!-- c --><p>x</p><!-- d -->', '<p>x</p>', ['bold']],
    'numbered lists drop a start or type they cannot have' => ['<ol start="x" type="z"><li>a</li></ol><ol start="-2" type="I"><li>b</li></ol>', '<ol><li>a</li></ol><ol start="-2" type="I"><li>b</li></ol>', ['numberedList']],
    'an empty document' => ['<p></p><p><br></p> <p>&nbsp;</p>', null, ['bold']],
    'only removed markup' => ['<script>alert(1)</script>', null, ['bold']],
]);

it('indexes slugs and colours as text, and never JSON or locations', function (): void {
    $types = FieldTypes::core();

    expect($types->find('slug')?->index('hello-world', []))->toEqual([IndexValue::text('hello-world')])
        ->and($types->find('slug')?->indexKind())->toBe(IndexKind::Text)
        ->and($types->find('color')?->index('#ff0000', ['alpha' => false]))->toEqual([IndexValue::text('#ff0000')])
        ->and($types->find('json')?->indexKind())->toBe(IndexKind::None)
        ->and($types->find('json')?->index(['a' => 1], []))->toBe([])
        ->and($types->find('location')?->indexKind())->toBe(IndexKind::None);
});

it('makes slugs from text fields only', function (): void {
    $slug = FieldTypes::core()->find('slug') ?? throw new LogicException('No slug type.');

    expect($slug->referencedFields(['source' => 'f_title0000000']))->toBe(['source' => 'f_title0000000'])
        ->and($slug->referencedFields([]))->toBe([])
        ->and($slug->canReferenceField('text'))->toBeTrue()
        ->and($slug->canReferenceField('longText'))->toBeFalse();
});

it('fixes the format of long texts', function (): void {
    expect(FieldTypes::core()->find('longText')?->fixedSettings())->toBe(['format'])
        ->and(FieldTypes::core()->find('text')?->fixedSettings())->toBe([]);
});
