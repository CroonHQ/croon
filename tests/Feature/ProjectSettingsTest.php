<?php

declare(strict_types=1);

use Croon\Container;
use Croon\Database\Connection;
use Croon\Database\Migrations\CreateUsersTable;
use Croon\Database\Migrator;
use Croon\Paths;
use Croon\Project\ProjectImage;
use Croon\Tests\Support\MediaFiles;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;

/** A 2 × 2 PNG: too small to show, but refused for other reasons first in the checks that use it. */
const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFklEQVQImWOMjr7GwMDAxMDAwMDAAAASPwGQDWLIhgAAAABJRU5ErkJggg==';

/**
 * An image of `$width` × `$height` as base64, as the operations take it.
 *
 * @param  'png'|'jpeg'|'webp'  $format
 */
function projectImage(int $width = 64, int $height = 64, string $format = 'png'): string
{
    return base64_encode(match ($format) {
        'png' => MediaFiles::png($width, $height),
        'jpeg' => MediaFiles::jpeg($width, $height),
        'webp' => MediaFiles::webp($width, $height),
    });
}

/**
 * An installation with a person of each role signed in, and an admin token.
 *
 * @return array{Paths, array{admin: string, developer: string, editor: string, token: string}}
 */
function projectInstallation(): array
{
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    createUser($paths, Role::Developer, 'dev@example.com');
    createUser($paths, Role::Editor, 'editor@example.com');
    $admin = signIn($paths);
    $secret = json(operation($paths, $admin, 'tokens.create', ['name' => 'Agent', 'role' => 'admin', 'readOnly' => false]), 'secret');

    return [$paths, [
        'admin' => $admin,
        'developer' => signIn($paths, 'dev@example.com'),
        'editor' => signIn($paths, 'editor@example.com'),
        'token' => is_string($secret) ? $secret : '',
    ]];
}

/**
 * Uploads an image as `$session`, a 64 × 64 PNG by default, and returns
 * its file name.
 */
function uploadLogo(Paths $paths, string $session, ?string $data = null, string $type = 'image/png', string $image = 'logo'): string
{
    $file = json(operation($paths, $session, 'project.logo.upload', ['data' => $data ?? projectImage(), 'type' => $type, 'image' => $image]), "settings.{$image}.file");

    return is_string($file) ? $file : throw new LogicException('The image was not uploaded.');
}

it('starts with the default name and nothing else', function (): void {
    [$paths, $as] = projectInstallation();

    expect(json(operation($paths, $as['editor'], 'project.settings.get'), 'settings'))
        ->toBe(['name' => 'Croon', 'logo' => null, 'logoDark' => null, 'icon' => null, 'accentColor' => null, 'dashboardNote' => '', 'maxUploadMb' => 64, 'keepBackups' => 5, 'keepRevisions' => 50]);
});

it('lets only admins change the name and the accent colour', function (): void {
    [$paths, $as] = projectInstallation();
    $input = ['name' => '  Acme  ', 'accentColor' => '#0A7F5A'];

    expect(operation($paths, $as['developer'], 'project.settings.update', $input)->getStatusCode())->toBe(403)
        ->and(operation($paths, $as['editor'], 'project.settings.update', $input)->getStatusCode())->toBe(403)
        ->and(json(operation($paths, $as['admin'], 'project.settings.update', $input), 'settings'))
        ->toMatchArray(['name' => 'Acme', 'accentColor' => '#0a7f5a'])
        ->and(json(operation($paths, $as['token'], 'project.settings.update', ['accentColor' => null]), 'settings'))
        ->toMatchArray(['name' => 'Acme', 'accentColor' => null]);
});

it('validates the name and the accent colour', function (): void {
    [$paths, $as] = projectInstallation();
    $response = operation($paths, $as['admin'], 'project.settings.update', [
        'name' => str_repeat('a', 61),
        'accentColor' => 'red',
        'environment' => 'production',
    ]);

    expect($response->getStatusCode())->toBe(422)
        ->and(json($response, 'errors'))->toBe(['environment' => 'unknown', 'name' => 'too_long', 'accentColor' => 'invalid'])
        ->and(json(operation($paths, $as['admin'], 'project.settings.update', ['name' => ' ']), 'errors'))->toBe(['name' => 'required']);
});

