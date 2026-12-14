<?php

declare(strict_types=1);

use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\MediaFiles;

/**
 * The fixture's content with a `cover` (one image) and a translated
 * `attachments` gallery of documents on news, and a public `photos`
 * gallery on categories.
 *
 * @return array{0: ContentFixture, 1: array{cover: string, attachments: string, photos: string}}
 */
function mediaContent(): array
{
    $content = ContentFixture::create();
    $fields = [
        'cover' => $content->addField($content->newsModel, ['apiKey' => 'cover', 'type' => 'media', 'label' => 'Cover', 'settings' => ['maxSize' => 1_000_000, 'aspectRatio' => '16:9']]),
        'attachments' => $content->addField($content->newsModel, ['apiKey' => 'attachments', 'type' => 'gallery', 'label' => 'Attachments', 'localized' => true, 'settings' => ['kinds' => ['document']]]),
        'photos' => $content->addField($content->categoryModel, ['apiKey' => 'photos', 'type' => 'gallery', 'label' => 'Photos']),
    ];

    return [$content, $fields];
}

it('stores media fields with their settings', function (): void {
    [$content] = mediaContent();
    $models = (array) json(operation($content->paths, $content->session, 'schema.get'), 'models');
    $newsModel = array_column($models, null, 'apiKey')['news'] ?? [];
    $news = array_column(is_array($newsModel) && is_array($newsModel['fields'] ?? null) ? $newsModel['fields'] : [], null, 'apiKey');
    $setting = static fn(string $field, string $path): mixed => array_reduce(
        explode('.', $path),
        static fn(mixed $value, string $key): mixed => is_array($value) ? $value[$key] ?? null : null,
        $news[$field] ?? null,
    );
    $invalid = operation($content->paths, $content->session, 'fields.create', [
        'modelId' => $content->newsModel,
        'apiKey' => 'broken',
        'type' => 'gallery',
        'label' => 'Broken',
        'settings' => ['kinds' => [], 'minSize' => 10, 'maxSize' => 5, 'aspectRatio' => 'wide', 'formats' => ['jpg']],
    ]);

    expect($setting('cover', 'settings'))->toBe(['kinds' => ['image'], 'maxSize' => 1_000_000, 'aspectRatio' => '16:9'])
        ->and($setting('cover', 'presentation.editor'))->toBe('library')
        ->and($setting('attachments', 'settings'))->toBe(['kinds' => ['document']])
        ->and(json($invalid, 'errors'))->toBe([
            'settings.aspectRatio' => 'invalid',
            'settings.kinds' => 'required',
            'settings.maxSize' => 'invalid',
            'settings.formats' => 'unknown',
        ]);
});

it('links existing assets of the kinds and sizes a field accepts', function (): void {
    [$content] = mediaContent();
    $paths = $content->paths;
    $photo = MediaFiles::asset($paths, $content->session, 'photo.jpg', MediaFiles::jpeg());
    $pdf = MediaFiles::asset($paths, $content->session, 'guide.pdf', "%PDF-1.4\n%%EOF\n");
    $save = static fn(array $values): mixed => json(operation($paths, $content->session, 'records.create', [
        'modelId' => $content->newsModel,
        'values' => ['title' => ['ca' => 'Hola']] + $values,
    ]), 'errors');

    expect($save(['cover' => $pdf]))->toBe(['cover' => 'kind_not_allowed'])
        ->and($save(['cover' => '019a8b7c-0000-7000-8000-000000000000']))->toBe(['cover' => 'invalid_reference'])
        ->and($save(['cover' => 'photo.jpg']))->toBe(['cover' => 'invalid'])
        ->and($save(['attachments' => ['ca' => [$pdf, $pdf]]]))->toBe(['attachments.ca' => 'invalid'])
        ->and($save(['attachments' => ['ca' => [$photo]]]))->toBe(['attachments' => 'kind_not_allowed'])
        ->and($save(['cover' => $photo, 'attachments' => ['ca' => [$pdf]]]))->toBeNull();
});

it('refuses files larger or smaller than a field allows', function (): void {
    [$content] = mediaContent();
    $content->addField($content->newsModel, ['apiKey' => 'thumb', 'type' => 'media', 'label' => 'Thumb', 'settings' => ['minSize' => 1, 'maxSize' => 100]]);
    $photo = MediaFiles::asset($content->paths, $content->session, 'photo.jpg', MediaFiles::jpeg());
    $response = operation($content->paths, $content->session, 'records.create', ['modelId' => $content->newsModel, 'values' => ['thumb' => $photo]]);

    expect(json($response, 'errors'))->toBe(['thumb' => 'file_too_large']);
});

