<?php

declare(strict_types=1);

use Croon\Media\AssetKind;
use Croon\Schema\FieldTypes\IndexKind;
use Croon\Schema\FieldTypes\IndexValue;
use Croon\Schema\FieldTypes\SeoType;
use Croon\Validation\ValidationFailed;

const SEO_IMAGE = '019a8b7c-0000-7000-8000-000000000001';

it('defaults its soft limits and refuses others', function (): void {
    $type = new SeoType();
    $errors = null;

    try {
        $type->normalizeSettings(['titleLimit' => 301, 'descriptionLimit' => '160', 'maxLength' => 10]);
    } catch (ValidationFailed $exception) {
        $errors = $exception->errors;
    }

    expect($type->normalizeSettings([]))->toBe(['titleLimit' => 70, 'descriptionLimit' => 160])
        ->and($type->normalizeSettings(['descriptionLimit' => 1000, 'titleLimit' => 60]))->toBe(['titleLimit' => 60, 'descriptionLimit' => 1000])
        ->and($errors)->toBe(['titleLimit' => 'invalid', 'descriptionLimit' => 'invalid', 'maxLength' => 'unknown']);
});

it('accepts SEO values and refuses what does not fit', function (mixed $value, ?string $error): void {
    expect((new SeoType())->validate($value, []))->toBe($error);
})->with([
    'every part' => [['title' => 'Hello', 'description' => 'A page', 'image' => SEO_IMAGE, 'noIndex' => true, 'canonical' => 'https://example.com/hello', 'twitterCard' => 'summary'], null],
    'a title only' => [['title' => 'Hello'], null],
    'empty parts' => [['title' => null, 'canonical' => '', 'noIndex' => false], null],
    'a title at the hard limit' => [['title' => str_repeat('a', 300)], null],
    'a title over the hard limit' => [['title' => str_repeat('a', 301)], 'too_long'],
    'a description over the hard limit' => [['description' => str_repeat('a', 1001)], 'too_long'],
    'a list' => [['Hello'], 'invalid'],
    'text' => ['Hello', 'invalid'],
    'an unknown part' => [['title' => 'Hello', 'keywords' => 'a, b'], 'invalid'],
    'an image that is no ID' => [['image' => 'photo.jpg'], 'invalid'],
    'a relative canonical address' => [['canonical' => '/hello'], 'invalid'],
    'a canonical address of another scheme' => [['canonical' => 'ftp://example.com/hello'], 'invalid'],
    'noIndex that is no boolean' => [['noIndex' => 'yes'], 'invalid'],
    'an unknown card' => [['twitterCard' => 'player'], 'invalid'],
    'a title that is no text' => [['title' => 12], 'invalid'],
]);

it('stores values on one line, in order, without empty parts', function (): void {
    $type = new SeoType();

    expect($type->normalizeValue(['twitterCard' => 'summary', 'title' => "  Hello\n world ", 'noIndex' => false, 'canonical' => '', 'description' => ' '], []))
        ->toBe(['title' => 'Hello world', 'twitterCard' => 'summary'])
        ->and($type->normalizeValue(['noIndex' => true], []))->toBe(['noIndex' => true])
        ->and($type->normalizeValue(['title' => '  ', 'noIndex' => false], []))->toBeNull();
});

it('references its image as an image asset, indexed but not filterable', function (): void {
    $type = new SeoType();
    $value = ['title' => 'Hello', 'image' => SEO_IMAGE];

    expect($type->assetRules([])->kinds)->toBe([AssetKind::Image])
        ->and($type->assetIds($value, []))->toBe([SEO_IMAGE])
        ->and($type->assetIds(['title' => 'Hello'], []))->toBe([])
        ->and($type->withAssets($value, static fn(string $id): array => ['id' => $id, 'kind' => 'image'], []))
        ->toBe(['image' => ['id' => SEO_IMAGE, 'kind' => 'image'], 'title' => 'Hello'])
        ->and($type->indexKind())->toBe(IndexKind::None)
        ->and($type->index($value, []))->toEqual([IndexValue::text(SEO_IMAGE)])
        ->and($type->indexQuery(SEO_IMAGE, []))->toBeNull()
        ->and($type->editors([]))->toBe(['seo'])
        ->and($type->acceptsDefault())->toBeFalse()
        ->and($type->canBeTitle())->toBeFalse()
        ->and($type->canBeListColumn())->toBeFalse();
});