it('shows the name, logos, icon, accent colour, and whether reset emails are offered to the sign-in screen, and nothing else', function (): void {
    [$paths, $as] = projectInstallation();
    operation($paths, $as['admin'], 'project.settings.update', ['name' => 'Acme', 'accentColor' => '#0a7f5a']);
    operation($paths, $as['admin'], 'project.note.update', ['note' => 'Internal plans']);

    $response = request('GET', '/api/project', $paths->root);

    expect($response->getStatusCode())->toBe(200)
        ->and(body($response))->toBe(['name' => 'Acme', 'logo' => null, 'logoDark' => null, 'icon' => null, 'accentColor' => '#0a7f5a', 'passwordReset' => false]);
});

it('stores an uploaded logo and serves it as an image that runs nothing', function (): void {
    [$paths, $as] = projectInstallation();
    $file = uploadLogo($paths, $as['admin']);
    $response = request('GET', "/api/project/logo/{$file}", $paths->root);

    expect(json(operation($paths, $as['admin'], 'project.settings.get'), 'settings.logo'))->toMatchArray(['width' => 64, 'height' => 64])
        ->and($file)->toMatch('/^[0-9a-f]{32}\.png$/')
        ->and(json(request('GET', '/api/project', $paths->root), 'logo.file'))->toBe($file)
        ->and($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Content-Type'))->toBe('image/png')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; sandbox")
        ->and($response->headers->get('Cache-Control'))->toContain('max-age=31536000')
        ->and($response->headers->get('Cache-Control'))->toContain('immutable');
});

it('accepts JPEG and WebP logos and stops serving the one it replaces', function (): void {
    [$paths, $as] = projectInstallation();
    $first = uploadLogo($paths, $as['admin'], projectImage(96, 32, 'jpeg'), 'image/jpeg');
    $size = json(operation($paths, $as['admin'], 'project.settings.get'), 'settings.logo');
    $second = uploadLogo($paths, $as['admin'], projectImage(64, 64, 'webp'), 'image/webp');

    expect($size)->toMatchArray(['width' => 96, 'height' => 32])
        ->and($first)->toEndWith('.jpg')
        ->and(request('GET', "/api/project/logo/{$first}", $paths->root)->getStatusCode())->toBe(404)
        ->and(request('GET', "/api/project/logo/{$second}", $paths->root)->headers->get('Content-Type'))->toBe('image/webp');
});

it('refuses logos that are not small PNG, JPEG, or WebP images', function (string $data, string $type, array $errors): void {
    [$paths, $as] = projectInstallation();
    $response = operation($paths, $as['admin'], 'project.logo.upload', ['data' => $data, 'type' => $type]);

    expect($response->getStatusCode())->toBe(422)
        ->and(json($response, 'errors'))->toBe($errors)
        ->and(json(operation($paths, $as['admin'], 'project.settings.get'), 'settings.logo'))->toBeNull();
})->with([
    'SVG' => [
        base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
        'image/svg+xml',
        ['type' => 'unsupported_type'],
    ],
    'SVG declared as PNG' => [base64_encode('<svg xmlns="http://www.w3.org/2000/svg"/>'), 'image/png', ['data' => 'invalid_image']],
    'oversized' => [base64_encode(base64_decode(PNG) . str_repeat("\0", 1_048_576)), 'image/png', ['data' => 'too_large']],
    'mismatched type' => [PNG, 'image/jpeg', ['type' => 'type_mismatch']],
    'polyglot' => [
        base64_encode(base64_decode(PNG) . '<script>alert(document.cookie)</script>'),
        'image/png',
        ['data' => 'invalid_image'],
    ],
    'PHP inside' => [base64_encode(base64_decode(PNG) . '<?php echo 1;'), 'image/png', ['data' => 'invalid_image']],
    'PHP echo tag' => [base64_encode(base64_decode(PNG) . '<?=1?>'), 'image/png', ['data' => 'invalid_image']],
    'PHP short tag' => [base64_encode(base64_decode(PNG) . "<?\necho 1;"), 'image/png', ['data' => 'invalid_image']],
    'not base64' => ['not base64!', 'image/png', ['data' => 'invalid']],
    'missing' => ['', '', ['type' => 'required', 'data' => 'required']],
]);

it('lets only admins upload and remove the logo', function (): void {
    [$paths, $as] = projectInstallation();
    $file = uploadLogo($paths, $as['admin']);

    expect(operation($paths, $as['developer'], 'project.logo.upload', ['data' => PNG, 'type' => 'image/png'])->getStatusCode())->toBe(403)
        ->and(operation($paths, $as['developer'], 'project.logo.delete')->getStatusCode())->toBe(403)
        ->and(json(operation($paths, $as['admin'], 'project.logo.delete'), 'settings.logo'))->toBeNull()
        ->and(request('GET', "/api/project/logo/{$file}", $paths->root)->getStatusCode())->toBe(404)
        ->and(operation($paths, $as['admin'], 'project.logo.delete')->getStatusCode())->toBe(200);
});

it('removes replaced logo files only once they are an hour old', function (): void {
    [$paths, $as] = projectInstallation();
    $first = uploadLogo($paths, $as['admin']);
    $second = uploadLogo($paths, $as['admin'], projectImage(64, 64, 'webp'), 'image/webp');

    expect(is_file($paths->storage("project/{$first}")))->toBeTrue();

    touch($paths->storage("project/{$first}"), time() - 3601);
    operation($paths, $as['admin'], 'project.logo.delete');

    expect(is_file($paths->storage("project/{$first}")))->toBeFalse()
        ->and(is_file($paths->storage("project/{$second}")))->toBeTrue();

    touch($paths->storage("project/{$second}"), time() - 3601);
    $third = uploadLogo($paths, $as['admin']);

    expect(is_file($paths->storage("project/{$second}")))->toBeFalse()
        ->and(request('GET', "/api/project/logo/{$third}", $paths->root)->getStatusCode())->toBe(200);
});

it('keeps the logo served when a change of it rolls back', function (string $change): void {
    [$paths, $as] = projectInstallation();
    $file = uploadLogo($paths, $as['admin']);
    touch($paths->storage("project/{$file}"), time() - 7200);
    $container = new Container($paths);

    try {
        $container->connection()->transaction(static function () use ($container, $change): void {
            $project = $container->projectSettings();
            $change === 'replace' ? $project->replaceImage(ProjectImage::Logo, MediaFiles::webp(64, 64), 'image/webp', 'someone') : $project->removeImage(ProjectImage::Logo, 'someone');

            throw new RuntimeException('The change failed after the logo was handled.');
        });
    } catch (RuntimeException) {
        // The rollback is what this test is about.
    }

    expect(json(request('GET', '/api/project', $paths->root), 'logo.file'))->toBe($file)
        ->and(request('GET', "/api/project/logo/{$file}", $paths->root)->getStatusCode())->toBe(200);
})->with(['replace', 'remove']);

it('keeps a logo for the dark theme and an icon beside the logo, each replaced and removed alone', function (): void {
    [$paths, $as] = projectInstallation();
    $logo = uploadLogo($paths, $as['admin']);
    $dark = uploadLogo($paths, $as['admin'], projectImage(120, 40), image: 'logoDark');
    $icon = uploadLogo($paths, $as['token'], projectImage(128, 120), image: 'icon');
    $public = request('GET', '/api/project', $paths->root);

    expect(json($public, 'logo.file'))->toBe($logo)
        ->and(json($public, 'logoDark'))->toMatchArray(['file' => $dark, 'width' => 120, 'height' => 40])
        ->and(json($public, 'icon'))->toMatchArray(['file' => $icon, 'width' => 128, 'height' => 120])
        ->and(request('GET', "/api/project/logo/{$dark}", $paths->root)->getStatusCode())->toBe(200)
        ->and(request('GET', "/api/project/logo/{$icon}", $paths->root)->getStatusCode())->toBe(200);

    $deleted = operation($paths, $as['admin'], 'project.logo.delete', ['image' => 'logoDark']);

    expect(json($deleted, 'settings'))->toMatchArray(['logoDark' => null, 'icon' => ['file' => $icon, 'width' => 128, 'height' => 120]])
        ->and(json($deleted, 'settings.logo.file'))->toBe($logo)
        ->and(request('GET', "/api/project/logo/{$dark}", $paths->root)->getStatusCode())->toBe(404);

    // An hour later, a change of one image keeps the files of the others.
    foreach ([$logo, $dark, $icon] as $file) {
        touch($paths->storage("project/{$file}"), time() - 3601);
    }

    uploadLogo($paths, $as['admin']);

    expect(is_file($paths->storage("project/{$icon}")))->toBeTrue()
        ->and(is_file($paths->storage("project/{$logo}")))->toBeTrue()
        ->and(is_file($paths->storage("project/{$dark}")))->toBeFalse();
});

it('refuses images too small or of the wrong shape for their place', function (string $image, string $data, string $error): void {
    [$paths, $as] = projectInstallation();
    $response = operation($paths, $as['admin'], 'project.logo.upload', ['data' => $data, 'type' => 'image/png', 'image' => $image]);

    expect($response->getStatusCode())->toBe(422)
        ->and(json($response, 'errors'))->toBe(['data' => $error])
        ->and(json(operation($paths, $as['admin'], 'project.settings.get'), "settings.{$image}"))->toBeNull()
        ->and(glob($paths->storage('project/*')) ?: [])->toBe([]);
})->with([
    'a logo under 32 px high' => ['logo', projectImage(200, 31), 'too_small'],
    'a dark logo under 32 px high' => ['logoDark', projectImage(200, 31), 'too_small'],
    'an icon under 64 px' => ['icon', projectImage(63, 63), 'too_small'],
    'a wide icon' => ['icon', projectImage(200, 64), 'not_square'],
]);

it('refuses an image it does not know', function (): void {
    [$paths, $as] = projectInstallation();

    expect(json(operation($paths, $as['admin'], 'project.logo.upload', ['data' => projectImage(), 'type' => 'image/png', 'image' => 'banner']), 'errors'))->toBe(['image' => 'invalid'])
        ->and(json(operation($paths, $as['admin'], 'project.logo.delete', ['image' => 'banner']), 'errors'))->toBe(['image' => 'invalid']);
});

it('serves no other file through the logo route', function (): void {
    [$paths] = projectInstallation();
    file_put_contents($paths->storage('project-secret.png'), 'secret');

    expect(request('GET', '/api/project/logo/' . str_repeat('a', 32) . '.png', $paths->root)->getStatusCode())->toBe(404)
        ->and(request('GET', '/api/project/logo/..%2Fproject-secret.png', $paths->root)->getStatusCode())->toBe(404)
        ->and(request('GET', '/api/project/logo/database.sqlite', $paths->root)->getStatusCode())->toBe(404);
});

it('lets admins and developers edit the dashboard note, and everyone read it', function (): void {
    [$paths, $as] = projectInstallation();
    $note = "## Welcome\r\n\r\nPublish news **before noon**.\n";

    expect(json(operation($paths, $as['developer'], 'project.note.update', ['note' => $note]), 'settings.dashboardNote'))
        ->toBe("## Welcome\n\nPublish news **before noon**.")
        ->and(operation($paths, $as['editor'], 'project.note.update', ['note' => 'Mine'])->getStatusCode())->toBe(403)
        ->and(json(operation($paths, $as['editor'], 'project.settings.get'), 'settings.dashboardNote'))->toStartWith('## Welcome')
        ->and(json(operation($paths, $as['admin'], 'project.note.update', ['note' => str_repeat('a', 10_001)]), 'errors'))->toBe(['note' => 'too_long'])
        ->and(json(operation($paths, $as['admin'], 'project.note.update', ['note' => '']), 'settings.dashboardNote'))->toBe('');
});

it('logs who changed the project settings', function (): void {
    [$paths, $as] = projectInstallation();
    uploadLogo($paths, $as['admin']);
    $entries = (array) json(operation($paths, $as['admin'], 'operations.list'), 'entries');

    expect($entries[0] ?? null)->toMatchArray(['operation' => 'project.logo.upload', 'outcome' => 'succeeded']);
});

it('creates the settings tables on an installation made before them', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    $connection = Connection::open((new Container($paths))->config()->database, $paths->root);
    (new Migrator($connection, [new CreateUsersTable()]))->migrate();
    createUser($paths, Role::Admin);

    expect(json(operation($paths, signIn($paths), 'project.note.update', ['note' => 'Hello']), 'settings.dashboardNote'))->toBe('Hello')
        ->and(request('GET', '/api/project', $paths->root)->getStatusCode())->toBe(200);
});
