<?php

declare(strict_types=1);

use Croon\Content\MissingTranslations;
use Croon\Tests\Support\ContentFixture;
use Croon\Users\Role;

it('counts the published records a language would show without required values', function (): void {
    $content = ContentFixture::create();
    $content->localeStatuses(['en' => 'hidden']);
    $catalanOnly = $content->record($content->newsModel, ['title' => ['ca' => 'Hola']]);
    $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']]);
    $content->record($content->newsModel, ['title' => ['ca' => 'Esborrany']], publish: false);
    $content->record($content->categoryModel, ['name' => 'Tech']);

    // The draft lacks English now, but the published version still has it.
    $changed = $content->record($content->newsModel, ['title' => ['ca' => 'Dos', 'en' => 'Two']]);
    operation($content->paths, $content->session, 'records.update', ['id' => $changed, 'version' => versionOf($content->paths, $changed), 'values' => ['title' => ['en' => null]]]);

    $check = operation($content->paths, $content->session, 'locales.check', ['code' => 'en']);

    expect($check->getStatusCode())->toBe(200)
        ->and(body($check))->toBe([
            'code' => 'en',
            'total' => 1,
            'models' => [['modelId' => $content->newsModel, 'count' => 1, 'samples' => [$catalanOnly]]],
        ])
        ->and(json(operation($content->paths, $content->session, 'locales.check', ['code' => 'es']), 'total'))->toBe(3);
});

it('keeps up to twenty samples of each model', function (): void {
    $content = ContentFixture::create();
    $content->localeStatuses(['en' => 'hidden']);

    foreach (range(1, MissingTranslations::SAMPLES + 2) as $number) {
        $content->record($content->newsModel, ['title' => ['ca' => "Notícia {$number}"]]);
    }

    $check = operation($content->paths, $content->session, 'locales.check', ['code' => 'en']);

    expect(json($check, 'total'))->toBe(MissingTranslations::SAMPLES + 2)
        ->and(json($check, 'models.0.count'))->toBe(MissingTranslations::SAMPLES + 2)
        ->and(json($check, 'models.0.samples'))->toHaveCount(MissingTranslations::SAMPLES);
});

it('checks languages for those who manage the schema, with a valid code', function (): void {
    $content = ContentFixture::create();
    createUser($content->paths, Role::Developer, 'dev@example.com');
    createUser($content->paths, Role::Editor, 'editor@example.com');
    $check = static fn(string $session, mixed $code): Symfony\Component\HttpFoundation\Response => operation($content->paths, $session, 'locales.check', ['code' => $code]);

    expect($check(signIn($content->paths, 'dev@example.com'), 'en')->getStatusCode())->toBe(200)
        ->and(json($check(signIn($content->paths, 'editor@example.com'), 'en'), 'reason'))->toBe('forbidden')
        ->and(json($check($content->session, 'EN'), 'errors'))->toBe(['code' => 'invalid'])
        ->and(json(operation($content->paths, $content->session, 'locales.check'), 'errors'))->toBe(['code' => 'required']);
});
