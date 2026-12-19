<?php

declare(strict_types=1);

use Croon\Application;
use Croon\Backups\BackupFailed;
use Croon\Backups\BackupStore;
use Croon\Backups\Restore\RestoredFiles;
use Croon\Backups\Restore\RestoredSqlite;
use Croon\Backups\ZipProgress;
use Croon\Backups\ZipWriter;
use Croon\Config\ConfigFile;
use Croon\Config\DatabaseConfig;
use Croon\Database\Connection;
use Croon\Jobs\BatchLimits;
use Croon\Jobs\JobState;
use Croon\Mail\MailSettingsRepository;
use Croon\Paths;
use Croon\Support\SecretBox;
use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\MediaFiles;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Update\Maintenance;
use Croon\Update\ProInstaller;
use Croon\Update\ReleaseInstaller;
use Croon\Update\UpdateStore;
use Croon\Users\Role;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

const RESTORED_PHOTO = '019a8b7c-0000-7000-8000-00000000000a/r1/photo.jpg';

const LATER_PHOTO = '019a8b7c-0000-7000-8000-00000000000b/r1/later.jpg';

/**
 * Calls the admin API as the session `$session`, until the job ends, stops
 * with an error, or reaches the stage `$until`.
 *
 * @param  array<mixed>  $job
 * @return array<mixed>
 */
function advanceRestore(Paths $paths, string $session, array $job, ?string $until = null): array
{
    for ($batch = 0; $batch < 200; $batch++) {
        if (($job['state'] ?? null) !== 'converting' || ($job['error'] ?? null) !== null || (reported($job, 'stage')) === $until) {
            break;
        }

        $job = (array) json(operation($paths, $session, 'backups.run', ['id' => $job['id'] ?? '']), 'job');
    }

    return $job;
}

/**
 * @return array<mixed>
 */
function startRestore(Paths $paths, string $session, string $file): array
{
    $response = operation($paths, $session, 'backups.restore', ['file' => $file]);

    return json($response, 'job') === null ? throw new LogicException((string) $response->getContent()) : (array) json($response, 'job');
}

/**
 * @param  array<mixed>  $job
 */
function reported(array $job, string $key): mixed
{
    $report = $job['report'] ?? null;

    return is_array($report) ? $report[$key] ?? null : null;
}

/**
 * @param  array<mixed>  $job
 */
function reportedFile(array $job, string $key): string
{
    $file = reported($job, $key);

    return is_string($file) ? $file : throw new LogicException("The job names no {$key}.");
}

function putFile(string $path, string $contents): void
{
    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), recursive: true);
    }

    file_put_contents($path, $contents);
}

/**
 * An installation that was backed up with one record and one photo, and
 * changed in every part since: a record, a model, a person, and the files.
 *
 * @return array{ContentFixture, string} the installation and its backup's file
 */
function changedSinceBackup(bool $media = true): array
{
    $content = ContentFixture::create();
    $paths = $content->paths;
    $content->record($content->categoryModel, ['name' => 'Travel']);
    putFile($paths->media('.htaccess'), '# rules');
    putFile($paths->media(RESTORED_PHOTO), 'photo then');
    putFile($paths->storage('private/pro/file-a'), 'sent then');
    $job = advanceRestore($paths, $content->session, (array) json(operation($paths, $content->session, 'backups.create', ['media' => $media]), 'job'));
    $file = reported($job, 'file');

    $content->record($content->categoryModel, ['name' => 'Food']);
    operation($paths, $content->session, 'models.create', ['apiKey' => 'later', 'kind' => 'collection', 'label' => 'Later']);
    createUser($paths, Role::Editor, 'later@example.com');
    putFile($paths->media(RESTORED_PHOTO), 'photo now');
    putFile($paths->media(LATER_PHOTO), 'later');
    putFile($paths->storage('private/pro/file-b'), 'sent now');

    return [$content, is_string($file) ? $file : throw new LogicException('No backup was made.')];
}

/** @return list<string> */
function categoryNames(Paths $paths): array
{
    $names = array_column((array) json(request('GET', '/api/content/category', $paths->root), 'data'), 'name');
    sort($names);

    return array_values(array_filter($names, is_string(...)));
}

