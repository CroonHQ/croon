<?php

declare(strict_types=1);

use Croon\Schema\Field;
use Croon\Schema\Locale;
use Croon\Schema\LocaleStatus;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Schema\ModelOrder;
use Croon\Schema\Navigation;
use Croon\Schema\PendingChange;
use Croon\Schema\Presentation;
use Croon\Schema\Schema;
use Croon\Schema\SchemaDiff;

/**
 * @param  array<string, mixed>  $validations
 */
function diffField(
    string $id = 'f_title0000000',
    string $apiKey = 'title',
    string $type = 'text',
    ?string $label = null,
    bool $required = false,
    bool $localized = false,
    mixed $default = null,
    array $validations = [],
    ?Presentation $presentation = null,
): Field {
    return new Field($id, $apiKey, $type, $label ?? ucfirst($apiKey), $required, $localized, $default, [], $validations, $presentation ?? new Presentation('', '', 'input'));
}

/**
 * @param  list<Field>  $fields
 */
function diffModel(
    string $id = 'm_news00000000',
    string $apiKey = 'news',
    array $fields = [],
    ModelKind $kind = ModelKind::Collection,
    ?string $label = null,
    bool $publicRead = false,
): Model {
    return new Model($id, $apiKey, $kind, $label ?? ucfirst($apiKey), '', $fields, $publicRead);
}

/**
 * The changes as the admin API answers them.
 *
 * @return list<array{kind: string, touchesData: bool, needsMigration: bool, covered: bool, migration: string|null, model: array<string, mixed>|null, field: array{id: string, apiKey: string, label: string, type: string, settings: object}|null, locale: array{code: string, name: string, status: string}|null, details: list<array{property: string, from?: mixed, to?: mixed, fromSettings?: object, toSettings?: object}>}>
 */
function diffOf(Schema $applied, Schema $current): array
{
    return array_map(static fn(PendingChange $change): array => $change->jsonSerialize(), SchemaDiff::compare($applied, $current));
}

it('finds no changes between equal schemas', function (): void {
    $schema = new Schema([diffModel(fields: [diffField()])]);

    expect(SchemaDiff::compare($schema, $schema))->toBe([]);
});

it('lists language changes, the primary language on its own', function (): void {
    $applied = new Schema(locales: [new Locale('en', 'English'), new Locale('ca', 'Català'), new Locale('fr', 'Français')]);
    $current = new Schema(locales: [new Locale('ca', 'Catalan'), new Locale('en', 'English', LocaleStatus::Hidden), new Locale('es', 'Español')]);

    $changes = diffOf($applied, $current);

    expect(array_column($changes, 'kind'))->toBe(['locale.primaryChanged', 'locale.changed', 'locale.changed', 'locale.added', 'locale.removed'])
        ->and(array_column($changes, 'touchesData'))->toBe([false, false, false, false, true])
        ->and($changes[0]['details'])->toBe([['property' => 'primary', 'from' => 'en', 'to' => 'ca']])
        ->and($changes[1]['locale'])->toBe(['code' => 'ca', 'name' => 'Catalan', 'status' => 'public'])
        ->and($changes[1]['details'])->toBe([['property' => 'name', 'from' => 'Català', 'to' => 'Catalan']])
        ->and($changes[2]['details'])->toBe([['property' => 'status', 'from' => 'public', 'to' => 'hidden']])
        ->and($changes[4]['locale'])->toBe(['code' => 'fr', 'name' => 'Français', 'status' => 'public']);
});

it('lists languages put in another order after the primary one', function (): void {
    $applied = new Schema(locales: [new Locale('en', 'English'), new Locale('ca', 'Català'), new Locale('es', 'Español')]);
    $current = new Schema(locales: [new Locale('en', 'English'), new Locale('es', 'Español'), new Locale('ca', 'Català')]);

    expect(diffOf($applied, $current))->toBe([[
        'kind' => 'locales.reordered',
        'touchesData' => false,
        'needsMigration' => false,
        'covered' => false,
        'migration' => null,
        'model' => null,
        'field' => null,
        'locale' => null,
        'details' => [['property' => 'order', 'from' => ['ca', 'es'], 'to' => ['es', 'ca']]],
    ]]);
});

