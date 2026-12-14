<?php

declare(strict_types=1);

use Croon\Paths;
use Croon\Tests\Support\FakePro;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;

/**
 * An installation with an admin signed in.
 *
 * @return array{Paths, string}
 */
function proInstallation(): array
{
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);

    return [$paths, signIn($paths)];
}

/**
 * What `updates.status` says of Pro.
 */
function proStatus(Paths $paths, string $session): mixed
{
    return json(operation($paths, $session, 'updates.status'), 'pro');
}

it('says nothing of Pro when there is none', function (): void {
    [$paths, $session] = proInstallation();

    expect(proStatus($paths, $session))->toBeNull()
        ->and((string) operation($paths, $session, 'schema.get')->getContent())->toContain('"typeOrigins":{}');
});

it('loads a signed Pro: its field types, its panel code, and its version', function (): void {
    [$paths, $session] = proInstallation();
    FakePro::install($paths);
    $model = json(operation($paths, $session, 'models.create', ['apiKey' => 'review', 'kind' => 'collection', 'label' => 'Reviews']), 'model.id');
    $field = operation($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'stars', 'type' => 'acme.rating', 'label' => 'Stars']);

    expect(proStatus($paths, $session))->toBe(['loaded' => true, 'version' => '1.2.0', 'reason' => null, 'extensions' => []])
        ->and($field->getStatusCode())->toBe(200)
        ->and(json(operation($paths, $session, 'schema.get'), 'typeOrigins'))->toBe(['acme.rating' => 'pro', 'acme.tagline' => 'pro'])
        ->and(request('GET', '/admin', $paths->root)->getContent())->toMatch('#<meta name="croon-modules" content="/pro/panel/main\.js\?v=[0-9a-f]{16}">#');
});

it('runs without Pro, saying why, when Pro is not the one signed or not for this Croon', function (Closure $install, string $reason): void {
    [$paths, $session] = proInstallation();
    $install($paths);

    expect(proStatus($paths, $session))->toMatchArray(['loaded' => false, 'reason' => $reason])
        ->and(operation($paths, $session, 'schema.get')->getStatusCode())->toBe(200)
        ->and(request('GET', '/admin', $paths->root)->getContent())->not->toContain('croon-modules');
})->with([
    'signed with a key it does not trust' => [static fn(Paths $paths) => FakePro::install($paths, trusted: false), 'signature_invalid'],
    'built for another contract' => [static fn(Paths $paths) => FakePro::install($paths, ['contract' => 99]), 'contract_mismatch'],
    'needing a newer Croon' => [static fn(Paths $paths) => FakePro::install($paths, ['requires' => '99.0.0']), 'croon_too_old'],
    'a manifest that is no manifest' => [static fn(Paths $paths) => FakePro::install($paths, ['product' => 'croon']), 'manifest_invalid'],
    'an entry that is no extension' => [static fn(Paths $paths) => FakePro::install($paths, isExtension: false), 'entry_invalid'],
    'registering what the core has' => [static fn(Paths $paths) => FakePro::install($paths, register: '$registry->addFieldType(new \Croon\Schema\FieldTypes\TextType());'), 'register_failed'],
    'an entry outside Pro’s namespace' => [static fn(Paths $paths) => FakePro::install($paths, ['entry' => 'App\\Evil']), 'manifest_invalid'],
    'a file that climbs out of pro/' => [static fn(Paths $paths) => FakePro::install($paths, ['files' => ['../config.php' => [str_repeat('a', 64), 1]]]), 'manifest_invalid'],
    'a class it uses from a file it does not list' => [static function (Paths $paths): void {
        FakePro::install($paths, register: 'new \\Croon\\Pro\\Unlisted();');
        file_put_contents($paths->pro('src/Unlisted.php'), "<?php\nnamespace Croon\\Pro;\nfinal class Unlisted {}\n");
    }, 'register_failed'],
    'a file it lists that is gone' => [static function (Paths $paths): void {
        FakePro::install($paths);
        unlink($paths->pro('panel/main.js'));
    }, 'file_missing'],
]);

/**
 * The PHP code of an extension Pro found and loaded, which registers `$register`.
 */
function loadedExtension(string $name, string $register): string
{
    return "\\Croon\\Extension\\InstalledExtension::loaded('{$name}', '1.0.0', new class implements \\Croon\\Extension\\Extension { public function register(\\Croon\\Extension\\Registry \$registry): void { {$register} } })";
}