function uploadBackup(Paths $paths, string $session, string $archive): Response
{
    $bytes = (string) file_get_contents($archive);
    $id = jsonText(MediaFiles::send($paths, $session, 'POST', '/api/admin/uploads', json: ['name' => 'backup.zip', 'size' => strlen($bytes), 'purpose' => 'backup']), 'upload.id');
    MediaFiles::chunk($paths, $session, $id, 0, $bytes);

    return operation($paths, $session, 'backups.upload', ['upload' => $id]);
}

/**
 * Writes a backup's archive again with other entries, and its manifest by
 * `$manifest`.
 *
 * @param  array<string, string>  $add
 * @param  callable(array<mixed>): array<mixed>  $manifest
 */
function forgeBackup(string $source, string $target, callable $manifest, array $add = []): void
{
    $zip = new ZipArchive();
    $zip->open($source);
    $writer = ZipWriter::open($target, ZipProgress::fromArray([]));
    $files = [];

    for ($index = 0; $index < $zip->numFiles; $index++) {
        $name = (string) $zip->getNameIndex($index);

        if ($name !== 'manifest.json') {
            $files[$name] = (string) $zip->getFromIndex($index);
        }
    }

    foreach ($add + $files as $name => $contents) {
        $writer->addString($name, $contents, time());
    }

    $decoded = (array) json_decode((string) $zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);

    foreach ($add as $name => $contents) {
        $decoded['files'] = [...(array) $decoded['files'], ['path' => $name, 'size' => strlen($contents), 'sha256' => hash('sha256', $contents)]];
    }

    $writer->addString('manifest.json', json_encode($manifest($decoded), JSON_THROW_ON_ERROR), time());
    $writer->finish();
    $writer->close();
    $zip->close();
}

it('puts the installation back as the backup holds it, with a backup of how it was', function (): void {
    [$content, $file] = changedSinceBackup();
    $paths = $content->paths;
    $config = file_get_contents($paths->config());
    $listed = operation($paths, $content->session, 'backups.list');

    // What the backup holds, beside what there is now.
    expect(json($listed, 'backups.0.content'))->toBe(['models' => 3, 'records' => 1])
        ->and(json($listed, 'content'))->toBe(['models' => 4, 'records' => 2])
        ->and(categoryNames($paths))->toBe(['Food', 'Travel']);

    $job = advanceRestore($paths, $content->session, startRestore($paths, $content->session, $file));
    expect($job['state'])->toBe('done')
        ->and(reported($job, 'stage'))->toBe('done')
        ->and(categoryNames($paths))->toBe(['Travel'])
        ->and(file_get_contents($paths->media(RESTORED_PHOTO)))->toBe('photo then')
        ->and(is_file($paths->media(LATER_PHOTO)))->toBeFalse()
        ->and(file_get_contents($paths->media('.htaccess')))->toBe('# rules')
        ->and(is_file($paths->storage('private/pro/file-a')))->toBeTrue()
        ->and(is_file($paths->storage('private/pro/file-b')))->toBeFalse()
        ->and(glob($paths->schema('models/later*')))->toBe([])
        ->and(file_get_contents($paths->config()))->toBe($config)
        // Nothing is left behind, and the site answers.
        ->and(glob($paths->storage('restore/*')))->toBe([])
        ->and(is_file($paths->storage('maintenance.json')))->toBeFalse();

    // Everyone is signed out, and signs in with the accounts of the backup.
    expect(operation($paths, $content->session, 'me.get')->getStatusCode())->toBe(401)
        ->and(request('POST', '/api/auth/login', $paths->root, json: '{"email":"later@example.com","password":"correct horse battery"}')->getStatusCode())->toBe(401);

    $session = signIn($paths);
    $after = operation($paths, $session, 'backups.list');
    $safety = json($after, 'backups.0');

    expect(json(operation($paths, $session, 'schema.status'), 'pending'))->toBeFalsy()
        ->and(json($after, 'job'))->toBeNull()
        ->and($safety)->toMatchArray(['file' => reported($job, 'safety'), 'reason' => ['kind' => 'restore'], 'content' => ['models' => 4, 'records' => 2], 'media' => true])
        ->and(json($after, 'backups.0.verification.valid'))->toBeTrue();

    // That backup is the way back.
    $back = advanceRestore($paths, $session, startRestore($paths, $session, jsonText($after, 'backups.0.file')));

    expect($back['state'])->toBe('done')
        ->and(categoryNames($paths))->toBe(['Food', 'Travel'])
        ->and(file_get_contents($paths->media(RESTORED_PHOTO)))->toBe('photo now')
        ->and(file_get_contents($paths->media(LATER_PHOTO)))->toBe('later')
        ->and(glob($paths->schema('models/later*')))->toHaveCount(1);
});

