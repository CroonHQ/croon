<?php

declare(strict_types=1);

use Croon\Schema\CanonicalJson;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Schema\Navigation;
use Croon\Schema\NavigationItem;
use Croon\Schema\Schema;
use Croon\Schema\SchemaFiles;
use Croon\Schema\SchemaInvalid;
use Croon\Schema\SchemaReader;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Validation\ValidationFailed;

const MENU_NEWS = 'm_news00000000';
const MENU_PAGE = 'm_page00000000';
const MENU_HOME = 'm_home00000000';
const MENU_QUOTE = 'm_quote0000000';

/**
 * The errors reading `$data` as a menu gives, or [] when it reads.
 *
 * @param  list<string>|null  $models
 * @return array<string, string>
 */
function menuErrors(mixed $data, ?array $models = [MENU_NEWS, MENU_PAGE], ?Closure $roleExists = null): array
{
    try {
        Navigation::read($data, $models, $roleExists);
    } catch (ValidationFailed $exception) {
        return $exception->errors;
    }

    return [];
}

/**
 * A schema with two collections, a singleton, and a block.
 */
function menuSchema(Navigation $navigation = new Navigation()): Schema
{
    return new Schema([
        new Model(MENU_NEWS, 'news', ModelKind::Collection, 'News', ''),
        new Model(MENU_PAGE, 'page', ModelKind::Collection, 'Pages', ''),
        new Model(MENU_HOME, 'home', ModelKind::Singleton, 'Home', ''),
        new Model(MENU_QUOTE, 'quote', ModelKind::Block, 'Quote', ''),
    ], navigation: $navigation);
}

function sampleMenu(): Navigation
{
    return new Navigation([
        NavigationItem::folder('n_blog00000000', 'Blog', 'newspaper', true, ['editor'], [
            NavigationItem::model(MENU_NEWS),
            NavigationItem::link('n_site00000000', 'Site', 'https://example.com/'),
            NavigationItem::media(),
        ]),
        NavigationItem::model(MENU_HOME),
        NavigationItem::link('n_media0000000', 'Media', '/media', roles: ['developer']),
    ], [MENU_PAGE]);
}

it('reads folders, models, links, and the media library', function (): void {
    $navigation = Navigation::read([
        'items' => [
            ['id' => 'n_blog00000000', 'kind' => 'folder', 'label' => ' Blog ', 'icon' => 'newspaper', 'collapsed' => true, 'roles' => ['editor'], 'items' => [
                ['kind' => 'model', 'model' => MENU_NEWS],
                ['id' => 'n_site00000000', 'kind' => 'link', 'label' => 'Site', 'url' => 'https://example.com/'],
                ['kind' => 'media'],
            ]],
            ['kind' => 'model', 'model' => MENU_HOME],
            ['id' => 'n_media0000000', 'kind' => 'link', 'label' => 'Media', 'url' => '/media', 'roles' => ['developer']],
        ],
        'hidden' => [MENU_PAGE],
    ], [MENU_NEWS, MENU_PAGE, MENU_HOME]);

    expect($navigation)->toEqual(sampleMenu());
});

