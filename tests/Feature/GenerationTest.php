<?php

declare(strict_types=1);

use Croon\Tests\Support\ContentFixture;
use Symfony\Component\HttpFoundation\Response;

/**
 * The fixture's content, and news with `summary`, a text generated from its
 * title and body.
 *
 * @return array{0: ContentFixture, 1: string}
 */
function generationContent(): array
{
    $content = ContentFixture::create();
    $summary = $content->addField($content->newsModel, [
        'apiKey' => 'summary',
        'type' => 'text',
        'label' => 'Summary',
        'generation' => ['fields' => [$content->fields['title'], $content->fields['body']], 'instruction' => ' Sum it up ', 'limit' => 160],
    ]);

    return [$content, $summary];
}

/**
 * Changes a field of the news model.
 *
 * @param  array<string, mixed>  $changes
 */
function changeNewsField(ContentFixture $content, string $fieldId, array $changes): Response
{
    return operation($content->paths, $content->session, 'fields.update', ['modelId' => $content->newsModel, 'id' => $fieldId] + $changes);
}

function newsSchemaFile(ContentFixture $content): string
{
    return (string) file_get_contents($content->paths->schema() . '/models/news.json');
}

it('stores how a field is generated, keeps it when another property changes, and removes it with null', function (): void {
    [$content, $summary] = generationContent();
    $kept = changeNewsField($content, $summary, ['label' => 'Abstract']);
    $unlimited = changeNewsField($content, $summary, ['generation' => ['fields' => [$content->fields['title']], 'instruction' => 'Sum it up', 'limit' => null]]);
    $removed = changeNewsField($content, $summary, ['generation' => null]);

    expect(json($kept, 'field.generation'))->toBe(['fields' => [$content->fields['title'], $content->fields['body']], 'instruction' => 'Sum it up', 'limit' => 160])
        ->and(json($unlimited, 'field.generation'))->toBe(['fields' => [$content->fields['title']], 'instruction' => 'Sum it up'])
        ->and(json($removed, 'field'))->not->toHaveKey('generation')
        ->and(newsSchemaFile($content))->not->toContain('"generation"');
});

it('keeps it when translation is turned on', function (): void {
    [$content, $summary] = generationContent();
    $translated = changeNewsField($content, $summary, ['localized' => true]);

    expect(json($translated, 'field.localized'))->toBeTrue()
        ->and(json($translated, 'field.generation.limit'))->toBe(160);
});

it('refuses a generation that cannot be', function (): void {
    [$content, $summary] = generationContent();
    $title = $content->fields['title'];
    $errors = static fn(string $field, mixed $generation): mixed => json(changeNewsField($content, $field, ['generation' => $generation]), 'errors');

    expect($errors($summary, 'Sum it up'))->toBe(['generation' => 'invalid'])
        ->and($errors($summary, ['limit' => 10]))->toBe(['generation.fields' => 'required', 'generation.instruction' => 'required'])
        ->and($errors($summary, ['fields' => [$title, $title], 'instruction' => 'Go']))->toBe(['generation.fields' => 'invalid'])
        ->and($errors($summary, ['fields' => [$title], 'instruction' => str_repeat('a', 1_001)]))->toBe(['generation.instruction' => 'too_long'])
        ->and($errors($summary, ['fields' => [$title], 'instruction' => 'Go', 'limit' => 0]))->toBe(['generation.limit' => 'invalid'])
        ->and($errors($summary, ['fields' => [$title], 'instruction' => 'Go', 'tone' => 'formal']))->toBe(['generation.tone' => 'unknown'])
        ->and($errors($summary, ['fields' => [$title, $summary, 'f_missing00000'], 'instruction' => 'Go']))->toBe(['generation.fields.1' => 'invalid_reference', 'generation.fields.2' => 'invalid_reference'])
        ->and($errors($content->fields['price'], ['fields' => [$title], 'instruction' => 'Go']))->toBe(['generation' => 'unsupported']);
});

it('never generates a field of a block, nor limits an SEO field', function (): void {
    [$content] = generationContent();
    $quote = jsonText(operation($content->paths, $content->session, 'models.create', ['apiKey' => 'quote', 'kind' => 'block', 'label' => 'Quote']), 'model.id');
    $author = $content->addField($quote, ['apiKey' => 'author', 'type' => 'text', 'label' => 'Author']);
    $inBlock = operation($content->paths, $content->session, 'fields.create', ['modelId' => $quote, 'apiKey' => 'line', 'type' => 'text', 'label' => 'Line', 'generation' => ['fields' => [$author], 'instruction' => 'Go']]);
    $seo = static fn(array $generation): Response => operation($content->paths, $content->session, 'fields.create', ['modelId' => $content->newsModel, 'apiKey' => 'seo', 'type' => 'seo', 'label' => 'SEO', 'generation' => $generation]);

    expect(json($inBlock, 'errors'))->toBe(['generation' => 'unsupported'])
        ->and(json($seo(['fields' => [$content->fields['title']], 'instruction' => 'Go', 'limit' => 60]), 'errors'))->toBe(['generation.limit' => 'unsupported'])
        ->and($seo(['fields' => [$content->fields['title']], 'instruction' => 'Go'])->getStatusCode())->toBe(200);
});

it('starts from the fields left when one is deleted, and from none no more', function (): void {
    [$content, $summary] = generationContent();
    $delete = static fn(string $field): Response => operation($content->paths, $content->session, 'fields.delete', ['modelId' => $content->newsModel, 'id' => $content->fields[$field]]);
    $delete('body');
    $left = json(changeNewsField($content, $summary, []), 'field.generation.fields');
    $delete('title');

    expect($left)->toBe([$content->fields['title']])
        ->and(newsSchemaFile($content))->not->toContain('"generation"');
});
