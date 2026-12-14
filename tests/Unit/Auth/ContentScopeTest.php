<?php

declare(strict_types=1);

use Croon\Auth\ContentAction;
use Croon\Auth\ContentScope;
use Croon\Schema\Locale;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Schema\Schema;

it('adds reading to every action and orders them', function (): void {
    $scope = ContentScope::of(['m_news' => [ContentAction::Delete, ContentAction::Edit], 'm_none' => []], ['en']);

    expect($scope->toArray())->toBe(['models' => [['modelId' => 'm_news', 'actions' => ['read', 'edit', 'delete']]], 'locales' => ['en'], 'forms' => []])
        ->and($scope->reads('m_news'))->toBeTrue()
        ->and($scope->allows('m_news', ContentAction::Publish))->toBeFalse()
        ->and($scope->reads('m_none'))->toBeFalse();
});

it('edits shared values only with every language', function (): void {
    $some = ContentScope::of(null, ['ca', 'en']);

    expect($some->editsLocale('en'))->toBeTrue()
        ->and($some->editsLocale('es'))->toBeFalse()
        ->and($some->editsLocale(null))->toBeFalse()
        ->and(ContentScope::everything()->editsLocale(null))->toBeTrue();
});

it('knows whether one scope includes another’s content', function (ContentScope $scope, ContentScope $other, bool $includes): void {
    expect($scope->includesContent($other))->toBe($includes);
})->with([
    'everything' => [ContentScope::everything(), ContentScope::of(['m_a' => [ContentAction::Edit]], ['en']), true],
    'not everything' => [ContentScope::of(['m_a' => [ContentAction::Edit]], null), ContentScope::everything(), false],
    'fewer actions' => [ContentScope::of(['m_a' => [ContentAction::Edit]], null), ContentScope::of(['m_a' => [ContentAction::Read]], null), true],
    'more actions' => [ContentScope::of(['m_a' => [ContentAction::Read]], null), ContentScope::of(['m_a' => [ContentAction::Edit]], null), false],
    'another model' => [ContentScope::of(['m_a' => [ContentAction::Read]], null), ContentScope::of(['m_b' => [ContentAction::Read]], null), false],
    'fewer languages' => [ContentScope::of(null, ['ca', 'en']), ContentScope::of(null, ['en']), true],
    'every language' => [ContentScope::of(null, ['ca']), ContentScope::of(null, null), false],
]);

it('intersects scopes', function (): void {
    $role = ContentScope::of(['m_a' => [ContentAction::Edit], 'm_b' => [ContentAction::Read]], null);
    $creator = ContentScope::of(['m_a' => [ContentAction::Read, ContentAction::Publish]], ['en', 'ca']);

    expect($role->intersect($creator)->toArray())->toBe(['models' => [['modelId' => 'm_a', 'actions' => ['read']]], 'locales' => ['en', 'ca'], 'forms' => []])
        ->and(ContentScope::everything()->intersect($creator)->toArray())->toBe($creator->toArray());
});

it('reads stored scopes, reaching nothing when they are broken', function (): void {
    expect(ContentScope::fromArray(ContentScope::of(['m_a' => [ContentAction::Edit]], ['en'])->toArray())->toArray())
        ->toBe(['models' => [['modelId' => 'm_a', 'actions' => ['read', 'edit']]], 'locales' => ['en'], 'forms' => []])
        ->and(ContentScope::fromArray('broken')->reads('m_a'))->toBeFalse()
        ->and(ContentScope::fromArray(['locales' => null])->reads('m_a'))->toBeFalse()
        ->and(ContentScope::fromArray(['models' => null])->editsLocale('en'))->toBeFalse()
        ->and(ContentScope::fromArray(['models' => 'all', 'locales' => 'all'])->reads('m_a'))->toBeFalse()
        ->and(ContentScope::fromArray(['models' => null, 'locales' => null])->readsForm('m_form'))->toBeFalse()
        ->and(ContentScope::fromArray(['models' => null, 'locales' => null])->reachesAllContent())->toBeTrue()
        ->and(ContentScope::fromArray(['models' => null, 'locales' => null])->reachesAllForms())->toBeFalse()
        ->and(ContentScope::fromArray(['models' => null, 'locales' => null, 'forms' => null])->reachesAllForms())->toBeTrue();
});

it('leaves out models, forms, and languages the schema no longer has, and forms named as models', function (): void {
    $schema = new Schema([new Model('m_a', 'a', ModelKind::Collection, 'A', ''), new Model('m_form', 'contact', ModelKind::Form, 'Contact', '')], [new Locale('ca', 'Català')]);
    $scope = ContentScope::of(
        ['m_a' => [ContentAction::Read], 'm_gone' => [ContentAction::Read], 'm_form' => [ContentAction::Read]],
        ['ca', 'fr'],
        ['m_form' => [ContentAction::Delete], 'm_a' => [ContentAction::Read]],
    );

    expect($scope->within($schema)->toArray())
        ->toBe(['models' => [['modelId' => 'm_a', 'actions' => ['read']]], 'locales' => ['ca'], 'forms' => [['formId' => 'm_form', 'actions' => ['read', 'delete']]]]);
});

it('reaches forms apart, reading and deleting only', function (): void {
    $scope = ContentScope::of(null, null, ['m_form' => [ContentAction::Edit, ContentAction::Delete], 'm_none' => [ContentAction::Publish]]);
    $readsAll = ContentScope::of(null, null, null);

    expect($scope->toArray()['forms'])->toBe([['formId' => 'm_form', 'actions' => ['read', 'delete']]])
        ->and($scope->allowsForm('m_form', ContentAction::Delete))->toBeTrue()
        ->and($scope->readsForm('m_none'))->toBeFalse()
        ->and(ContentScope::of(null, null)->readsForm('m_form'))->toBeFalse()
        ->and($readsAll->includesForms($scope))->toBeTrue()
        ->and($scope->includesForms($readsAll))->toBeFalse()
        ->and($scope->intersect($readsAll)->toArray()['forms'])->toBe($scope->toArray()['forms']);
});