it('explains why a menu is refused', function (mixed $data, array $errors): void {
    expect(menuErrors($data))->toBe($errors);
})->with([
    'not an object' => [['a'], ['navigation' => 'invalid']],
    'no items' => [[], ['items' => 'required']],
    'unknown key' => [['items' => [], 'order' => 1], ['order' => 'unknown']],
    'unknown model' => [['items' => [['kind' => 'model', 'model' => 'm_gone00000000']]], ['items.0.model' => 'unknown_model']],
    'a block' => [['items' => [['kind' => 'model', 'model' => MENU_QUOTE]]], ['items.0.model' => 'unknown_model']],
    'a model twice' => [['items' => [['kind' => 'model', 'model' => MENU_NEWS], ['id' => 'n_f00000000000', 'kind' => 'folder', 'label' => 'F', 'items' => [['kind' => 'model', 'model' => MENU_NEWS]]]]], ['items.1.items.0.model' => 'duplicate']],
    'placed and hidden' => [['items' => [['kind' => 'model', 'model' => MENU_NEWS]], 'hidden' => [MENU_NEWS]], ['hidden.0' => 'duplicate']],
    'the media library twice' => [['items' => [['kind' => 'media'], ['id' => 'n_f00000000000', 'kind' => 'folder', 'label' => 'F', 'items' => [['kind' => 'media']]]]], ['items.1.items.0.kind' => 'duplicate']],
    'the media library placed and hidden' => [['items' => [['kind' => 'media']], 'hidden' => ['media']], ['hidden.0' => 'duplicate']],
    'the media library with other keys' => [['items' => [['kind' => 'media', 'model' => MENU_NEWS]]], ['items.0.model' => 'unknown']],
    'an ID twice' => [['items' => [['id' => 'n_f00000000000', 'kind' => 'folder', 'label' => 'F'], ['id' => 'n_f00000000000', 'kind' => 'link', 'label' => 'L', 'url' => '/']]], ['items.1.id' => 'duplicate']],
    'a folder in a folder' => [['items' => [['id' => 'n_f00000000000', 'kind' => 'folder', 'label' => 'F', 'items' => [['id' => 'n_g00000000000', 'kind' => 'folder', 'label' => 'G']]]]], ['items.0.items.0.kind' => 'too_deep']],
    'no label' => [['items' => [['id' => 'n_f00000000000', 'kind' => 'folder', 'label' => ' ']]], ['items.0.label' => 'required']],
    'a direction character in a label' => [['items' => [['id' => 'n_f00000000000', 'kind' => 'folder', 'label' => "Blog\u{202E}"]]], ['items.0.label' => 'invalid']],
    'a control character in a label' => [['items' => [['id' => 'n_f00000000000', 'kind' => 'folder', 'label' => "Blog\nNews"]]], ['items.0.label' => 'invalid']],
    'an ID with a trailing newline' => [['items' => [['id' => "n_f00000000000\n", 'kind' => 'folder', 'label' => 'F']]], ['items.0.id' => 'invalid']],
    'a model ID with a trailing newline' => [['items' => [['kind' => 'model', 'model' => MENU_NEWS . "\n"]]], ['items.0.model' => 'invalid']],
    'a role with a trailing newline' => [['items' => [['id' => 'n_l00000000000', 'kind' => 'link', 'label' => 'L', 'url' => '/', 'roles' => ["editor\n"]]]], ['items.0.roles.0' => 'invalid']],
    'long label' => [['items' => [['id' => 'n_f00000000000', 'kind' => 'folder', 'label' => str_repeat('a', 101)]]], ['items.0.label' => 'too_long']],
    'unknown icon' => [['items' => [['id' => 'n_f00000000000', 'kind' => 'folder', 'label' => 'F', 'icon' => 'skull']]], ['items.0.icon' => 'invalid']],
    'null icon' => [['items' => [['id' => 'n_f00000000000', 'kind' => 'folder', 'label' => 'F', 'icon' => null]]], ['items.0.icon' => 'invalid']],
    'items on a link' => [['items' => [['id' => 'n_l00000000000', 'kind' => 'link', 'label' => 'L', 'url' => '/', 'items' => []]]], ['items.0.items' => 'unknown']],
    'unknown kind' => [['items' => [['kind' => 'page']]], ['items.0.kind' => 'invalid']],
    'bad role' => [['items' => [['id' => 'n_l00000000000', 'kind' => 'link', 'label' => 'L', 'url' => '/', 'roles' => ['Editor']]]], ['items.0.roles.0' => 'invalid']],
    'a role twice' => [['items' => [['id' => 'n_l00000000000', 'kind' => 'link', 'label' => 'L', 'url' => '/', 'roles' => ['editor', 'editor']]]], ['items.0.roles.1' => 'duplicate']],
    'no URL' => [['items' => [['id' => 'n_l00000000000', 'kind' => 'link', 'label' => 'L']]], ['items.0.url' => 'required']],
]);

