<?php

declare(strict_types=1);

use Croon\Config\DatabaseConfig;
use Croon\Container;
use Croon\Database\Connection;
use Croon\Database\Migration;
use Croon\Database\Migrations\Migrations;
use Croon\Database\Migrator;
use Croon\Paths;
use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\MediaFiles;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;
use Symfony\Component\HttpFoundation\Response;

/**
 * An installation with an admin, signed in; returns its paths and session.
 *
 * @return array{0: Paths, 1: string}
 */
function folderInstallation(): array
{
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);

    return [$paths, signIn($paths)];
}

/**
 * Creates a folder that must be accepted and returns its ID.
 */
function folder(Paths $paths, string $session, string $name, ?string $parentId = null): string
{
    return jsonText(operation($paths, $session, 'assetFolders.create', ['name' => $name, 'parentId' => $parentId]), 'folder.id');
}

/**
 * The library's folders, by ID.
 *
 * @return array<string, array<mixed>>
 */
function foldersById(Paths $paths, string $session): array
{
    $folders = [];

    foreach ((array) json(operation($paths, $session, 'assetFolders.list'), 'folders') as $folder) {
        if (is_array($folder) && is_string($folder['id'] ?? null)) {
            $folders[$folder['id']] = $folder;
        }
    }

    return $folders;
}

/**
 * IDs of the assets `assets.list` answers for this input, and its total.
 *
 * @param  array<string, mixed>  $input
 * @return array{0: list<mixed>, 1: mixed}
 */
function listedAssets(Paths $paths, string $session, array $input): array
{
    $response = operation($paths, $session, 'assets.list', $input);

    return [array_column((array) json($response, 'assets'), 'id'), json($response, 'total')];
}

it('creates folders up to three levels deep, with names unique among siblings', function (): void {
    [$paths, $session] = folderInstallation();
    $brand = folder($paths, $session, ' Brand ');
    $logos = folder($paths, $session, 'Logos', $brand);
    $dark = folder($paths, $session, 'Dark', $logos);
    $create = static fn(string $name, ?string $parentId = null): Response => operation($paths, $session, 'assetFolders.create', ['name' => $name, 'parentId' => $parentId]);
    $other = folder($paths, $session, 'logos');
    $renamed = operation($paths, $session, 'assetFolders.rename', ['id' => $other, 'name' => 'Icons']);
    $list = operation($paths, $session, 'assetFolders.list');

    expect(json($create('Too deep', $dark), 'errors'))->toBe(['parentId' => 'too_deep'])
        ->and(json($create('LOGOS', $brand), 'errors'))->toBe(['name' => 'taken'])
        ->and(json($create('brand'), 'errors'))->toBe(['name' => 'taken'])
        ->and(json($create('  '), 'errors'))->toBe(['name' => 'required'])
        ->and(json($create(str_repeat('a', 101)), 'errors'))->toBe(['name' => 'too_long'])
        ->and(json($create('a/b'), 'errors'))->toBe(['name' => 'invalid'])
        ->and(json($create('x', '019a8b7c-0000-7000-8000-000000000000'), 'errors'))->toBe(['parentId' => 'unknown'])
        ->and(json($create('x', 'nope'), 'errors'))->toBe(['parentId' => 'invalid'])
        ->and(json(operation($paths, $session, 'assetFolders.rename', ['id' => $other, 'name' => 'BRAND']), 'errors'))->toBe(['name' => 'taken'])
        ->and(json($renamed, 'folder.name'))->toBe('Icons')
        ->and(json($list, 'maxDepth'))->toBe(3)
        // In tree order: each folder followed by its subfolders, siblings by name.
        ->and(array_column((array) json($list, 'folders'), 'name'))->toBe(['Brand', 'Logos', 'Dark', 'Icons'])
        ->and(json($list, 'folders.2'))->toMatchArray(['id' => $dark, 'parentId' => $logos, 'path' => ['Brand', 'Logos', 'Dark'], 'depth' => 3, 'assets' => 0, 'folders' => 0])
        ->and(json($list, 'folders.0.folders'))->toBe(1);
});