it('refuses SVGs where a field does not accept them, and keeps those already linked', function (): void {
    [$content, $fields] = mediaContent();
    $paths = $content->paths;
    $session = $content->session;
    $svg = MediaFiles::asset($paths, $session, 'logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 8 8"><circle r="4"/></svg>');
    $photo = MediaFiles::asset($paths, $session, 'photo.jpg', MediaFiles::jpeg());
    $save = static fn(string $id, array $values): mixed => json(operation($paths, $session, 'records.update', ['id' => $id, 'version' => versionOf($paths, $id), 'values' => ['title' => ['ca' => 'Hola']] + $values]), 'errors');
    $record = jsonText(operation($paths, $session, 'records.create', ['modelId' => $content->newsModel, 'values' => ['title' => ['ca' => 'Hola'], 'cover' => $svg]]), 'record.id');

    // Accepted unless the field says otherwise; then refused as a sharing image refuses it.
    $hash = json(operation($paths, $session, 'schema.get'), 'hash');
    $unchanged = operation($paths, $session, 'fields.update', ['modelId' => $content->newsModel, 'id' => $fields['cover'], 'settings' => ['maxSize' => 1_000_000, 'aspectRatio' => '16:9', 'svg' => true]]);
    expect($unchanged->getStatusCode())->toBe(200)
        ->and(json($unchanged, 'field.settings'))->toBe(['kinds' => ['image'], 'maxSize' => 1_000_000, 'aspectRatio' => '16:9'])
        ->and(json(operation($paths, $session, 'schema.get'), 'hash'))->toBe($hash);

    $refusing = operation($paths, $session, 'fields.update', ['modelId' => $content->newsModel, 'id' => $fields['cover'], 'settings' => ['maxSize' => 1_000_000, 'svg' => false]]);
    $content->addField($content->newsModel, ['apiKey' => 'logos', 'type' => 'gallery', 'label' => 'Logos', 'settings' => ['svg' => false]]);

    expect(json($refusing, 'field.settings'))->toBe(['kinds' => ['image'], 'svg' => false, 'maxSize' => 1_000_000])
        // The SVG linked before stays when the record is saved again.
        ->and($save($record, ['cover' => $svg]))->toBeNull()
        ->and($save($record, ['logos' => [$svg]]))->toBe(['logos' => 'unsupported_type'])
        ->and($save($record, ['logos' => [$photo]]))->toBeNull()
        ->and(json(operation($paths, $session, 'records.create', ['modelId' => $content->newsModel, 'values' => ['cover' => $svg]]), 'errors'))->toBe(['cover' => 'unsupported_type']);
});