it('lists the other languages put in another order when the primary one changes too', function (): void {
    $applied = new Schema(locales: [new Locale('en', 'English'), new Locale('ca', 'Català'), new Locale('es', 'Español'), new Locale('fr', 'Français')]);
    $current = new Schema(locales: [new Locale('ca', 'Català'), new Locale('en', 'English'), new Locale('fr', 'Français'), new Locale('es', 'Español')]);

    $changes = diffOf($applied, $current);

    expect(array_column($changes, 'kind'))->toBe(['locale.primaryChanged', 'locales.reordered'])
        ->and($changes[1]['details'])->toBe([['property' => 'order', 'from' => ['es', 'fr'], 'to' => ['fr', 'es']]]);
});

it('lists models added and removed, with what touches data', function (): void {
    $applied = new Schema([diffModel(), diffModel('m_page00000000', 'page')]);
    $current = new Schema([diffModel(), diffModel('m_event0000000', 'event')]);

    $changes = diffOf($applied, $current);

    expect(array_column($changes, 'kind'))->toBe(['model.added', 'model.removed'])
        ->and(array_column($changes, 'touchesData'))->toBe([false, true])
        ->and($changes[0]['model'])->toBe(['id' => 'm_event0000000', 'apiKey' => 'event', 'label' => 'Event', 'kind' => 'collection', 'publicRead' => false, 'fields' => []])
        ->and($changes[1]['model'])->toBe(['id' => 'm_page00000000', 'apiKey' => 'page', 'label' => 'Page', 'kind' => 'collection', 'publicRead' => false]);
});

it('matches by ID, so a renamed model or field is a rename', function (): void {
    $applied = new Schema([diffModel(fields: [diffField()])]);
    $current = new Schema([diffModel(apiKey: 'articles', fields: [diffField(apiKey: 'headline')], label: 'Articles')]);

    $changes = diffOf($applied, $current);

    expect(array_column($changes, 'kind'))->toBe(['model.changed', 'model.changed', 'field.changed', 'field.changed'])
        ->and(array_column($changes, 'touchesData'))->toBe([false, false, false, false])
        ->and(array_column($changes, 'details'))->toBe([
            [['property' => 'apiKey', 'from' => 'news', 'to' => 'articles']],
            [['property' => 'label', 'from' => 'News', 'to' => 'Articles']],
            [['property' => 'apiKey', 'from' => 'title', 'to' => 'headline']],
            [['property' => 'label', 'from' => 'Title', 'to' => 'Headline']],
        ])
        ->and($changes[2]['field'])->toEqual(['id' => 'f_title0000000', 'apiKey' => 'headline', 'label' => 'Headline', 'type' => 'text', 'settings' => (object) []]);
});

it('sees a removal and an addition when the ID changes, even with the same API name', function (): void {
    $applied = new Schema([diffModel(fields: [diffField()])]);
    $current = new Schema([diffModel(fields: [diffField('f_other0000000')])]);

    expect(array_column(diffOf($applied, $current), 'kind'))->toBe(['field.added', 'field.removed']);
});

it('lists each changed property of a model as its own change', function (): void {
    $applied = new Schema([diffModel(fields: [diffField(), diffField('f_body00000000', 'body')])]);
    $current = new Schema([diffModel(fields: [diffField('f_body00000000', 'body'), diffField()], kind: ModelKind::Singleton, publicRead: true)]);

    $changes = diffOf($applied, $current);

    expect(array_column($changes, 'kind'))->toBe(['model.changed', 'model.changed', 'model.changed'])
        ->and(array_column($changes, 'details'))->toBe([
            [['property' => 'kind', 'from' => 'collection', 'to' => 'singleton']],
            [['property' => 'publicRead', 'from' => false, 'to' => true]],
            [['property' => 'fieldOrder']],
        ])
        ->and(array_column($changes, 'touchesData'))->toBe([true, false, false])
        ->and(array_column($changes, 'needsMigration'))->toBe([true, false, false]);
});

it('says which field changes touch data and which need a migration', function (Field $field, array $details, bool $touchesData, bool $needsMigration): void {
    $applied = new Schema([diffModel(fields: [diffField()])]);
    $current = new Schema([diffModel(fields: [$field])]);

    $found = diffOf($applied, $current);

    expect($found)->toHaveCount(1)
        ->and($found[0]['kind'])->toBe('field.changed')
        ->and($found[0]['details'])->toEqual($details)
        ->and($found[0]['touchesData'])->toBe($touchesData)
        ->and($found[0]['needsMigration'])->toBe($needsMigration);
})->with([
    'type' => [diffField(type: 'longText'), [['property' => 'type', 'from' => 'text', 'to' => 'longText', 'fromSettings' => (object) [], 'toSettings' => (object) []]], true, true],
    'translation on' => [diffField(localized: true), [['property' => 'localized', 'from' => false, 'to' => true]], true, true],
    'required on' => [diffField(required: true), [['property' => 'required', 'from' => false, 'to' => true]], true, false],
    'unique on' => [diffField(validations: ['unique' => true]), [['property' => 'validations']], false, false],
    'label' => [diffField(label: 'Heading'), [['property' => 'label', 'from' => 'Title', 'to' => 'Heading']], false, false],
    'a stricter validation' => [diffField(validations: ['length' => ['max' => 80]]), [['property' => 'validations']], false, false],
    'presentation' => [diffField(presentation: new Presentation('Shown on the page', '', 'input')), [['property' => 'presentation']], false, false],
]);