it('moves folders within the depth limit, never inside themselves', function (): void {
    [$paths, $session] = folderInstallation();
    $a = folder($paths, $session, 'A');
    $b = folder($paths, $session, 'B', $a);
    $c = folder($paths, $session, 'C');
    $d = folder($paths, $session, 'D', $c);
    $e = folder($paths, $session, 'E', $d);
    $sameName = folder($paths, $session, 'B');
    $move = static fn(string $id, ?string $parentId): Response => operation($paths, $session, 'assetFolders.move', ['id' => $id, 'parentId' => $parentId]);

    expect(json($move($a, $b), 'errors'))->toBe(['parentId' => 'inside_itself'])
        ->and(json($move($a, $a), 'errors'))->toBe(['parentId' => 'inside_itself'])
        // C holds two levels: inside B (level 2) it would reach level 4.
        ->and(json($move($c, $b), 'errors'))->toBe(['parentId' => 'too_deep'])
        ->and(json($move($sameName, $a), 'errors'))->toBe(['name' => 'taken'])
        ->and(json(operation($paths, $session, 'assetFolders.move', ['id' => $c]), 'errors'))->toBe(['parentId' => 'required'])
        ->and(json($move($c, $a), 'errors'))->toBe(['parentId' => 'too_deep'])
        ->and(json($move($d, $a), 'folder'))->toMatchArray(['parentId' => $a, 'depth' => 2])
        ->and(foldersById($paths, $session)[$e]['path'] ?? null)->toBe(['A', 'D', 'E'])
        ->and(json($move($d, null), 'folder'))->toMatchArray(['parentId' => null, 'path' => ['D']])
        ->and(operation($paths, $session, 'assetFolders.move', ['id' => '019a8b7c-0000-7000-8000-000000000000', 'parentId' => null])->getStatusCode())->toBe(404);
});

it('files assets in folders without changing their files or URLs', function (): void {
    [$paths, $session] = folderInstallation();
    $photos = folder($paths, $session, 'Photos');
    $docs = folder($paths, $session, 'Docs');
    $inside = MediaFiles::create($paths, $session, 'Inside.png', MediaFiles::png(10, 10), ['folder' => $photos]);
    $insideId = jsonText($inside, 'asset.id');
    $loose = MediaFiles::asset($paths, $session, 'Loose.png', MediaFiles::png(12, 12));
    $pdf = MediaFiles::asset($paths, $session, 'Guide.pdf', "%PDF-1.4\n%%EOF\n");
    $moved = operation($paths, $session, 'assets.move', ['ids' => [$loose, $pdf], 'folder' => $docs]);
    $url = jsonText(operation($paths, $session, 'assets.get', ['id' => $loose]), 'asset.url');

    expect(json($inside, 'asset.folder'))->toBe($photos)
        ->and(json($moved, 'moved'))->toBe(2)
        ->and($url)->toBe("media/{$loose}/r1/loose.png")
        ->and(is_file($paths->media("{$loose}/r1/loose.png")))->toBeTrue()
        ->and(listedAssets($paths, $session, ['folder' => $photos]))->toBe([[$insideId], 1])
        ->and(listedAssets($paths, $session, ['folder' => $docs]))->toBe([[$pdf, $loose], 2])
        ->and(listedAssets($paths, $session, ['folder' => null]))->toBe([[], 0])
        ->and(listedAssets($paths, $session, [])[1])->toBe(3)
        ->and(foldersById($paths, $session)[$docs]['assets'] ?? null)->toBe(2);

    operation($paths, $session, 'assets.move', ['ids' => [$pdf], 'folder' => null]);

    expect(listedAssets($paths, $session, ['folder' => null]))->toBe([[$pdf], 1])
        ->and(json(operation($paths, $session, 'assets.move', ['ids' => [$pdf, '019a8b7c-0000-7000-8000-000000000000'], 'folder' => $docs]), 'errors'))->toBe(['ids' => 'unknown'])
        ->and(json(operation($paths, $session, 'assets.move', ['ids' => [], 'folder' => 'x']), 'errors'))->toBe(['folder' => 'invalid', 'ids' => 'invalid'])
        ->and(json(operation($paths, $session, 'assets.move', ['ids' => [$pdf]]), 'errors'))->toBe(['folder' => 'required'])
        ->and(json(operation($paths, $session, 'assets.list', ['folder' => '019a8b7c-0000-7000-8000-000000000000']), 'errors'))->toBe(['folder' => 'unknown'])
        // Moving an asset leaves it in the folder when its texts change later.
        ->and(json(operation($paths, $session, 'assets.update', ['id' => $insideId, 'alt' => ['en' => 'Kept']]), 'asset.folder'))->toBe($photos);
});