it('accepts only web addresses and panel paths as links', function (string $url, bool $safe): void {
    $errors = menuErrors(['items' => [['id' => 'n_l00000000000', 'kind' => 'link', 'label' => 'L', 'url' => $url]]]);

    expect($errors)->toBe($safe ? [] : ['items.0.url' => 'unsafe']);
})->with([
    ['https://example.com/preview?draft=1', true],
    ['HTTP://example.com', true],
    ['/content/news', true],
    ['/', true],
    ['javascript:alert(1)', false],
    ['data:text/html,hi', false],
    ['//evil.example', false],
    ['/\\evil.example', false],
    ['https://', false],
    ['https://exa mple.com', false],
    ['ftp://example.com', false],
    ['mailto:ada@example.com', false],
    ['content/news', false],
    ["/media\u{202E}", false],
    ['JavaScript:alert(1)', false],
    ["java\tscript:alert(1)", false],
    ["\tjavascript:alert(1)", false],
    ["/\t/evil.example", false],
    ['https:\\\\evil.example', false],
    ['/%2F%2Fevil.example', true],
    ["https://example.com/\nevil", false],
    ["/media\xC3\x28", false],
]);

it('trims spaces and tabs around a link', function (): void {
    $navigation = Navigation::read(['items' => [['id' => 'n_l00000000000', 'kind' => 'link', 'label' => 'L', 'url' => " \thttps://example.com/ "]]], []);

    expect($navigation->items[0]->url)->toBe('https://example.com/');
});

it('checks that roles exist when asked to', function (): void {
    $data = ['items' => [['id' => 'n_l00000000000', 'kind' => 'link', 'label' => 'L', 'url' => '/', 'roles' => ['editor', 'translators']]]];

    expect(menuErrors($data, roleExists: static fn(string $role): bool => $role === 'editor'))
        ->toBe(['items.0.roles.1' => 'unknown_role']);
});

it('refuses menus that are too long', function (): void {
    $items = array_map(static fn(int $index): array => ['id' => sprintf('n_%012d', $index), 'kind' => 'link', 'label' => 'L', 'url' => '/'], range(1, Navigation::MAXIMUM_ITEMS + 1));

    expect(menuErrors(['items' => $items]))->toBe(['items' => 'too_many']);
});

it('gives new folders and links an ID and keeps the others', function (): void {
    $data = Navigation::withGeneratedIds(['items' => [
        ['kind' => 'folder', 'label' => 'F', 'items' => [['kind' => 'link', 'label' => 'L', 'url' => '/'], ['kind' => 'model', 'model' => MENU_NEWS]]],
        ['id' => 'n_keep00000000', 'kind' => 'link', 'label' => 'K', 'url' => '/'],
    ]]);

    // New IDs are random: name them all `n_new` to compare.
    $json = preg_replace('/"n_(?!keep)[a-z0-9]{12}"/', '"n_new"', (string) json_encode($data, JSON_UNESCAPED_SLASHES));

    expect($json)->toBe('{"items":[{"id":"n_new","kind":"folder","label":"F","items":[{"id":"n_new","kind":"link","label":"L","url":"/"},'
        . '{"kind":"model","model":"m_news00000000"}]},{"id":"n_keep00000000","kind":"link","label":"K","url":"/"}]}');
});

it('drops the models the schema does not have', function (): void {
    $schema = menuSchema(sampleMenu())->withoutModel(MENU_NEWS)->withoutModel(MENU_PAGE);

    expect($schema->navigation->toArray())->toBe(['items' => [
        ['id' => 'n_blog00000000', 'kind' => 'folder', 'label' => 'Blog', 'icon' => 'newspaper', 'collapsed' => true, 'roles' => ['editor'], 'items' => [
            ['id' => 'n_site00000000', 'kind' => 'link', 'label' => 'Site', 'url' => 'https://example.com/'],
            ['kind' => 'media'],
        ]],
        ['kind' => 'model', 'model' => MENU_HOME],
        ['id' => 'n_media0000000', 'kind' => 'link', 'label' => 'Media', 'url' => '/media', 'roles' => ['developer']],
    ]]);
});