it('registers the extensions Pro brings after Pro, listing those it left out', function (): void {
    [$paths, $session] = proInstallation();
    FakePro::install($paths, register: '', extensions: '[' . loadedExtension('acme', '(new \\Croon\\Tests\\Support\\RatingPackage\\RatingPackage())->register($registry);') . ", \\Croon\\Extension\\InstalledExtension::refused('old', '0.1.0', 'contract_mismatch')]");
    $model = json(operation($paths, $session, 'models.create', ['apiKey' => 'review', 'kind' => 'collection', 'label' => 'Reviews']), 'model.id');
    $field = operation($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'stars', 'type' => 'acme.rating', 'label' => 'Stars']);

    expect(proStatus($paths, $session))->toBe(['loaded' => true, 'version' => '1.2.0', 'reason' => null, 'extensions' => [
        ['name' => 'acme', 'version' => '1.0.0', 'loaded' => true, 'reason' => null],
        ['name' => 'old', 'version' => '0.1.0', 'loaded' => false, 'reason' => 'contract_mismatch'],
    ]])->and($field->getStatusCode())->toBe(200)
        ->and(json(operation($paths, $session, 'schema.get'), 'typeOrigins'))->toBe(['acme.rating' => 'acme', 'acme.tagline' => 'acme']);
});

it('leaves out an extension that fails as it registers, keeping Pro and the others', function (string $register): void {
    [$paths, $session] = proInstallation();
    FakePro::install($paths, extensions: '[' . loadedExtension('broken', $register) . ', ' . loadedExtension('fine', '$registry->addPanelModule(\'extensions/fine/panel/main.js\');') . ']');
    $model = json(operation($paths, $session, 'models.create', ['apiKey' => 'review', 'kind' => 'collection', 'label' => 'Reviews']), 'model.id');

    expect(json(operation($paths, $session, 'updates.status'), 'pro.extensions'))->toBe([
        ['name' => 'broken', 'version' => '1.0.0', 'loaded' => false, 'reason' => 'register_failed'],
        ['name' => 'fine', 'version' => '1.0.0', 'loaded' => true, 'reason' => null],
    ])->and(proStatus($paths, $session))->toMatchArray(['loaded' => true])
        ->and(operation($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'stars', 'type' => 'acme.rating', 'label' => 'Stars'])->getStatusCode())->toBe(200)
        // Pro's types keep Pro as their origin, never the extension that failed to register them again.
        ->and(json(operation($paths, $session, 'schema.get'), 'typeOrigins'))->toBe(['acme.rating' => 'pro', 'acme.tagline' => 'pro'])
        ->and(request('GET', '/admin', $paths->root)->getContent())->toMatch('#content="/pro/panel/main\.js\?v=[0-9a-f]{16} /extensions/fine/panel/main\.js"#');
})->with([
    'a name Pro has' => ['(new \\Croon\\Tests\\Support\\RatingPackage\\RatingPackage())->register($registry);'],
    'an error of its own' => ['throw new \\RuntimeException(\'broken\');'],
]);

it('runs without Pro when Pro fails as it finds its extensions', function (): void {
    [$paths, $session] = proInstallation();
    FakePro::install($paths, extensions: '(function (): array { throw new \\RuntimeException(\'broken\'); })()');

    expect(proStatus($paths, $session))->toMatchArray(['loaded' => false, 'reason' => 'register_failed', 'extensions' => []])
        ->and((string) operation($paths, $session, 'schema.get')->getContent())->toContain('"typeOrigins":{}');
});

it('notices a file changed since it was checked', function (): void {
    [$paths, $session] = proInstallation();
    $pro = FakePro::install($paths);

    expect(proStatus($paths, $session))->toMatchArray(['loaded' => true]);

    file_put_contents($paths->pro($pro->entryFile()), "<?php\n// changed\n", FILE_APPEND);

    expect(proStatus($paths, $session))->toMatchArray(['loaded' => false, 'reason' => 'file_modified', 'version' => '1.2.0']);
});

it('notices a file changed with its size and time kept', function (): void {
    [$paths, $session] = proInstallation();
    $pro = FakePro::install($paths);
    $file = $paths->pro($pro->entryFile());

    expect(proStatus($paths, $session))->toMatchArray(['loaded' => true]);

    $time = (int) filemtime($file);
    sleep(1);
    file_put_contents($file, strtr((string) file_get_contents($file), ['return;' => 'return;', 'register' => 'registeR']));
    touch($file, $time);
    clearstatcache();

    expect(proStatus($paths, $session))->toMatchArray(['loaded' => false, 'reason' => 'file_modified']);
});
