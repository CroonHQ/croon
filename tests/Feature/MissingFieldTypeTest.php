<?php

declare(strict_types=1);

use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\RatingPackage\RatingPackage;

/**
 * News with a `rating` field of a package's type, written while the
 * package was loaded, and one record rated 4; then the package is gone,
 * as when Pro is removed or no longer verifies.
 *
 * @return array{0: ContentFixture, 1: string, 2: string}
 */
function missingTypeFixture(): array
{
    testPackages([new RatingPackage()]);
    $content = ContentFixture::create();
    $rating = $content->addField($content->newsModel, [
        'apiKey' => 'rating',
        'type' => 'acme.rating',
        'label' => 'Rating',
        'required' => true,
        'validations' => ['acme.even' => true],
    ]);
    $record = $content->record($content->newsModel, ['title' => ['ca' => 'Notícia', 'en' => 'News'], 'rating' => 4]);
    testPackages([]);

    return [$content, $record, $rating];
}

it('keeps a field whose type is missing in the schema, and names the type', function (): void {
    [$content, , $rating] = missingTypeFixture();
    $schema = operation($content->paths, $content->session, 'schema.get');

    expect($schema->getStatusCode())->toBe(200)
        ->and(json($schema, 'missingTypes'))->toBe(['acme.rating'])
        ->and(testContainer($content->paths)->liveSchema()->load()->model($content->newsModel)?->field($rating)?->type)->toBe('acme.rating')
        ->and(json(operation($content->paths, $content->session, 'schema.status'), 'valid'))->toBeTrue();
});

it('neither serves nor accepts the values of a field whose type is missing', function (): void {
    [$content, $record] = missingTypeFixture();
    $token = $content->contentToken();

    expect(json(operation($content->paths, $content->session, 'records.get', ['id' => $record]), 'record.draft'))
        ->not->toHaveKey('rating')
        ->and(json($content->get("/api/content/news/{$record}", $token), 'data'))->not->toHaveKey('rating')
        ->and($content->get('/api/content/news?sort=rating', $token)->getStatusCode())->toBe(400);

    $changed = operation($content->paths, $content->session, 'records.update', ['id' => $record, 'version' => versionOf($content->paths, $record), 'values' => ['rating' => 6]]);

    expect($changed->getStatusCode())->toBe(422)
        ->and(json($changed, 'errors.rating'))->toBe('type_missing');
});

it('keeps the values of a field whose type is missing until the type is back', function (): void {
    [$content, $record] = missingTypeFixture();

    $saved = operation($content->paths, $content->session, 'records.update', ['id' => $record, 'version' => versionOf($content->paths, $record), 'values' => ['title' => ['ca' => 'Una altra', 'en' => 'Another']]]);
    $published = operation($content->paths, $content->session, 'records.publish', ['id' => $record]);
    $created = operation($content->paths, $content->session, 'records.create', ['modelId' => $content->newsModel, 'values' => ['title' => ['ca' => 'Nova', 'en' => 'New']], 'publish' => true]);
    testPackages([new RatingPackage()]);

    expect($saved->getStatusCode())->toBe(200)
        ->and($published->getStatusCode())->toBe(200)
        ->and($created->getStatusCode())->toBe(200)
        ->and(json(operation($content->paths, $content->session, 'records.get', ['id' => $record]), 'record.draft.rating'))->toBe(4)
        ->and(json(operation($content->paths, $content->session, 'schema.get'), 'missingTypes'))->toBe([]);
});

it('only lets a field whose type is missing be deleted', function (): void {
    [$content, , $rating] = missingTypeFixture();
    $updated = operation($content->paths, $content->session, 'fields.update', ['modelId' => $content->newsModel, 'id' => $rating, 'label' => 'Stars']);
    $converted = operation($content->paths, $content->session, 'fields.convert', ['modelId' => $content->newsModel, 'id' => $rating, 'type' => 'number']);
    $translated = operation($content->paths, $content->session, 'fields.convert', ['modelId' => $content->newsModel, 'id' => $rating, 'localized' => true]);
    $deleted = operation($content->paths, $content->session, 'fields.delete', ['modelId' => $content->newsModel, 'id' => $rating]);

    expect([$updated->getStatusCode(), json($updated, 'errors.type')])->toBe([422, 'missing'])
        ->and([$converted->getStatusCode(), json($converted, 'errors.type')])->toBe([422, 'missing'])
        ->and([$translated->getStatusCode(), json($translated, 'errors.type')])->toBe([422, 'missing'])
        ->and($deleted->getStatusCode())->toBe(200)
        ->and(json(operation($content->paths, $content->session, 'schema.get'), 'missingTypes'))->toBe([]);
});

it('still refuses a type nobody provides for a new field', function (): void {
    [$content] = missingTypeFixture();
    $created = operation($content->paths, $content->session, 'fields.create', ['modelId' => $content->newsModel, 'apiKey' => 'stars', 'type' => 'acme.rating', 'label' => 'Stars']);

    expect($created->getStatusCode())->toBe(422)
        ->and(json($created, 'errors.type'))->toBe('invalid');
});