it('adds the media library first and unplaced models at the end', function (): void {
    $schema = menuSchema(new Navigation([NavigationItem::model(MENU_PAGE)], [MENU_NEWS]));
    $plain = menuSchema();
    $added = $plain->withModel(new Model('m_about0000000', 'about', ModelKind::Singleton, 'About', ''));

    expect($schema->navigation)->toEqual(new Navigation([NavigationItem::media(), NavigationItem::model(MENU_PAGE), NavigationItem::model(MENU_HOME)], [MENU_NEWS]))
        ->and($schema->storedNavigation())->not->toBeNull()
        // Without a menu: the media library, then every model in API name order.
        ->and($plain->navigation)->toEqual(new Navigation([NavigationItem::media(), NavigationItem::model(MENU_HOME), NavigationItem::model(MENU_NEWS), NavigationItem::model(MENU_PAGE)]))
        ->and($plain->storedNavigation())->toBeNull()
        // A new model goes at the end, whatever its API name.
        ->and(array_map(static fn(NavigationItem $item): string => $item->id, $added->navigation->items))->toBe(['media', MENU_HOME, MENU_NEWS, MENU_PAGE, 'm_about0000000'])
        ->and($added->storedNavigation())->not->toBeNull()
        // A hidden media library stays hidden.
        ->and(menuSchema(new Navigation([], ['media']))->navigation->items[0]->id)->toBe(MENU_HOME);
});

it('puts the media library where an older menu linked to it at the top for everyone', function (): void {
    $link = static fn(string $id): NavigationItem => NavigationItem::link($id, 'Media', '/media');
    $editorsLink = NavigationItem::link('n_media0000000', 'Media', '/media', roles: ['editor']);
    $topLevel = menuSchema(new Navigation([
        NavigationItem::model(MENU_HOME),
        $link('n_media0000000'),
        $link('n_media0000001'),
    ], [MENU_NEWS, MENU_PAGE]));
    $restricted = menuSchema(new Navigation([$editorsLink], [MENU_HOME, MENU_NEWS, MENU_PAGE]));

    expect($topLevel->navigation->items)->toEqual([NavigationItem::model(MENU_HOME), NavigationItem::media(), $link('n_media0000001')])
        // A link for some roles never gives way.
        ->and($restricted->navigation->items)->toEqual([NavigationItem::media(), $editorsLink]);
});

it('leaves links to the media library in folders alone, whoever the folder shows to', function (?string $role): void {
    $folder = NavigationItem::folder('n_blog00000000', 'Blog', roles: $role === null ? [] : [$role], items: [
        NavigationItem::model(MENU_NEWS),
        NavigationItem::link('n_media0000000', 'Media', '/media'),
    ]);
    $schema = menuSchema(new Navigation([$folder], [MENU_HOME, MENU_PAGE]));

    expect($schema->navigation->items)->toEqual([NavigationItem::media(), $folder]);
})->with([
    'a folder for some roles' => ['editor'],
    'a folder for everyone' => [null],
]);

it('hashes a menu as it is stored, before it is completed', function (): void {
    $older = menuSchema(new Navigation([NavigationItem::model(MENU_PAGE)]));
    $models = $older->models();
    usort($models, static fn(Model $a, Model $b): int => strcmp($a->id, $b->id));
    $stored = ['items' => [['kind' => 'model', 'model' => MENU_PAGE]]];

    // A menu saved before the media library had an entry keeps the hash it had then.
    expect($older->hash())->toBe(hash('sha256', CanonicalJson::encode(['locales' => $older->locales, 'models' => $models, 'navigation' => $stored])))
        ->and($older->navigation->items[0])->toEqual(NavigationItem::media())
        // A change carries the completed menu forward, and saves it.
        ->and($older->withLocales($older->locales)->storedNavigation())->toEqual($older->navigation);
});

