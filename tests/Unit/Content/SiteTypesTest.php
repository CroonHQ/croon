<?php

declare(strict_types=1);

use Croon\Content\TypeScript\SiteTypes;
use Croon\Schema\Field;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\FieldTypes\TextType;
use Croon\Schema\Locale;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Schema\Presentation;
use Croon\Schema\Schema;
use Croon\Schema\Validations\Validations;

it('leaves out a field whose type is missing, as sites never read it', function (): void {
    $field = static fn(string $apiKey, string $type): Field => new Field('f_' . $apiKey, $apiKey, $type, ucfirst($apiKey), false, false, null, [], [], new Presentation('', '', 'input'));
    $schema = new Schema(
        [new Model('m_event', 'event', ModelKind::Collection, 'Events', '', [$field('name', 'text'), $field('rating', 'stars')])],
        [new Locale('pt-BR', 'Português')],
    );

    $types = (new SiteTypes(new FieldTypes([new TextType()], Validations::core())))->generate($schema);

    expect($types)->toContain("  name: string | null\n")
        ->and($types)->not->toContain('rating')
        ->and($types)->toContain("export type Locale = 'pt-BR'\n")
        ->and($types)->toContain("export interface Models {\n  event: EventRecord\n}")
        ->and($types)->toEndWith("export type Blocks = Record<never, never>\n");
});