it('accepts only the extensions a field names, when it names some', function (): void {
    [$content, $fields] = mediaContent();
    $paths = $content->paths;
    $session = $content->session;
    $vtt = MediaFiles::asset($paths, $session, 'talk.vtt', "WEBVTT\n\n00:00.000 --> 00:02.000\nHello\n");
    $pdf = MediaFiles::asset($paths, $session, 'guide.pdf', "%PDF-1.4\n%%EOF\n");
    $glb = MediaFiles::asset($paths, $session, 'chair.glb', "glTF\x02\0\0\0binary");
    $create = static fn(string $name, array $settings): mixed => operation($paths, $session, 'fields.create', ['modelId' => $content->newsModel, 'apiKey' => $name, 'type' => 'media', 'label' => $name, 'settings' => $settings]);
    $save = static fn(array $values): mixed => json(operation($paths, $session, 'records.create', ['modelId' => $content->newsModel, 'values' => ['title' => ['ca' => 'Hola']] + $values]), 'errors');

    expect(json($create('captions', ['kinds' => ['document'], 'extensions' => ['.VTT', 'srt']]), 'field.settings'))->toBe(['kinds' => ['document'], 'extensions' => ['vtt', 'srt']])
        ->and(json($create('shape', ['kinds' => ['file'], 'extensions' => ['glb']]), 'field.settings'))->toBe(['kinds' => ['file'], 'extensions' => ['glb']])
        ->and(json($create('any', ['kinds' => ['file'], 'extensions' => []]), 'field.settings'))->toBe(['kinds' => ['file']])
        ->and(json($create('mixed', ['kinds' => ['document'], 'extensions' => ['glb']]), 'errors'))->toBe(['settings.extensions' => 'outside_kinds'])
        ->and(json($create('pages', ['kinds' => ['file'], 'extensions' => ['php']]), 'errors'))->toBe(['settings.extensions' => 'invalid'])
        ->and(json($create('odd', ['kinds' => ['file'], 'extensions' => 'glb']), 'errors'))->toBe(['settings.extensions' => 'invalid'])
        ->and($save(['captions' => $pdf]))->toBe(['captions' => 'extension_not_allowed'])
        ->and($save(['captions' => $glb]))->toBe(['captions' => 'kind_not_allowed'])
        ->and($save(['cover' => $glb]))->toBe(['cover' => 'kind_not_allowed'])
        ->and($save(['attachments' => ['ca' => [$glb]]]))->toBe(['attachments' => 'kind_not_allowed'])
        ->and($save(['captions' => $vtt, 'shape' => $glb, 'any' => $glb]))->toBeNull();

    // A file held there is only replaced by one the field takes.
    $replace = static fn(string $id, string $name, string $bytes): mixed => json(operation($paths, $session, 'assets.replace', ['id' => $id, 'upload' => MediaFiles::upload($paths, $session, $name, $bytes)]), 'errors');

    expect($replace($vtt, 'other.pdf', "%PDF-1.4\n%%EOF\n2"))->toBe(['upload' => 'extension_not_allowed'])
        ->and($replace($vtt, 'other.vtt', "WEBVTT\n\n00:00.000 --> 00:02.000\nBye\n"))->toBeNull()
        ->and($replace($pdf, 'free.vtt', "WEBVTT\n\n00:00.000 --> 00:03.000\nFree\n"))->toBeNull();

    // The picker lists only what the field takes.
    $list = static fn(mixed $extensions): mixed => operation($paths, $session, 'assets.list', ['extensions' => $extensions]);

    expect(json($list(['glb']), 'total'))->toBe(1)
        ->and(json($list(['glb', 'vtt']), 'total'))->toBe(3)
        ->and(json($list(['lb']), 'total'))->toBe(0)
        ->and(json($list(['a.b']), 'errors'))->toBe(['extensions' => 'invalid']);
});

it('replaces a file held where SVGs are refused only by another kind of image', function (): void {
    [$content, $fields] = mediaContent();
    $paths = $content->paths;
    $session = $content->session;
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 8 8"><circle r="4"/></svg>';
    operation($paths, $session, 'fields.update', ['modelId' => $content->newsModel, 'id' => $fields['cover'], 'settings' => ['svg' => false]]);
    $block = jsonText(operation($paths, $session, 'models.create', ['apiKey' => 'logoStrip', 'kind' => 'block', 'label' => 'Logo strip']), 'model.id');
    $content->addField($block, ['apiKey' => 'logo', 'type' => 'media', 'label' => 'Logo', 'settings' => ['svg' => false]]);
    $content->addField($content->newsModel, ['apiKey' => 'sections', 'type' => 'blocks', 'label' => 'Sections', 'settings' => ['models' => [$block]]]);
    $cover = MediaFiles::asset($paths, $session, 'cover.jpg', MediaFiles::jpeg());
    $logo = MediaFiles::asset($paths, $session, 'logo.jpg', MediaFiles::jpeg());
    $saved = operation($paths, $session, 'records.create', ['modelId' => $content->newsModel, 'values' => [
        'title' => ['ca' => 'Hola'],
        'cover' => $cover,
        'sections' => [['type' => $block, 'values' => ['logo' => $logo]]],
    ]]);
    $replace = static fn(string $id, string $name, string $bytes): mixed => operation($paths, $session, 'assets.replace', ['id' => $id, 'upload' => MediaFiles::upload($paths, $session, $name, $bytes)]);

    expect($saved->getStatusCode())->toBe(200)
        ->and(json($replace($cover, 'cover.svg', $svg), 'errors'))->toBe(['upload' => 'unsupported_type'])
        ->and(json($replace($logo, 'logo.svg', $svg), 'errors'))->toBe(['upload' => 'unsupported_type'])
        ->and(json($replace($cover, 'cover.png', MediaFiles::png()), 'asset.mime'))->toBe('image/png')
        ->and(json($replace($logo, 'logo.png', MediaFiles::png()), 'asset.mime'))->toBe('image/png');
});