it('leaves the media library as it is when the backup holds none', function (): void {
    [$content, $file] = changedSinceBackup(media: false);
    $paths = $content->paths;
    $job = advanceRestore($paths, $content->session, startRestore($paths, $content->session, $file));

    expect($job['state'])->toBe('done')
        ->and(categoryNames($paths))->toBe(['Travel'])
        ->and(file_get_contents($paths->media(RESTORED_PHOTO)))->toBe('photo now')
        ->and(is_file($paths->media(LATER_PHOTO)))->toBeTrue();
});

it('tells by its files whether an older backup holds the media library', function (): void {
    [$content, $file] = changedSinceBackup();
    $paths = $content->paths;
    $copy = sys_get_temp_dir() . '/croon-older-' . bin2hex(random_bytes(6)) . '.zip';
    forgeBackup($paths->storage('backups/' . $file), $copy, static fn(array $manifest): array => array_diff_key($manifest, ['media' => true]));
    $uploaded = uploadBackup($paths, $content->session, $copy);
    unlink($copy);
    $job = advanceRestore($paths, $content->session, startRestore($paths, $content->session, jsonText($uploaded, 'backup.file')));

    expect(json($uploaded, 'backup.media'))->toBeTrue()
        ->and($job['state'])->toBe('done')
        ->and(file_get_contents($paths->media(RESTORED_PHOTO)))->toBe('photo then');
});

it('removes the structure when the backup was made before there was any', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $session = signIn($paths);
    $made = advanceRestore($paths, $session, (array) json(operation($paths, $session, 'backups.create'), 'job'));
    operation($paths, $session, 'models.create', ['apiKey' => 'news', 'kind' => 'collection', 'label' => 'News']);
    $file = reported($made, 'file');
    $job = advanceRestore($paths, $session, startRestore($paths, $session, is_string($file) ? $file : ''));
    $again = signIn($paths);

    expect($job['state'])->toBe('done')
        ->and(glob($paths->schema('models/*')))->toBe([])
        ->and(json(operation($paths, $again, 'schema.changes'), 'changes'))->toBe([]);
});

it('holds back the panel while it backs up what it replaces, and lets sites read', function (): void {
    [$content, $file] = changedSinceBackup();
    $paths = $content->paths;
    $job = advanceRestore($paths, $content->session, startRestore($paths, $content->session, $file), until: 'safety');

    // Until then people work on.
    expect(operation($paths, $content->session, 'models.list')->getStatusCode())->not->toBe(503);

    $job = advanceRestore($paths, $content->session, $job, until: 'swap');
    $held = operation($paths, $content->session, 'project.settings.get');

    expect($held->getStatusCode())->toBe(503)
        ->and(json($held, 'reason'))->toBe('maintenance')
        ->and(categoryNames($paths))->toBe(['Food', 'Travel'])
        ->and(json(operation($paths, $content->session, 'backups.list'), 'job.id'))->toBe($job['id']);

    // It stops until the last moment, and everything goes on as it was.
    expect(json(operation($paths, $content->session, 'backups.cancel', ['id' => $job['id']]), 'job.state'))->toBe('cancelled')
        ->and(operation($paths, $content->session, 'project.settings.get')->getStatusCode())->toBe(200)
        ->and(glob($paths->storage('restore/*')))->toBe([])
        ->and(categoryNames($paths))->toBe(['Food', 'Travel']);
});

it('backs up again when people could work after the first copy', function (): void {
    [$content, $file] = changedSinceBackup();
    $paths = $content->paths;
    $job = advanceRestore($paths, $content->session, startRestore($paths, $content->session, $file), until: 'swap');
    $first = reported($job, 'safety');

    // The panel was closed, and maintenance mode lapsed.
    unlink($paths->storage('maintenance.json'));
    $content->record($content->categoryModel, ['name' => 'Meanwhile']);
    $next = (array) json(operation($paths, $content->session, 'backups.run', ['id' => $job['id']]), 'job');

    expect(reported($next, 'stage'))->toBe('safety')
        ->and(categoryNames($paths))->toBe(['Food', 'Meanwhile', 'Travel']);

    $done = advanceRestore($paths, $content->session, $next);

    expect($done['state'])->toBe('done')
        ->and(reported($done, 'safety'))->not->toBe($first)
        ->and(json(operation($paths, signIn($paths), 'backups.list'), 'backups.0.content.records'))->toBe(3);
});

