<?php

declare(strict_types=1);

use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\LockedFieldPackage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Duplicates a record as the fixture's admin.
 */
function duplicateRecord(ContentFixture $content, mixed $id): Response
{
    return operation($content->paths, $content->session, 'records.duplicate', ['id' => $id]);
}

it('copies the draft of a record into a new draft, in its languages', function (): void {
    $content = ContentFixture::create();
    $category = $content->record($content->categoryModel, ['name' => 'Tech']);
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'price' => 3, 'category' => $category], locales: ['ca', 'en']);
    operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['price' => 4]]);

    $copy = duplicateRecord($content, $id);

    expect($copy->getStatusCode())->toBe(200)
        ->and(json($copy, 'record.id'))->not->toBe($id)
        ->and(json($copy, 'record.model'))->toBe('news')
        ->and(json($copy, 'record.sample'))->toBeFalse()
        ->and(json($copy, 'record.status'))->toBe('draft')
        ->and(json($copy, 'record.published'))->toBeNull()
        ->and(json($copy, 'record.locales'))->toBe(['ca', 'en'])
        // The draft is copied, not the version sites see.
        ->and(json($copy, 'record.draft'))->toBe(['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'price' => 4, 'featured' => false, 'category' => $category])
        ->and(json(operation($content->paths, $content->session, 'records.get', ['id' => $id]), 'record.status'))->toBe('changed')
        ->and(json(operation($content->paths, $content->session, 'records.list', ['modelId' => $content->newsModel]), 'total'))->toBe(2);
});

it('keeps following every language when the original does', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola']], publish: false);

    expect(json(duplicateRecord($content, $id), 'record.locales'))->toBeNull();
});

it('names the values of unique fields as copies, or leaves them empty', function (): void {
    $content = ContentFixture::create();
    $content->addField($content->newsModel, ['apiKey' => 'slug', 'type' => 'slug', 'label' => 'Slug', 'localized' => true, 'validations' => ['unique' => true]]);
    $content->addField($content->newsModel, ['apiKey' => 'code', 'type' => 'text', 'label' => 'Code', 'validations' => ['unique' => true, 'length' => ['max' => 10]]]);
    $content->addField($content->newsModel, ['apiKey' => 'number', 'type' => 'number', 'label' => 'Number', 'validations' => ['unique' => true]]);
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola'], 'slug' => ['ca' => 'hola', 'en' => 'hello'], 'code' => 'A1', 'number' => 7], publish: false, locales: ['ca', 'en']);

    $first = duplicateRecord($content, $id);
    $second = duplicateRecord($content, $id);
    $third = duplicateRecord($content, $id);

    expect(json($first, 'record.draft'))->toBe(['title' => ['ca' => 'Hola'], 'featured' => false, 'slug' => ['ca' => 'hola-copy', 'en' => 'hello-copy'], 'code' => 'A1 (copy)'])
        ->and(json($second, 'record.draft.slug'))->toBe(['ca' => 'hola-copy-2', 'en' => 'hello-copy-2'])
        // `A1 (copy 2)` is longer than the field allows.
        ->and(json($second, 'record.draft'))->not->toHaveKey('code')
        ->and(json($third, 'record.draft.slug'))->toBe(['ca' => 'hola-copy-3', 'en' => 'hello-copy-3'])
        // A copy of a copy is named from the copy.
        ->and(json(duplicateRecord($content, json($first, 'record.id')), 'record.draft.slug'))->toBe(['ca' => 'hola-copy-copy', 'en' => 'hello-copy-copy']);
});

it('says what the copy still needs before it can be published', function (): void {
    $content = ContentFixture::create();
    operation($content->paths, $content->session, 'models.update', ['id' => $content->newsModel, 'incompleteDrafts' => true]);
    $id = $content->record($content->newsModel, ['price' => 1], publish: false, locales: ['ca']);

    expect(json(duplicateRecord($content, $id), 'incomplete'))->toBe(['title.ca' => 'required']);
});

it('does not copy singletons, missing records, or anything but a record ID', function (): void {
    $content = ContentFixture::create();
    $home = $content->record($content->pageModel, ['heading' => ['ca' => 'Inici']]);
    $denied = duplicateRecord($content, $home);

    expect($denied->getStatusCode())->toBe(403)
        ->and(json($denied, 'reason'))->toBe('singleton_exists')
        ->and(duplicateRecord($content, '019a8b7c-0000-7000-8000-000000000001')->getStatusCode())->toBe(404)
        ->and(json(duplicateRecord($content, 'nope'), 'errors'))->toBe(['id' => 'invalid'])
        ->and(json(duplicateRecord($content, null), 'errors'))->toBe(['id' => 'required']);
});

it('asks the record write rules about the values of the copy', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola'], 'price' => 3], publish: false, locales: ['ca']);
    testPackages([new LockedFieldPackage('price')]);

    expect(json(duplicateRecord($content, $id), 'errors'))->toBe(['price' => 'forbidden'])
        ->and(json(operation($content->paths, $content->session, 'records.list', ['modelId' => $content->newsModel]), 'total'))->toBe(1);
});
