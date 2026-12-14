<?php

declare(strict_types=1);

use Croon\Schema\Field;
use Croon\Schema\FieldTypes\FieldType;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\FieldTypes\MakesSamples;
use Croon\Schema\FieldTypes\SampleLength;
use Croon\Schema\Presentation;
use Croon\Schema\Validations\Validations;
use Croon\Tests\Support\FakeSampleSource;

const SAMPLE_RECORD = '01a1dc34-e3fb-70cd-b937-b5b9d5455d02';
const SAMPLE_ASSET = '01a1e63d-f975-7242-8897-e4d9a8bda82b';

/**
 * A field of a core type with its settings and validations normalized.
 *
 * @param  array<mixed>  $settings
 * @param  array<mixed>  $validations
 * @return array{0: Field, 1: FieldType&MakesSamples}
 */
function sampleField(string $type, array $settings = [], array $validations = []): array
{
    $fieldType = FieldTypes::core()->find($type);

    if (! $fieldType instanceof MakesSamples) {
        throw new LogicException("{$type} makes no samples.");
    }

    $settings = $fieldType->normalizeSettings($settings);

    return [
        new Field('f_sample000000', 'sample', $type, 'Sample', false, false, null, $settings, Validations::core()->normalize($validations, $fieldType, $settings), new Presentation('', '', 'input')),
        $fieldType,
    ];
}

/**
 * Why a field refuses a value, by its type or its validations, or null.
 */
function sampleProblem(Field $field, FieldType $type, mixed $value): ?string
{
    $problem = $type->validate($value, $field->settings);

    foreach ($field->validations as $name => $config) {
        $problem ??= Validations::core()->find($name)?->check($value, $config);
    }

    return $problem;
}

it('makes a value every core type accepts, whatever chance gives', function (string $type, array $settings, array $validations): void {
    [$field, $fieldType] = sampleField($type, $settings, $validations);

    for ($seed = 1; $seed <= 25; $seed++) {
        $value = $fieldType->sample($field, new FakeSampleSource($seed, [SAMPLE_RECORD], [SAMPLE_ASSET]));

        expect($value)->not->toBeNull()
            ->and(sampleProblem($field, $fieldType, $value))->toBeNull();
    }
})->with([
    'text' => ['text', [], []],
    'short text' => ['text', [], ['length' => ['max' => 8]]],
    'long text' => ['text', [], ['length' => ['min' => 120]]],
    'plain long text' => ['longText', [], ['length' => ['min' => 200, 'max' => 260]]],
    'markdown' => ['longText', ['format' => 'markdown'], []],
    'html' => ['longText', ['format' => 'html'], ['length' => ['max' => 30]]],
    'number' => ['number', [], []],
    'number within a range' => ['number', [], ['range' => ['min' => -2.5, 'max' => -1]]],
    'number above a minimum' => ['number', ['integer' => true], ['range' => ['min' => 5000]]],
    'number below a maximum' => ['number', ['integer' => true], ['range' => ['max' => -3]]],
    'boolean' => ['boolean', [], []],
    'date and time' => ['dateTime', [], []],
    'date' => ['dateTime', ['includeTime' => false], []],
    'select' => ['select', ['options' => [['value' => 'a', 'label' => 'A'], ['value' => 'b', 'label' => 'B']]], []],
    'multiSelect' => ['multiSelect', ['options' => [['value' => 'a', 'label' => 'A'], ['value' => 'b', 'label' => 'B']]], []],
    'url' => ['url', [], []],
    'email' => ['email', [], []],
    'relation' => ['relation', ['models' => ['m_category0000']], []],
    'relations' => ['relations', ['models' => ['m_category0000']], []],
    'link to a record' => ['link', ['models' => ['m_category0000']], []],
    'link without models' => ['link', [], []],
    'slug' => ['slug', [], []],
    'slug within a length' => ['slug', [], ['length' => ['min' => 30, 'max' => 34]]],
    'color' => ['color', [], []],
    'color with alpha' => ['color', ['alpha' => true], []],
    'json' => ['json', [], []],
    'location' => ['location', [], []],
    'media' => ['media', [], []],
    'gallery' => ['gallery', [], []],
    'blocks' => ['blocks', ['models' => ['m_quote0000000']], []],
    'blocks with bounds' => ['blocks', ['models' => ['m_quote0000000'], 'min' => 2, 'max' => 2], []],
    'one block' => ['blocks', ['models' => ['m_quote0000000'], 'single' => true], []],
    'seo' => ['seo', ['titleLimit' => 10], []],
]);

it('covers every core type', function (): void {
    $types = FieldTypes::core();

    foreach ($types->names() as $name) {
        expect($types->find($name))->toBeInstanceOf(MakesSamples::class, $name);
    }
});

it('makes nothing where there is nothing to point at', function (string $type, array $settings): void {
    [$field, $fieldType] = sampleField($type, $settings);

    expect($fieldType->sample($field, new FakeSampleSource()))->toBeNull();
})->with([
    'relation' => ['relation', ['models' => ['m_category0000']]],
    'relations' => ['relations', ['models' => ['m_category0000']]],
    'media' => ['media', []],
    'gallery' => ['gallery', []],
]);

it('asks for images of the shape a field shows', function (): void {
    $source = new FakeSampleSource(assets: [SAMPLE_ASSET]);
    [$banner, $media] = sampleField('media', ['aspectRatio' => '16:9']);
    [$free] = sampleField('gallery');
    [$sharing, $seo] = sampleField('seo');
    $media->sample($banner, $source);
    $media->sample($free, $source);
    $seo->sample($sharing, $source);

    expect($source->aspectRatios)->toBe(['16:9', null, '40:21']);
});

it('makes a slug from the sample of its source field', function (): void {
    [$field, $type] = sampleField('slug', ['source' => 'f_title0000000']);

    expect($type->sample($field, new FakeSampleSource(siblings: ['f_title0000000' => 'Hello, Wörld!'])))->toBe('hello-world');
});

it('falls back to a path for a link whose models have no records', function (): void {
    [$field, $type] = sampleField('link', ['models' => ['m_category0000']]);

    expect($type->sample($field, new FakeSampleSource()))->toMatchArray(['type' => 'path']);
});

it('fits text to the length a field asks for', function (): void {
    [$short] = sampleField('text', [], ['length' => ['max' => 6]]);
    [$long] = sampleField('text', [], ['length' => ['min' => 20]]);
    [$free] = sampleField('text');

    expect(SampleLength::fit('Lorem ipsum', $short))->toBe('Lorem')
        ->and(SampleLength::fit('Lorem ipsum', $short, 3))->toBe('Lor')
        ->and(SampleLength::fit('Lorem ipsum', $long))->toBe('Lorem ipsum Lorem ipsum')
        ->and(SampleLength::fit('Lorem ipsum', $free))->toBe('Lorem ipsum')
        ->and(SampleLength::bounds($long))->toBe([20, null]);
});