it('backs up again when people could work while the first copy was being checked', function (): void {
    [$content, $file] = changedSinceBackup();
    $paths = $content->paths;
    $job = advanceRestore($paths, $content->session, startRestore($paths, $content->session, $file), until: 'check');
    $first = reported($job, 'safety');

    // The check starts, then the panel is closed and maintenance mode lapses.
    $job = (array) json(operation($paths, $content->session, 'backups.run', ['id' => $job['id']]), 'job');
    unlink($paths->storage('maintenance.json'));
    $content->record($content->categoryModel, ['name' => 'Meanwhile']);

    $done = advanceRestore($paths, $content->session, $job);

    expect(reported($job, 'stage'))->toBe('check')
        ->and($done)->toMatchArray(['state' => 'done', 'error' => null])
        ->and(reported($done, 'safety'))->not->toBe($first)
        ->and(json(operation($paths, signIn($paths), 'backups.list'), 'backups.0.content.records'))->toBe(3);
});

it('binds the saved mail password to its server before restoring, whatever the backup then brings', function (): void {
    [$content, $file] = changedSinceBackup();
    $paths = $content->paths;
    $container = testContainer($paths);
    $unbound = json_encode((new SecretBox($container->config()->secret, 'settings'))->encrypt('mailbox password', 'settings/mail.smtpPassword'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $container->connection()->execute(
        "INSERT INTO croon_settings (name, value, updated_by, updated_at) VALUES ('mail.smtpPassword', :value, 'admin', '2026-11-20 12:00:00')",
        ['value' => $unbound],
    );
    // Updated from a release that did not bind passwords, and nothing has read the mail settings since.
    @unlink($paths->storage(MailSettingsRepository::BOUND_MARKER));

    startRestore($paths, $content->session, $file);

    expect(is_file($paths->storage(MailSettingsRepository::BOUND_MARKER)))->toBeTrue()
        ->and($container->connection()->fetchValue("SELECT value FROM croon_settings WHERE name = 'mail.smtpPassword'"))->not->toBe($unbound)
        ->and($container->mailSettings()->get()->smtpPassword)->toBe('mailbox password');
});

it('leaves what is not Croon\'s in the media library, and refuses to replace files no backup holds', function (): void {
    [$content, $file] = changedSinceBackup();
    $paths = $content->paths;
    putFile($paths->media('brochures/prices.pdf'), 'by FTP');
    putFile($paths->schema('models/build.sh'), 'echo 1');

    $refused = operation($paths, $content->session, 'backups.restore', ['file' => $file]);

    expect($refused->getStatusCode())->toBe(409)
        ->and([json($refused, 'reason'), json($refused, 'files')])->toBe(['unheld_files', ['schema/models/build.sh']]);

    unlink($paths->schema('models/build.sh'));

    expect(advanceRestore($paths, $content->session, startRestore($paths, $content->session, $file))['state'])->toBe('done')
        ->and(file_get_contents($paths->media('brochures/prices.pdf')))->toBe('by FTP')
        ->and(file_exists($paths->media(LATER_PHOTO)))->toBeFalse();
});

it('does not start while Croon Pro is being installed', function (): void {
    [$content, $file] = changedSinceBackup();
    $container = testContainer($content->paths);
    $container->jobs()->create(ProInstaller::KIND, ReleaseInstaller::SUBJECT, JobState::Converting, [], 1, 'someone');

    expect(json(operation($content->paths, $content->session, 'backups.restore', ['file' => $file]), 'reason'))->toBe('update_running');
});

it('answers without the database while another request exchanges it', function (): void {
    $paths = ContentFixture::create()->paths;
    (new Maintenance($paths->storage('maintenance.json')))->enter(new DateTimeImmutable(), Maintenance::RESTORE);
    $lock = fopen($paths->storage('restore.lock'), 'c');
    assert($lock !== false);
    flock($lock, LOCK_EX);
    rename($paths->storage('database.sqlite'), $paths->storage('moved.sqlite'));

    $held = (new Application($paths->root))->handle(Request::create('/api/content/post'));

    expect($held->getStatusCode())->toBe(503)
        ->and(is_file($paths->storage('database.sqlite')))->toBeFalse();

    fclose($lock);
    rename($paths->storage('moved.sqlite'), $paths->storage('database.sqlite'));

    // Nobody is at it, so the next request ends it.
    (new Application($paths->root))->handle(Request::create('/api/health'));

    expect(is_file($paths->storage('maintenance.json')))->toBeFalse();
});

it('undoes a restore that stopped while moving the files, and finishes one that had the database', function (bool $database): void {
    [$content, $file] = changedSinceBackup();
    $paths = $content->paths;
    $job = advanceRestore($paths, $content->session, startRestore($paths, $content->session, $file), until: 'swap');

    // What the request that exchanges them does, up to where it stops.
    $work = new UpdateStore($paths->storage('restore'));
    $files = new RestoredFiles($paths->root, $work);
    $plan = $files->plan(true);
    (new Maintenance($paths->storage('maintenance.json')))->enter(new DateTimeImmutable('-1 hour'), Maintenance::RESTORE);
    $work->writeJson('journal.json', ['job' => $job['id']] + $plan);
    $files->exchange($plan['out'], $database ? $plan['in'] : array_slice($plan['in'], 0, 1));

    if ($database) {
        (new RestoredSqlite((new ConfigFile($paths->config(), $paths->storage()))->read()->database, $paths->root, $files->path('database.sqlite'), []))->replace();
    }

    // Any request settles it before it is answered.
    expect(categoryNames($paths))->toBe($database ? ['Travel'] : ['Food', 'Travel'])
        ->and(file_get_contents($paths->media(RESTORED_PHOTO)))->toBe($database ? 'photo then' : 'photo now')
        ->and(is_file($paths->media(LATER_PHOTO)))->toBe(! $database)
        ->and(glob($paths->schema('models/later*')))->toHaveCount($database ? 0 : 1)
        ->and(is_file($paths->storage('maintenance.json')))->toBeFalse()
        ->and(is_file($paths->storage('restore/journal.json')))->toBeFalse();

    if (! $database) {
        // And the job goes on from there.
        expect(advanceRestore($paths, $content->session, (array) json(operation($paths, $content->session, 'backups.list'), 'job'))['state'])->toBe('done')
            ->and(categoryNames($paths))->toBe(['Travel']);
    }
})->with(['before the database' => [false], 'after it' => [true]]);

it('makes room when a request makes a folder again that has just left', function (): void {
    [$content, $file] = changedSinceBackup();
    $paths = $content->paths;
    $job = advanceRestore($paths, $content->session, startRestore($paths, $content->session, $file), until: 'swap');
    $work = new UpdateStore($paths->storage('restore'));
    $files = new RestoredFiles($paths->root, $work);
    $plan = $files->plan(true);
    (new Maintenance($paths->storage('maintenance.json')))->enter(new DateTimeImmutable(), Maintenance::RESTORE);
    $work->writeJson('journal.json', ['job' => $job['id']] + $plan);
    $files->exchange($plan['out'], []);
    $made = dirname($paths->media(RESTORED_PHOTO)) . '/w400/photo.webp';
    putFile($made, 'a size');

    // Undone by the next request, whatever is in the way.
    expect(categoryNames($paths))->toBe(['Food', 'Travel'])
        ->and(file_get_contents($paths->media(RESTORED_PHOTO)))->toBe('photo now')
        ->and(is_file($made))->toBeFalse()
        ->and(is_file($paths->storage('maintenance.json')))->toBeFalse();
});

it('never takes what an earlier restore left for the installation\'s', function (): void {
    [$content, $file] = changedSinceBackup();
    $paths = $content->paths;
    $job = advanceRestore($paths, $content->session, startRestore($paths, $content->session, $file), until: 'swap');
    putFile($paths->storage('restore/previous/media/' . RESTORED_PHOTO), 'photo of long ago');
    putFile($paths->storage('restore/files/database.sqlite'), 'not a database');

    $stopped = (array) json(operation($paths, $content->session, 'backups.run', ['id' => $job['id']]), 'job');

    expect($stopped['error'])->toBe('swap_failed')
        ->and(file_get_contents($paths->media(RESTORED_PHOTO)))->toBe('photo now')
        ->and(categoryNames($paths))->toBe(['Food', 'Travel']);
});

it('names files put there since it started that it would lose', function (): void {
    [$content, $file] = changedSinceBackup();
    $paths = $content->paths;
    $job = advanceRestore($paths, $content->session, startRestore($paths, $content->session, $file), until: 'swap');
    putFile($paths->schema('models/build.sh'), 'echo 1');

    $stopped = (array) json(operation($paths, $content->session, 'backups.run', ['id' => $job['id']]), 'job');

    expect([$stopped['error'], reported($stopped, 'files')])->toBe(['unheld_files', ['schema/models/build.sh']])
        ->and(categoryNames($paths))->toBe(['Food', 'Travel']);

    unlink($paths->schema('models/build.sh'));

    expect(advanceRestore($paths, $content->session, ['error' => null] + $stopped)['state'])->toBe('done');
});

it('changes nothing when the files cannot be exchanged', function (): void {
    [$content, $file] = changedSinceBackup();
    $paths = $content->paths;
    $job = advanceRestore($paths, $content->session, startRestore($paths, $content->session, $file), until: 'swap');
    chmod($paths->media(), 0o555);

    try {
        $stopped = (array) json(operation($paths, $content->session, 'backups.run', ['id' => $job['id']]), 'job');
    } finally {
        chmod($paths->media(), 0o755);
    }

    expect($stopped['error'])->toBe('write_failed')
        ->and($stopped['state'])->toBe('converting')
        ->and(categoryNames($paths))->toBe(['Food', 'Travel'])
        ->and(file_get_contents($paths->media(RESTORED_PHOTO)))->toBe('photo now')
        ->and(glob($paths->schema('models/later*')))->toHaveCount(1)
        ->and(operation($paths, $content->session, 'project.settings.get')->getStatusCode())->toBe(200);

    expect(advanceRestore($paths, $content->session, ['error' => null] + $stopped)['state'])->toBe('done');
});

it('changes nothing with a damaged backup, and marks it', function (): void {
    [$content, $file] = changedSinceBackup();
    $paths = $content->paths;
    $path = $paths->storage('backups/' . $file);
    $bytes = (string) file_get_contents($path);
    file_put_contents($path, str_replace('photo then', 'photo gone', $bytes));
    $job = advanceRestore($paths, $content->session, startRestore($paths, $content->session, $file));

    expect($job['state'])->toBe('failed')
        ->and($job['error'])->toBe('damaged')
        ->and(reported($job, 'problems'))->toBe([['path' => 'media/' . RESTORED_PHOTO, 'problem' => 'checksum']])
        ->and(json(operation($paths, $content->session, 'backups.list'), 'backups.0.verification.valid'))->toBeFalse()
        ->and(categoryNames($paths))->toBe(['Food', 'Travel'])
        ->and(glob($paths->storage('restore/*')))->toBe([]);
});

it('takes a backup uploaded from a computer, and keeps it whatever its age', function (): void {
    [$content, $file] = changedSinceBackup();
    $paths = $content->paths;
    $session = $content->session;
    $copy = sys_get_temp_dir() . '/croon-upload-' . bin2hex(random_bytes(6)) . '.zip';
    forgeBackup($paths->storage('backups/' . $file), $copy, static fn(array $manifest): array => ['createdAt' => '2026-01-02T03:04:05Z', 'installationId' => 'another'] + $manifest);
    operation($paths, $session, 'backups.delete', ['file' => $file]);
    operation($paths, $session, 'project.settings.update', ['keepBackups' => 1]);

    $uploaded = uploadBackup($paths, $session, $copy);
    $name = jsonText($uploaded, 'backup.file');

    expect(json($uploaded, 'backup'))->toMatchArray(['createdAt' => '2026-01-02T03:04:05Z', 'otherInstallation' => true, 'content' => ['models' => 3, 'records' => 1], 'verification' => null])
        ->and($name)->toStartWith('backup-20260102-030405-')
        ->and(glob($paths->storage('uploads-tmp/*')))->toBe([]);

    // The backup made before restoring it does not take its place, though only one is kept.
    $job = advanceRestore($paths, $session, startRestore($paths, $session, $name));

    expect($job['state'])->toBe('done')
        ->and(categoryNames($paths))->toBe(['Travel'])
        ->and(is_file($paths->storage('backups/' . $name)))->toBeTrue()
        ->and(is_file($paths->storage('backups/' . reportedFile($job, 'safety'))))->toBeTrue();
    unlink($copy);
});

it('refuses what cannot be restored here', function (): void {
    [$content, $file] = changedSinceBackup();
    $paths = $content->paths;
    $store = new BackupStore($paths->storage('backups'));
    $source = $store->path($file);
    $forged = static function (callable $manifest, ?string $add = null) use ($paths, $content, $source): mixed {
        $copy = sys_get_temp_dir() . '/croon-forged-' . bin2hex(random_bytes(6)) . '.zip';
        forgeBackup($source, $copy, $manifest, $add === null ? [] : [$add => '<?php']);
        $name = jsonText(uploadBackup($paths, $content->session, $copy), 'backup.file');
        unlink($copy);

        return json(operation($paths, $content->session, 'backups.restore', ['file' => $name]), 'reason');
    };
    $same = static fn(array $manifest): array => $manifest;

    expect($forged(static fn(array $manifest): array => ['version' => '99.0.0'] + $manifest))->toBe('backup_newer')
        ->and($forged(static fn(array $manifest): array => ['database' => ['driver' => 'mysql', 'prefix' => 'croon_', 'file' => 'database.sql']] + $manifest))->toBe('other_database')
        ->and($forged(static fn(array $manifest): array => ['database' => ['driver' => 'sqlite', 'prefix' => 'cms_', 'file' => 'database.sqlite']] + $manifest))->toBe('other_prefix')
        ->and($forged($same, 'config.php'))->toBe('backup_invalid')
        ->and($forged($same, 'media/../index.php'))->toBe('backup_invalid')
        ->and($forged($same, 'media/.htaccess'))->toBe('backup_invalid')
        ->and($forged($same, 'media/019a8b7c-0000-7000-8000-00000000000a/r1/shell.PHP'))->toBe('backup_invalid');

    // An archive of something else, or a backup zipped again by hand.
    $other = sys_get_temp_dir() . '/croon-other-' . bin2hex(random_bytes(6)) . '.zip';
    $zip = new ZipArchive();
    $zip->open($other, ZipArchive::CREATE);
    $zip->addFromString('manifest.json', str_repeat('{"format":1}', 50));
    $zip->close();

    expect(json(uploadBackup($paths, $content->session, $other), 'reason'))->toBe('backup_invalid')
        ->and(glob($paths->storage('uploads-tmp/*')))->toBe([]);
    unlink($other);
});

it('lets only admins signed in restore and upload backups', function (): void {
    [$content, $file] = changedSinceBackup();
    $paths = $content->paths;
    createUser($paths, Role::Developer, 'dev@example.com');
    $developer = signIn($paths, 'dev@example.com');
    $token = jsonText(operation($paths, $content->session, 'tokens.create', ['name' => 'Agent', 'role' => 'admin', 'readOnly' => false]), 'secret');
    $start = ['name' => 'backup.zip', 'size' => 10, 'purpose' => 'backup'];

    expect(operation($paths, $developer, 'backups.restore', ['file' => $file])->getStatusCode())->toBe(403)
        ->and(MediaFiles::send($paths, $developer, 'POST', '/api/admin/uploads', json: $start)->getStatusCode())->toBe(403)
        ->and(json(operation($paths, $token, 'backups.restore', ['file' => $file]), 'reason'))->toBe('users_only');

    // Nor does an agent go on with the restore a person started.
    $job = startRestore($paths, $content->session, $file);

    expect(json(operation($paths, $token, 'backups.run', ['id' => $job['id']]), 'reason'))->toBe('users_only')
        ->and(json(operation($paths, $content->session, 'backups.delete', ['file' => $file]), 'reason'))->toBe('restoring')
        ->and(json(operation($paths, $content->session, 'backups.restore', ['file' => $file]), 'reason'))->toBe('backup_running');
});

it('brings a backup from an older version up to this one', function (): void {
    [$content, $file] = changedSinceBackup();
    $paths = $content->paths;
    $archive = $paths->storage('backups/' . $file);
    $database = tempnam(sys_get_temp_dir(), 'croon-old');
    $zip = new ZipArchive();
    $zip->open($archive);
    file_put_contents($database, (string) $zip->getFromName('database.sqlite'));
    $zip->close();

    // As a version without the schema history left it.
    $old = new PDO('sqlite:' . $database);
    $old->exec('DROP TABLE croon_schema_applications');
    $old->exec("DELETE FROM croon_migrations WHERE id LIKE '%schema_applications%'");
    unset($old);
    $contents = (string) file_get_contents($database);
    $copy = $database . '.zip';
    forgeBackup($archive, $copy, static function (array $manifest) use ($contents): array {
        $files = array_values(array_filter((array) $manifest['files'], static fn(mixed $file): bool => is_array($file) && $file['path'] !== 'database.sqlite'));

        return ['version' => '0.1.0', 'files' => [...$files, ['path' => 'database.sqlite', 'size' => strlen($contents), 'sha256' => hash('sha256', $contents)]]] + $manifest;
    }, ['database.sqlite' => $contents]);

    $name = jsonText(uploadBackup($paths, $content->session, $copy), 'backup.file');
    $job = advanceRestore($paths, $content->session, startRestore($paths, $content->session, $name));

    expect($job['state'])->toBe('done')
        ->and(operation($paths, signIn($paths), 'schema.history')->getStatusCode())->toBe(200)
        ->and(Application::VERSION)->not->toBe('0.1.0');
    unlink($database);
    unlink($copy);
});

it('refuses a database that could not tell whether it was restored', function (): void {
    $file = (string) tempnam(sys_get_temp_dir(), 'croon-odd');
    (new PDO('sqlite:' . $file))->exec('CREATE TABLE croon_odd (id int)');

    try {
        (new RestoredSqlite(DatabaseConfig::sqlite('unused.sqlite', 'croon_'), sys_get_temp_dir(), $file, []))->prepare(0, new BatchLimits(seconds: 1));
    } finally {
        unlink($file);
    }
})->throws(BackupFailed::class);

it('refuses a database whose tables would do more when made again', function (): void {
    $file = (string) tempnam(sys_get_temp_dir(), 'croon-odd');
    $target = $file . '.php';
    $pdo = new PDO('sqlite:' . $file);
    $pdo->exec("CREATE TABLE croon_odd (id int); PRAGMA writable_schema = ON; UPDATE sqlite_master SET sql = sql || '; ATTACH DATABASE ''{$target}'' AS odd'");
    unset($pdo);

    try {
        (new RestoredSqlite(DatabaseConfig::sqlite('unused.sqlite', 'croon_'), sys_get_temp_dir(), $file, []))->prepare(0, new BatchLimits(seconds: 1));
    } finally {
        unlink($file);
    }
})->throws(BackupFailed::class);

it('restores where the host limits the files PHP opens', function (): void {
    $root = TemporaryInstallation::create()->storage("it's here");
    mkdir($root);

    foreach (['live', 'backup'] as $name) {
        $connection = Connection::open(DatabaseConfig::sqlite("{$name}.sqlite"), $root);
        $connection->execute('CREATE TABLE ' . $connection->table('names') . ' (name TEXT)');
        $connection->execute('INSERT INTO ' . $connection->table('names') . ' (name) VALUES (:name)', ['name' => $name]);
    }

    // `open_basedir` applies from PHP's start, so a process of its own has it, as a shared host sets it.
    $code = 'require $argv[1] . "/vendor/autoload.php"; (new Croon\Backups\Restore\RestoredSqlite(Croon\Config\DatabaseConfig::sqlite("live.sqlite"), $argv[2], $argv[2] . "/backup.sqlite", []))->replace();';
    $croon = dirname(__DIR__, 2);
    $process = proc_open(
        [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'open_basedir=' . $croon . PATH_SEPARATOR . $root, '-r', $code, $croon, $root],
        [2 => ['pipe', 'w']],
        $pipes,
    );
    $error = $process === false ? 'No process.' : (string) stream_get_contents($pipes[2]);
    $status = $process === false ? 1 : proc_close($process);

    expect($error)->toBe('')
        ->and($status)->toBe(0);

    $live = Connection::open(DatabaseConfig::sqlite('live.sqlite'), $root);

    expect($live->fetchValue('SELECT name FROM ' . $live->table('names')))->toBe('backup');
});

it('works where the host disables the functions that change PHP\'s limits', function (): void {
    $code = 'require $argv[1] . "/vendor/autoload.php"; Croon\Support\LongRequest::allow(300); new Croon\Media\ImageLimits(); echo Croon\Schema\CanonicalJson::encode(["a" => 0.1]);';
    $process = proc_open(
        [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'memory_limit=64M', '-d', 'disable_functions=set_time_limit,ignore_user_abort,ini_set', '-r', $code, dirname(__DIR__, 2)],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );

    expect($process === false ? null : [stream_get_contents($pipes[1]), stream_get_contents($pipes[2])])->toBe(['{"a":0.1}', '']);
});