it('lists each changed property of a field as its own change, each with its own data impact', function (): void {
    $applied = new Schema([diffModel(fields: [diffField()])]);
    $current = new Schema([diffModel(fields: [diffField(type: 'longText', label: 'Heading', default: 'Untitled')])]);

    $changes = diffOf($applied, $current);

    expect(array_column($changes, 'details'))->toEqual([
        [['property' => 'type', 'from' => 'text', 'to' => 'longText', 'fromSettings' => (object) [], 'toSettings' => (object) []]],
        [['property' => 'label', 'from' => 'Title', 'to' => 'Heading']],
        [['property' => 'default']],
    ])->and(array_column($changes, 'touchesData'))->toBe([true, false, false]);
});

it('lets a required field off without touching data', function (): void {
    $applied = new Schema([diffModel(fields: [diffField(required: true)])]);
    $current = new Schema([diffModel(fields: [diffField()])]);

    expect(diffOf($applied, $current)[0]['touchesData'])->toBeFalse();
});

it('says a new field touches data only when it is required', function (): void {
    $applied = new Schema([diffModel()]);
    $current = new Schema([diffModel(fields: [diffField(), diffField('f_body00000000', 'body', required: true)])]);

    $changes = diffOf($applied, $current);

    expect(array_column($changes, 'kind'))->toBe(['field.added', 'field.added'])
        ->and(array_column($changes, 'touchesData'))->toBe([false, true])
        ->and($changes[1]['model'])->toBe(['id' => 'm_news00000000', 'apiKey' => 'news', 'label' => 'News', 'kind' => 'collection', 'publicRead' => false]);
});

it('treats a block model like any other', function (): void {
    $applied = new Schema([diffModel('m_hero00000000', 'hero', [diffField()], ModelKind::Block)]);
    $current = new Schema([diffModel('m_hero00000000', 'hero', [], ModelKind::Block)]);

    $changes = diffOf($applied, $current);

    expect(array_column($changes, 'kind'))->toBe(['field.removed'])
        ->and($changes[0]['touchesData'])->toBeTrue()
        ->and($changes[0]['model'])->toBe(['id' => 'm_hero00000000', 'apiKey' => 'hero', 'label' => 'Hero', 'kind' => 'block', 'publicRead' => false]);
});

it('lists the menu and the model order apart from models added', function (): void {
    $news = diffModel();
    $page = diffModel('m_page00000000', 'page');
    $applied = new Schema([$news, $page]);

    expect(diffOf($applied, new Schema([$news, $page, diffModel('m_event0000000', 'event')])))->toHaveCount(1)
        ->and(array_column(diffOf($applied, $applied->withNavigation(new Navigation([], [$news->id]))), 'kind'))->toBe(['navigation.changed'])
        ->and(array_column(diffOf($applied, $applied->withModelOrder(new ModelOrder([$page->id, $news->id]))), 'kind'))->toBe(['modelOrder.changed']);
});

it('orders changes: languages, each model with its fields, models gone, then the menu', function (): void {
    $applied = new Schema(
        [diffModel(fields: [diffField()]), diffModel('m_page00000000', 'page'), diffModel('m_old000000000', 'old')],
        [new Locale('en', 'English')],
    );
    $current = new Schema(
        [diffModel(fields: [diffField(label: 'Heading')]), diffModel('m_page00000000', 'page', [diffField('f_body00000000', 'body')]), diffModel('m_aaa000000000', 'aaa')],
        [new Locale('en', 'English'), new Locale('ca', 'Català')],
        new Navigation([], ['m_page00000000']),
    );

    $subject = static fn(PendingChange $change): string => $change->kind->value . ' ' . ($change->model->apiKey ?? $change->locale->code ?? '');

    expect(array_map($subject, SchemaDiff::compare($applied, $current)))->toBe([
        'locale.added ca',
        'model.added aaa',
        'field.changed news',
        'field.added page',
        'model.removed old',
        'navigation.changed ',
    ]);
});