it('checks the SVG setting of media fields', function (): void {
    [$content] = mediaContent();
    $create = static fn(array $settings): mixed => operation($content->paths, $content->session, 'fields.create', [
        'modelId' => $content->newsModel, 'apiKey' => 'files', 'type' => 'media', 'label' => 'Files', 'settings' => $settings,
    ]);

    expect(json($create(['svg' => 'no']), 'errors'))->toBe(['settings.svg' => 'invalid'])
        // Without images, there is nothing to refuse.
        ->and(json($create(['kinds' => ['document'], 'svg' => false]), 'field.settings'))->toBe(['kinds' => ['document']]);
});

it('serves media fields as assets with URLs, sizes, and texts in the language asked for', function (): void {
    [$content] = mediaContent();
    $paths = $content->paths;
    $photo = MediaFiles::asset($paths, $content->session, 'Sunset.jpg', MediaFiles::jpeg(700, 400));
    $small = MediaFiles::asset($paths, $content->session, 'dot.png', MediaFiles::png(100, 100));
    $pdf = MediaFiles::asset($paths, $content->session, 'guide.pdf', "%PDF-1.4\n%%EOF\n");
    operation($paths, $content->session, 'assets.update', ['id' => $photo, 'alt' => ['ca' => 'Posta de sol', 'en' => 'Sunset'], 'title' => ['ca' => 'Vespre'], 'focalPoint' => ['x' => 0.2, 'y' => 0.5]]);
    $category = $content->record($content->categoryModel, ['name' => 'Travel', 'photos' => [$small, $photo]]);
    $news = $content->record($content->newsModel, [
        'title' => ['ca' => 'Hola', 'en' => 'Hello'],
        'cover' => $photo,
        'category' => $category,
        'attachments' => ['ca' => [$pdf]],
    ]);
    $token = $content->contentToken();
    $english = $content->get("/api/content/news/{$news}?locale=en&include=category", $token);
    $catalan = $content->get("/api/content/news/{$news}", $token);
    $cover = (array) json($english, 'data.cover');
    $base = 'http://localhost';

    expect($cover)->toMatchArray([
        'id' => $photo,
        'kind' => 'image',
        'mime' => 'image/jpeg',
        'name' => 'sunset.jpg',
        'url' => "{$base}/media/{$photo}/r2/sunset.jpg",
        'width' => 700,
        'height' => 400,
        'alt' => 'Sunset',
        // No English title: the primary language's.
        'title' => 'Vespre',
        'focalPoint' => ['x' => 0.2, 'y' => 0.5],
        'srcset' => [
            'image/webp' => "{$base}/media/{$photo}/r2/w160/sunset.webp 160w, {$base}/media/{$photo}/r2/w320/sunset.webp 320w, {$base}/media/{$photo}/r2/w640/sunset.webp 640w",
            'image/jpeg' => "{$base}/media/{$photo}/r2/w160/sunset.jpg 160w, {$base}/media/{$photo}/r2/w320/sunset.jpg 320w, {$base}/media/{$photo}/r2/w640/sunset.jpg 640w",
        ],
        'urlTemplate' => "{$base}/media/{$photo}/r2/{variant}/sunset.{format}",
    ])
        ->and(json($catalan, 'data.cover.alt'))->toBe('Posta de sol')
        // The English attachments fall back to the primary language's.
        ->and(array_column((array) json($english, 'data.attachments'), 'id'))->toBe([$pdf])
        ->and(json($english, 'data.attachments.0'))->toMatchArray(['kind' => 'document', 'srcset' => null, 'urlTemplate' => null, 'focalPoint' => null])
        // Included records resolve their media too, in order.
        ->and(array_column((array) json($english, 'data.category.photos'), 'id'))->toBe([$small, $photo])
        ->and(json($english, 'data.category.photos.0.srcset'))->toBeNull()
        ->and(json($content->get('/api/content/category?filter[photos][exists]=true'), 'meta.total'))->toBe(1)
        ->and(json($content->get("/api/content/category?filter[photos]={$small}"), 'meta.total'))->toBe(1);
});