it('shows each role its folders and links, and only the models it reads', function (): void {
    $schema = menuSchema(sampleMenu());
    $everything = static fn(string $id): bool => true;

    expect($schema->navigation->visibleTo('editor', $everything, true, true))->toBe([
        'items' => [
            ['id' => 'n_blog00000000', 'kind' => 'folder', 'label' => 'Blog', 'icon' => 'newspaper', 'collapsed' => true, 'items' => [
                ['kind' => 'model', 'model' => MENU_NEWS],
                ['id' => 'n_site00000000', 'kind' => 'link', 'label' => 'Site', 'url' => 'https://example.com/'],
                ['kind' => 'media'],
            ]],
            ['kind' => 'model', 'model' => MENU_HOME],
        ],
    ])->and($schema->navigation->visibleTo('developer', $everything, true, true))->toBe([
        // Blog is for editors: what it holds is not in the developers' menu.
        'items' => [
            ['kind' => 'model', 'model' => MENU_HOME],
            ['id' => 'n_media0000000', 'kind' => 'link', 'label' => 'Media', 'url' => '/media'],
        ],
    ]);
});

it('hides folders with nothing left in them, and the media library from those who may not open it', function (): void {
    $schema = menuSchema(new Navigation([
        NavigationItem::folder('n_blog00000000', 'Blog', items: [NavigationItem::model(MENU_NEWS)]),
        NavigationItem::folder('n_empty0000000', 'Empty'),
    ]));
    $readsPagesOnly = static fn(string $id): bool => $id === MENU_PAGE;

    expect($schema->navigation->visibleTo('editor', $readsPagesOnly, false, false))
        ->toBe(['items' => [['kind' => 'model', 'model' => MENU_PAGE]]])
        ->and($schema->navigation->visibleTo('editor', static fn(string $id): bool => true, true, true))
        ->toBe(['items' => [
            ['kind' => 'media'],
            ['id' => 'n_blog00000000', 'kind' => 'folder', 'label' => 'Blog', 'collapsed' => false, 'items' => [['kind' => 'model', 'model' => MENU_NEWS]]],
            ['kind' => 'model', 'model' => MENU_HOME],
            ['kind' => 'model', 'model' => MENU_PAGE],
        ]]);
});

it('writes the menu in project.json in canonical form and hashes it', function (): void {
    $folder = TemporaryInstallation::create()->schema();
    $files = new SchemaFiles($folder, new SchemaReader(FieldTypes::core()));
    $plain = menuSchema();
    $schema = menuSchema(sampleMenu());

    $files->save(new Schema(), $schema);
    $written = (string) file_get_contents($folder . '/project.json');

    expect($written)->toBe(<<<'JSON'
        {
            "locales": [
                {
                    "code": "en",
                    "name": "English",
                    "status": "public"
                }
            ],
            "navigation": {
                "items": [
                    {
                        "id": "n_blog00000000",
                        "kind": "folder",
                        "label": "Blog",
                        "icon": "newspaper",
                        "collapsed": true,
                        "roles": [
                            "editor"
                        ],
                        "items": [
                            {
                                "kind": "model",
                                "model": "m_news00000000"
                            },
                            {
                                "id": "n_site00000000",
                                "kind": "link",
                                "label": "Site",
                                "url": "https://example.com/"
                            },
                            {
                                "kind": "media"
                            }
                        ]
                    },
                    {
                        "kind": "model",
                        "model": "m_home00000000"
                    },
                    {
                        "id": "n_media0000000",
                        "kind": "link",
                        "label": "Media",
                        "url": "/media",
                        "roles": [
                            "developer"
                        ]
                    }
                ],
                "hidden": [
                    "m_page00000000"
                ]
            }
        }

        JSON)
        ->and($files->load()->navigation)->toEqual(sampleMenu())
        ->and($files->load()->hash())->toBe($schema->hash())
        ->and($schema->hash())->not->toBe($plain->hash());

    $files->save($schema, $plain);
    $models = $plain->models();
    usort($models, static fn(Model $a, Model $b): int => strcmp($a->id, $b->id));

    // A menu that arranges nothing is left out, and the hash is what it was before menus existed.
    expect(file_get_contents($folder . '/project.json'))->not->toContain('navigation')
        ->and($plain->hash())->toBe(hash('sha256', CanonicalJson::encode(['locales' => $plain->locales, 'models' => $models])));
});