it('files assets at the root when their folder is gone, however they got there', function (): void {
    [$paths, $session] = folderInstallation();
    $gone = folder($paths, $session, 'Gone');
    $asset = MediaFiles::asset($paths, $session, 'a.png', MediaFiles::png());
    $connection = (new Container($paths))->connection();
    // A move that crossed the folder's deletion leaves an asset in a folder that does not exist.
    $connection->execute('UPDATE ' . $connection->table('assets') . " SET folder_id = '019a8b7c-0000-7000-8000-00000000dead' WHERE id = :id", ['id' => $asset]);
    operation($paths, $session, 'assetFolders.delete', ['id' => $gone]);
    $moved = operation($paths, $session, 'assets.move', ['ids' => [$asset], 'folder' => $gone]);
    $uploaded = MediaFiles::create($paths, $session, 'b.png', MediaFiles::png(14, 14), ['folder' => $gone]);

    expect(json($moved, 'folder'))->toBeNull()
        ->and(json($moved, 'moved'))->toBe(1)
        ->and(json($uploaded, 'asset.folder'))->toBeNull()
        ->and(listedAssets($paths, $session, ['folder' => null])[1])->toBe(2);

    $connection->execute('UPDATE ' . $connection->table('assets') . " SET folder_id = '019a8b7c-0000-7000-8000-00000000dead' WHERE id = :id", ['id' => $asset]);

    expect(listedAssets($paths, $session, ['folder' => null])[1])->toBe(2);
});

it('shows a folder the root does not reach at the top, so nothing vanishes', function (): void {
    [$paths, $session] = folderInstallation();
    $orphan = folder($paths, $session, 'Orphan');
    $a = folder($paths, $session, 'Loop A');
    $b = folder($paths, $session, 'Loop B', $a);
    $connection = (new Container($paths))->connection();
    $table = $connection->table('asset_folders');
    $connection->execute("UPDATE {$table} SET parent_id = '019a8b7c-0000-7000-8000-00000000dead' WHERE id = :id", ['id' => $orphan]);
    $connection->execute("UPDATE {$table} SET parent_id = :b WHERE id = :a", ['a' => $a, 'b' => $b]);
    $folders = foldersById($paths, $session);
    $names = array_column((array) json(operation($paths, $session, 'assetFolders.list'), 'folders'), 'name');
    $renamed = operation($paths, $session, 'assetFolders.rename', ['id' => $orphan, 'name' => 'Found']);

    // The orphan sits with the top folders; a cycle's first folder by name follows them.
    expect($names)->toBe(['Orphan', 'Loop A', 'Loop B'])
        ->and($folders[$orphan] ?? [])->toMatchArray(['parentId' => null, 'path' => ['Orphan']])
        ->and($folders[$a] ?? [])->toMatchArray(['parentId' => null, 'depth' => 1])
        ->and($folders[$b]['path'] ?? null)->toBe(['Loop A', 'Loop B'])
        // Changing it stores it at the top.
        ->and(json($renamed, 'folder.parentId'))->toBeNull()
        ->and($connection->fetchValue("SELECT parent_id FROM {$table} WHERE id = :id", ['id' => $orphan]))->toBeNull();
});

it('takes the folders lock in every change, so changes run one at a time', function (): void {
    [$paths, $session] = folderInstallation();
    $connection = (new Container($paths))->connection();
    $version = static fn(): mixed => $connection->fetchValue('SELECT version FROM ' . $connection->table('locks') . " WHERE name = 'asset_folders'");
    $before = $version();
    $id = folder($paths, $session, 'One');
    operation($paths, $session, 'assetFolders.rename', ['id' => $id, 'name' => 'Two']);
    operation($paths, $session, 'assetFolders.move', ['id' => $id, 'parentId' => null]);
    operation($paths, $session, 'assetFolders.delete', ['id' => $id]);

    expect($before)->toBe(0)
        ->and($version())->toBe(4);
});

it('deletes a folder by moving what it holds up to its parent', function (): void {
    [$paths, $session] = folderInstallation();
    $parent = folder($paths, $session, 'Parent');
    $doomed = folder($paths, $session, 'Doomed', $parent);
    folder($paths, $session, 'Logos', $parent);
    $logos = folder($paths, $session, 'logos', $doomed);
    $other = folder($paths, $session, 'Other', $doomed);
    $asset = jsonText(MediaFiles::create($paths, $session, 'a.png', MediaFiles::png(), ['folder' => $doomed]), 'asset.id');
    $deleted = operation($paths, $session, 'assetFolders.delete', ['id' => $doomed]);
    $folders = foldersById($paths, $session);
    $top = folder($paths, $session, 'Top');
    $child = jsonText(MediaFiles::create($paths, $session, 'b.png', MediaFiles::png(20, 20), ['folder' => $top]), 'asset.id');
    operation($paths, $session, 'assetFolders.delete', ['id' => $top]);

    expect(json($deleted, 'moved'))->toBe(['assets' => 1, 'folders' => 2])
        ->and(isset($folders[$doomed]))->toBeFalse()
        // Its parent has a Logos already: the subfolder takes a number.
        ->and($folders[$logos]['name'] ?? null)->toBe('logos (2)')
        ->and($folders[$logos]['parentId'] ?? null)->toBe($parent)
        ->and($folders[$other]['path'] ?? null)->toBe(['Parent', 'Other'])
        ->and(json(operation($paths, $session, 'assets.get', ['id' => $asset]), 'asset.folder'))->toBe($parent)
        ->and(json(operation($paths, $session, 'assets.get', ['id' => $child]), 'asset.folder'))->toBeNull()
        ->and(operation($paths, $session, 'assetFolders.delete', ['id' => $doomed])->getStatusCode())->toBe(404);
});