it('makes allowed derived sizes on first request and leaves them to the web server after', function (): void {
    [$content] = mediaContent();
    $paths = $content->paths;
    $photo = MediaFiles::asset($paths, $content->session, 'photo.jpg', MediaFiles::jpegWithMetadata(6, 800, 400));
    $first = request('GET', "/media/{$photo}/r1/w320/photo.webp", $paths->root);
    $file = $paths->media("{$photo}/r1/w320/photo.webp");
    $crop = request('GET', "/media/{$photo}/r1/w160-16x9/photo.jpg", $paths->root);
    $size = getimagesize($paths->media("{$photo}/r1/w160-16x9/photo.jpg"));

    expect($first->getStatusCode())->toBe(200)
        ->and($first->headers->get('Content-Type'))->toBe('image/webp')
        ->and($first->headers->get('Cache-Control'))->toContain('max-age=31536000')
        ->and($first->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and(is_file($file))->toBeTrue()
        // Turned the right way up: 400 wide and 800 high, so 320 × 640.
        ->and(array_slice((array) getimagesize($file), 0, 2))->toBe([320, 640])
        ->and($crop->getStatusCode())->toBe(200)
        ->and(is_array($size) ? [$size[0], $size[1]] : null)->toBe([160, 90]);
});

it('refuses sizes, formats, and names that do not exist', function (string $path): void {
    [$content] = mediaContent();
    $photo = MediaFiles::asset($content->paths, $content->session, 'photo.jpg', MediaFiles::jpeg(700, 400));
    $pdf = MediaFiles::asset($content->paths, $content->session, 'guide.pdf', "%PDF-1.4\n%%EOF\n");

    expect(request('GET', strtr($path, ['{photo}' => $photo, '{pdf}' => $pdf]), $content->paths->root)->getStatusCode())->toBe(404)
        ->and(glob($content->paths->media("{$photo}/r1/*"), GLOB_ONLYDIR))->toBe([]);
})->with([
    'a width not allowed' => ['/media/{photo}/r1/w500/photo.webp'],
    'wider than the original' => ['/media/{photo}/r1/w960/photo.webp'],
    'an aspect not allowed' => ['/media/{photo}/r1/w160-7x5/photo.webp'],
    'a format not allowed' => ['/media/{photo}/r1/w160/photo.gif'],
    'a document' => ['/media/{pdf}/r1/w160/guide.webp'],
    'an unknown asset' => ['/media/019a8b7c-0000-7000-8000-000000000000/r1/w160/photo.webp'],
]);

it('lists where an asset is used and refuses to delete it while used', function (): void {
    [$content] = mediaContent();
    $paths = $content->paths;
    $photo = MediaFiles::asset($paths, $content->session, 'photo.jpg', MediaFiles::jpeg());
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'cover' => $photo]);
    $usage = operation($paths, $content->session, 'assets.usage', ['id' => $photo]);
    $refused = operation($paths, $content->session, 'assets.delete', ['id' => $photo]);
    operation($paths, $content->session, 'records.update', ['id' => $news, 'version' => versionOf($paths, $news), 'values' => ['cover' => null]]);
    $stillPublished = operation($paths, $content->session, 'assets.delete', ['id' => $photo]);
    operation($paths, $content->session, 'records.publish', ['id' => $news]);
    $deleted = operation($paths, $content->session, 'assets.delete', ['id' => $photo]);

    expect(json($usage, 'total'))->toBe(1)
        ->and(json($usage, 'links.0.record.id'))->toBe($news)
        ->and(json($usage, 'links.0.modelId'))->toBe($content->newsModel)
        ->and($refused->getStatusCode())->toBe(409)
        ->and(json($refused, 'reason'))->toBe('in_use')
        ->and(json($refused, 'usage.total'))->toBe(1)
        ->and(json($refused, 'usage.links.0.record.id'))->toBe($news)
        ->and(json($stillPublished, 'reason'))->toBe('in_use')
        ->and(json($deleted, 'deleted'))->toBeTrue()
        ->and(is_dir($paths->media($photo)))->toBeFalse()
        ->and(operation($paths, $content->session, 'assets.get', ['id' => $photo])->getStatusCode())->toBe(404);
});

it('counts records a role cannot read as uses without listing them', function (): void {
    [$content] = mediaContent();
    $paths = $content->paths;
    $photo = MediaFiles::asset($paths, $content->session, 'photo.jpg', MediaFiles::jpeg());
    $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'cover' => $photo]);
    $role = jsonText(operation($paths, $content->session, 'roles.create', [
        'name' => 'Categories',
        'permissions' => ['content.manage', 'media.manage'],
        'scope' => ['models' => [['modelId' => $content->categoryModel, 'actions' => ['read', 'edit']]], 'locales' => null],
    ]), 'role.id');
    createUser($paths, $role, 'grace@example.com');
    $session = signIn($paths, 'grace@example.com');
    $refused = operation($paths, $session, 'assets.delete', ['id' => $photo]);

    expect(json(operation($paths, $session, 'assets.usage', ['id' => $photo]), 'total'))->toBe(0)
        ->and($refused->getStatusCode())->toBe(409)
        ->and(json($refused, 'usage'))->toBe(['links' => [], 'total' => 0, 'settings' => []]);
});