it('keeps a block value of a field whose type is missing as its editor sends it back', function (): void {
    testPackages([new RatingPackage()]);
    $content = ContentFixture::create();
    $review = json(operation($content->paths, $content->session, 'models.create', ['apiKey' => 'review', 'kind' => 'block', 'label' => 'Review']), 'model.id');
    $reviewId = is_string($review) ? $review : '';
    $content->addField($reviewId, ['apiKey' => 'verdict', 'type' => 'text', 'label' => 'Verdict']);
    $content->addField($reviewId, ['apiKey' => 'stars', 'type' => 'acme.rating', 'label' => 'Stars', 'required' => true]);
    $content->addField($content->pageModel, ['apiKey' => 'reviews', 'type' => 'blocks', 'label' => 'Reviews', 'settings' => ['models' => [$reviewId]]]);
    $record = $content->record($content->pageModel, ['reviews' => [['type' => $reviewId, 'values' => ['verdict' => 'Good', 'stars' => 4]]]]);
    testPackages([]);

    $read = operation($content->paths, $content->session, 'records.get', ['id' => $record]);
    $block = ['id' => json($read, 'record.draft.reviews.0.id'), 'type' => $reviewId, 'values' => ['verdict' => 'Great', 'stars' => json($read, 'record.draft.reviews.0.values.stars')]];
    $saved = operation($content->paths, $content->session, 'records.update', ['id' => $record, 'version' => versionOf($content->paths, $record), 'values' => ['reviews' => [$block]], 'publish' => true]);

    expect($saved->getStatusCode())->toBe(200)
        ->and(json($content->get('/api/content/home'), 'data.reviews.0'))->toMatchArray(['type' => 'review', 'verdict' => 'Great'])
        ->and(json($content->get('/api/content/home'), 'data.reviews.0'))->not->toHaveKey('stars');

    testPackages([new RatingPackage()]);

    expect(json(operation($content->paths, $content->session, 'records.get', ['id' => $record]), 'record.draft.reviews.0.values.stars'))->toBe(4);
});

it('keeps the value of a field whose type is missing when a revision is restored', function (): void {
    [$content, $record] = missingTypeFixture();
    operation($content->paths, $content->session, 'records.update', ['id' => $record, 'version' => versionOf($content->paths, $record), 'values' => ['title' => ['ca' => 'Canviada', 'en' => 'Changed']]]);
    $revisions = json(operation($content->paths, $content->session, 'records.revisions', ['id' => $record]), 'revisions');
    $oldest = is_array($revisions) && is_array(end($revisions)) ? end($revisions)['id'] : null;

    $restored = operation($content->paths, $content->session, 'records.restoreRevision', ['id' => $oldest, 'version' => versionOf($content->paths, $record)]);
    testPackages([new RatingPackage()]);

    expect($restored->getStatusCode())->toBe(200)
        ->and(json(operation($content->paths, $content->session, 'records.get', ['id' => $record]), 'record.draft'))
        ->toMatchArray(['title' => ['ca' => 'Notícia', 'en' => 'News'], 'rating' => 4]);
});

it('takes no SEO fallback from a field whose type is missing', function (): void {
    testPackages([new RatingPackage()]);
    $content = ContentFixture::create();
    $tagline = $content->addField($content->newsModel, ['apiKey' => 'tagline', 'type' => 'acme.tagline', 'label' => 'Tagline']);
    $content->addField($content->newsModel, ['apiKey' => 'seo', 'type' => 'seo', 'label' => 'SEO']);
    $record = $content->record($content->newsModel, ['title' => ['ca' => 'Notícia', 'en' => 'News'], 'tagline' => 'Not for sites']);
    testPackages([]);

    $updated = operation($content->paths, $content->session, 'models.update', ['id' => $content->newsModel, 'seoFallbacks' => ['title' => $tagline, 'description' => $tagline]]);
    $served = $content->get("/api/content/news/{$record}", $content->contentToken());

    expect($updated->getStatusCode())->toBe(200)
        ->and((string) $served->getContent())->not->toContain('Not for sites')
        ->and(jsonText($served, 'data.seo.meta.title'))->toStartWith('Notícia');
});

it('keeps a field whose type is missing filterable for when its type is back', function (): void {
    [$content, $record] = missingTypeFixture();
    $token = $content->contentToken();

    $saved = operation($content->paths, $content->session, 'records.update', ['id' => $record, 'version' => versionOf($content->paths, $record), 'values' => ['title' => ['ca' => 'Una altra', 'en' => 'Another']], 'publish' => true]);
    testPackages([new RatingPackage()]);
    $found = static fn(string $filter): mixed => json($content->get("/api/content/news?filter[rating]={$filter}", $token), 'data.0.id');

    expect($saved->getStatusCode())->toBe(200)
        ->and($found('4'))->toBe($record)
        ->and($found('6'))->toBeNull();
});