it('lets anyone with content.manage see folders, and only media.manage change them', function (): void {
    [$paths, $admin] = folderInstallation();
    $folder = folder($paths, $admin, 'Shared');
    $asset = MediaFiles::asset($paths, $admin, 'a.png', MediaFiles::png());
    $session = static function (array $permissions, string $email) use ($paths, $admin): string {
        $role = jsonText(operation($paths, $admin, 'roles.create', [
            'name' => 'Role ' . $email,
            'permissions' => $permissions,
            'scope' => ['models' => null, 'locales' => null],
        ]), 'role.id');
        createUser($paths, $role, $email);

        return signIn($paths, $email);
    };
    $reader = $session(['content.manage'], 'reader@example.com');
    $uploader = $session(['content.manage', 'media.manage'], 'uploader@example.com');
    $reason = static fn(Response $response): mixed => json($response, 'reason');

    expect(operation($paths, $reader, 'assetFolders.list')->getStatusCode())->toBe(200)
        ->and(listedAssets($paths, $reader, ['folder' => null])[1])->toBe(1)
        ->and($reason(operation($paths, $reader, 'assetFolders.create', ['name' => 'No'])))->toBe('forbidden')
        ->and($reason(operation($paths, $reader, 'assetFolders.rename', ['id' => $folder, 'name' => 'No'])))->toBe('forbidden')
        ->and($reason(operation($paths, $reader, 'assetFolders.move', ['id' => $folder, 'parentId' => null])))->toBe('forbidden')
        ->and($reason(operation($paths, $reader, 'assetFolders.delete', ['id' => $folder])))->toBe('forbidden')
        ->and($reason(operation($paths, $reader, 'assets.move', ['ids' => [$asset], 'folder' => $folder])))->toBe('forbidden')
        ->and(operation($paths, $uploader, 'assetFolders.create', ['name' => 'Yes', 'parentId' => $folder])->getStatusCode())->toBe(200)
        ->and(operation($paths, $uploader, 'assets.move', ['ids' => [$asset], 'folder' => $folder])->getStatusCode())->toBe(200)
        ->and(operation($paths, $uploader, 'assetFolders.delete', ['id' => $folder])->getStatusCode())->toBe(200);
});

it('filters by media type, combined with folders and search, with true totals', function (): void {
    [$paths, $session] = folderInstallation();
    $folder = folder($paths, $session, 'Mixed');
    $png = MediaFiles::asset($paths, $session, 'photo.png', MediaFiles::png());
    $svg = MediaFiles::asset($paths, $session, 'icon.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 8 8"><circle r="4"/></svg>');
    $zip = MediaFiles::asset($paths, $session, 'bundle.zip', MediaFiles::zip(['a.txt' => 'hello']));
    $pdf = MediaFiles::asset($paths, $session, 'photo book.pdf', "%PDF-1.4\n%%EOF\n");
    operation($paths, $session, 'assets.move', ['ids' => [$svg, $pdf], 'folder' => $folder]);

    expect(listedAssets($paths, $session, ['types' => ['image/svg+xml']]))->toBe([[$svg], 1])
        ->and(listedAssets($paths, $session, ['types' => ['application/zip']]))->toBe([[$zip], 1])
        ->and(listedAssets($paths, $session, ['kinds' => ['document']]))->toBe([[$pdf, $zip], 2])
        ->and(listedAssets($paths, $session, ['kinds' => ['image'], 'folder' => null]))->toBe([[$png], 1])
        ->and(listedAssets($paths, $session, ['kinds' => ['image'], 'folder' => $folder]))->toBe([[$svg], 1])
        ->and(listedAssets($paths, $session, ['search' => 'photo']))->toBe([[$pdf, $png], 2])
        ->and(listedAssets($paths, $session, ['search' => 'photo', 'folder' => $folder]))->toBe([[$pdf], 1])
        ->and(listedAssets($paths, $session, ['search' => 'photo', 'kinds' => ['image']]))->toBe([[$png], 1])
        ->and(json(operation($paths, $session, 'assets.list', ['types' => ['text/html'], 'unused' => 'yes']), 'errors'))
        ->toBe(['types' => 'invalid', 'unused' => 'invalid']);
});