it('reads a menu that names a removed model, drops it, and adds what the menu leaves out', function (): void {
    $folder = TemporaryInstallation::create()->schema();
    $files = new SchemaFiles($folder, new SchemaReader(FieldTypes::core()));
    $files->save(new Schema(), menuSchema());
    file_put_contents($folder . '/project.json', json_encode([
        'locales' => ['en'],
        'navigation' => ['items' => [['kind' => 'model', 'model' => 'm_gone00000000'], ['kind' => 'model', 'model' => MENU_NEWS]], 'hidden' => ['m_gone00000001']],
    ]));

    // What the file leaves out is added: the media library first, the other models last.
    expect($files->load()->navigation)->toEqual(new Navigation([
        NavigationItem::media(),
        NavigationItem::model(MENU_NEWS),
        NavigationItem::model(MENU_HOME),
        NavigationItem::model(MENU_PAGE),
    ]));
});

it('refuses a project file with an invalid menu or unknown keys', function (): void {
    $folder = TemporaryInstallation::create()->schema();
    $files = new SchemaFiles($folder, new SchemaReader(FieldTypes::core()));
    $files->save(new Schema(), menuSchema());
    file_put_contents($folder . '/project.json', json_encode([
        'locales' => ['en'],
        'navigation' => ['items' => [['kind' => 'link', 'label' => 'L', 'url' => 'javascript:void(0)']]],
        'theme' => 'dark',
    ]));

    $errors = [];

    try {
        $files->load();
    } catch (SchemaInvalid $exception) {
        $errors = $exception->errors;
    }

    expect($errors)->toBe([
        'project.json: theme' => 'unknown',
        'project.json: navigation.items.0.id' => 'required',
        'project.json: navigation.items.0.url' => 'unsafe',
    ]);
});

it('places the forms like the media library, shown only to those who read them', function (): void {
    $schema = menuSchema(new Navigation([NavigationItem::forms('Contact messages', 'inbox'), NavigationItem::model(MENU_HOME)]));
    $hidden = menuSchema(Navigation::read(['items' => [['kind' => 'model', 'model' => MENU_HOME]], 'hidden' => ['forms']]));
    $everything = static fn(string $id): bool => true;

    $kinds = static fn(bool $seesForms): array => array_column($schema->navigation->visibleTo('editor', $everything, true, $seesForms)['items'], 'kind');

    expect($schema->navigation->visibleTo('editor', $everything, true, true)['items'])->toContain(['kind' => 'forms', 'label' => 'Contact messages', 'icon' => 'inbox'])
        ->and($kinds(false))->not->toContain('forms')
        ->and($hidden->navigation->visibleTo('editor', $everything, true, true)['hidden'] ?? null)->toBe(['forms'])
        ->and(menuSchema(new Navigation([NavigationItem::folder('n_team00000000', 'Team', roles: ['admin'], items: [NavigationItem::forms()])]))->navigation->visibleTo('editor', $everything, true, true)['hidden'] ?? null)->toBe(['forms'])
        ->and(array_key_exists('hidden', $schema->navigation->visibleTo('editor', $everything, true, true)))->toBeFalse()
        ->and(fn() => Navigation::read(['items' => [['kind' => 'forms'], ['kind' => 'forms']]]))->toThrow(ValidationFailed::class);
});