it('lists assets no record, block, or setting uses, in one query', function (): void {
    $content = ContentFixture::create();
    [$paths, $session] = [$content->paths, $content->session];
    $hero = jsonText(operation($paths, $session, 'models.create', ['apiKey' => 'hero', 'kind' => 'block', 'label' => 'Hero']), 'model.id');
    $content->addField($hero, ['apiKey' => 'image', 'type' => 'media', 'label' => 'Image']);
    $content->addField($content->newsModel, ['apiKey' => 'cover', 'type' => 'media', 'label' => 'Cover']);
    $content->addField($content->newsModel, ['apiKey' => 'files', 'type' => 'gallery', 'label' => 'Files', 'localized' => true, 'settings' => ['kinds' => ['document']]]);
    $content->addField($content->newsModel, ['apiKey' => 'sections', 'type' => 'blocks', 'label' => 'Sections', 'settings' => ['models' => [$hero]]]);
    $asset = static fn(string $name, string $bytes): string => MediaFiles::asset($paths, $session, $name, $bytes);
    $published = $asset('published.png', MediaFiles::png(10, 10));
    $draft = $asset('draft.png', MediaFiles::png(11, 11));
    $inBlock = $asset('block.png', MediaFiles::png(12, 12));
    $inOneLanguage = $asset('catala.pdf', "%PDF-1.4\n%%EOF\n");
    $favicon = $asset('favicon.png', MediaFiles::png(64, 64));
    $iphone = $asset('iphone.png', MediaFiles::png(180, 180));
    $sharing = $asset('sharing.png', MediaFiles::png(1200, 630));
    $unused = $asset('unused.png', MediaFiles::png(13, 13));
    $folder = folder($paths, $session, 'Old');
    $unusedInFolder = jsonText(MediaFiles::create($paths, $session, 'old.png', MediaFiles::png(14, 14), ['folder' => $folder, 'allowDuplicate' => true]), 'asset.id');
    $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'cover' => $published]);
    $content->record($content->newsModel, ['title' => ['ca' => 'Esborrany', 'en' => 'Draft'], 'cover' => $draft], publish: false);
    $content->record($content->newsModel, [
        'title' => ['ca' => 'Blocs', 'en' => 'Blocks'],
        'files' => ['ca' => [$inOneLanguage], 'en' => []],
        'sections' => [['type' => $hero, 'values' => ['image' => $inBlock]]],
    ], publish: false);
    $seo = operation($paths, $session, 'seo.defaults.update', [
        'favicon' => $favicon,
        'appleTouchIcon' => $iphone,
        'locales' => ['ca' => ['image' => $sharing]],
    ]);
    expect($seo->getStatusCode())->toBe(200, (string) $seo->getContent());

    expect(listedAssets($paths, $session, ['unused' => true]))->toBe([[$unusedInFolder, $unused], 2])
        ->and(listedAssets($paths, $session, ['unused' => true, 'folder' => $folder]))->toBe([[$unusedInFolder], 1])
        ->and(listedAssets($paths, $session, ['unused' => true, 'search' => 'unused']))->toBe([[$unused], 1])
        ->and(listedAssets($paths, $session, ['unused' => false])[1])->toBe(9);
});

it('starts every asset stored before folders existed at the root', function (): void {
    $paths = TemporaryInstallation::create();
    $connection = Connection::open(DatabaseConfig::sqlite(), $paths->root);
    $before = array_values(array_filter(Migrations::all(), static fn(Migration $migration): bool => $migration->id() < '2026_11_17_000016'));
    (new Migrator($connection, $before))->migrate();
    $connection->execute(
        'INSERT INTO ' . $connection->table('assets') . " (id, kind, mime, size, name, file, width, height, orientation, hash, alt, title, revision, created_by, updated_by, created_at, updated_at)
        VALUES ('019a8b7c-0000-7000-8000-000000000001', 'document', 'application/pdf', 9, 'a.pdf', 'a.pdf', NULL, NULL, 1, 'h', '{}', '{}', 1, 'u', 'u', '2026-11-16 10:00:00', '2026-11-16 10:00:00')",
    );
    (new Migrator($connection))->migrate();

    expect($connection->fetchValue('SELECT COUNT(*) FROM ' . $connection->table('assets') . ' WHERE folder_id IS NULL'))->toBe(1)
        ->and($connection->fetchValue('SELECT COUNT(*) FROM ' . $connection->table('asset_folders')))->toBe(0);
});
