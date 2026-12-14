<?php

declare(strict_types=1);

use Croon\Auth\Authenticator;
use Croon\Backups\ZipProgress;
use Croon\Backups\ZipWriter;
use Croon\Paths;
use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\MediaFiles;
use Croon\Users\Role;
use Symfony\Component\HttpFoundation\Response;

/**
 * An installation with content, a logo, a developer, an editor, and an
 * admin token.
 *
 * @return array{ContentFixture, array{admin: string, developer: string, editor: string, token: string}}
 */
function backupInstallation(): array
{
    $content = ContentFixture::create();
    $paths = $content->paths;
    $content->record($content->categoryModel, ['name' => 'Travel']);
    $content->record($content->categoryModel, ['name' => 'Food']);
    createUser($paths, Role::Developer, 'dev@example.com');
    createUser($paths, Role::Editor, 'editor@example.com');
    operation($paths, $content->session, 'project.logo.upload', ['data' => base64_encode(MediaFiles::png(96, 32)), 'type' => 'image/png']);
    $token = json(operation($paths, $content->session, 'tokens.create', ['name' => 'Agent', 'role' => 'admin', 'readOnly' => false]), 'secret');

    return [$content, [
        'admin' => $content->session,
        'developer' => signIn($paths, 'dev@example.com'),
        'editor' => signIn($paths, 'editor@example.com'),
        'token' => is_string($token) ? $token : '',
    ]];
}

/**
 * The value at a dot path of decoded JSON, such as `report.backup.counts`,
 * or null when the path does not exist.
 *
 * @param  array<mixed>  $data
 */
function at(array $data, string $path): mixed
{
    $value = $data;

    foreach (explode('.', $path) as $segment) {
        if (! is_array($value) || ! array_key_exists($segment, $value)) {
            return null;
        }

        $value = $value[$segment];
    }

    return $value;
}

/**
 * The job an operation answered with.
 *
 * @return array<mixed>
 */
function backupJob(Response $response): array
{
    $job = json($response, 'job');

    return is_array($job) ? $job : throw new LogicException('No job: ' . $response->getContent());
}

/**
 * Starts a backup and runs it to its end, returning the job and how many
 * batches it took.
 *
 * @return array{array<mixed>, int}
 */
function makeBackup(Paths $paths, string $session, bool $media = false): array
{
    return runBackupJob($paths, $session, backupJob(operation($paths, $session, 'backups.create', ['media' => $media])));
}

/**
 * Runs a backup job while it runs without an error.
 *
 * @param  array<mixed>  $job
 * @return array{array<mixed>, int}
 */
function runBackupJob(Paths $paths, string $session, array $job): array
{
    $batches = 0;

    while (at($job, 'state') === 'converting' && at($job, 'error') === null && $batches < 500) {
        $job = backupJob(operation($paths, $session, 'backups.run', ['id' => at($job, 'id')]));
        $batches++;
    }

    return [$job, $batches];
}

/**
 * Starts verifying `$file` and runs it to its end.
 *
 * @return array<mixed>
 */
function verifyBackup(Paths $paths, string $session, string $file): array
{
    return runBackupJob($paths, $session, backupJob(operation($paths, $session, 'backups.verify', ['file' => $file])))[0];
}

/**
 * @param  array<mixed>  $job
 */
function backupFile(array $job): string
{
    $file = at($job, 'report.file');

    return is_string($file) ? $file : throw new LogicException('The job names no backup.');
}

/**
 * @param  array<mixed>  $job
 */
function jobId(array $job): string
{
    $id = at($job, 'id');

    return is_string($id) ? $id : throw new LogicException('The job has no ID.');
}

/**
 * The entries of a backup, read with PHP's own `ZipArchive`, an
 * independent check of what `ZipWriter` writes.
 *
 * @return array<string, string>
 */
function backupEntries(Paths $paths, string $file): array
{
    $zip = new ZipArchive();
    expect($zip->open($paths->storage('backups/' . $file), ZipArchive::CHECKCONS))->toBeTrue();
    $entries = [];

    for ($index = 0; $index < $zip->numFiles; $index++) {
        $name = (string) $zip->getNameIndex($index);
        $entries[$name] = (string) $zip->getFromIndex($index);
    }

    $zip->close();

    return $entries;
}

/**
 * @param  array<string, string>  $cookies
 * @param  array<string, string>  $server
 */
function backupDownload(Paths $paths, string $file, array $cookies = [], array $server = []): Response
{
    return request('GET', '/api/admin/backups/' . $file, $paths->root, server: $server, cookies: $cookies);
}

it('backs up a consistent copy of the database, the schema, and the logo, without private rows', function (): void {
    [$content, $as] = backupInstallation();
    $paths = $content->paths;
    mkdir($paths->media('019a8b7c-0000-7000-8000-00000000000a/r1'), recursive: true);
    file_put_contents($paths->media('019a8b7c-0000-7000-8000-00000000000a/r1/photo.jpg'), 'jpeg bytes');
    // Ways into an account, and a check's working values, all present in the live database.
    request('POST', '/api/auth/login', $paths->root, json: '{"email":"ada@example.com","password":"wrong"}');
    operation($paths, $as['admin'], 'users.invite', ['email' => 'grace@example.com', 'name' => 'Grace', 'role' => 'editor']);
    $live = new PDO('sqlite:' . $paths->storage('database.sqlite'));
    $live->exec("INSERT INTO croon_job_values (job_id, value_hash, record_id) VALUES ('job', 'hash', 'record')");
    // A check between two batches, whose values the copy leaves out, and one that ended.
    $insertJob = static fn(string $id, string $state): int|false => $live->exec(
        'INSERT INTO croon_jobs (id, kind, subject, active_subject, state, revision, stale, input, checkpoint, processed, total, report, data, created_by, created_at, updated_at)'
        . " VALUES ('{$id}', 'fields.convert', 'model-{$id}', 'model-{$id}', '{$state}', 2, 0, '{}', 'record', 100, 201, '{}', '{}', 'ada', '2026-01-01T00:00:00Z', '2026-01-01T00:00:00Z')",
    );
    $insertJob('checking-job', 'checking');
    $insertJob('checked-job', 'checked');
    $live->exec("INSERT OR REPLACE INTO croon_sync_state (name, value) VALUES ('epoch', 42)");

    foreach (['sessions', 'login_attempts', 'user_links', 'job_values'] as $table) {
        expect(($live->query("SELECT COUNT(*) FROM croon_{$table}") ?: throw new LogicException($table))->fetchColumn())->toBeGreaterThan(0);
    }

    unset($live);

    [$job] = makeBackup($paths, $as['admin']);
    $entries = backupEntries($paths, backupFile($job));
    $names = array_keys($entries);

    expect(at($job, 'state'))->toBe('done')
        ->and(at($job, 'report.backup'))->toMatchArray(['driver' => 'sqlite', 'media' => false, 'counts' => ['schema' => 4, 'project' => 1, 'private' => 0, 'media' => 0], 'reason' => ['kind' => 'manual']])
        ->and($names[0])->toBe('database.sqlite')
        ->and(end($names))->toBe('manifest.json')
        ->and(preg_grep('#^schema/models/[a-z]+\.json$#', $names))->toHaveCount(3)
        ->and(preg_grep('#^storage/project/#', $names))->toHaveCount(1)
        ->and(preg_grep('#^media/#', $names))->toBe([])
        ->and(preg_grep('#config\.php|sessions|uploads-tmp#', $names))->toBe([]);

    // The manifest lists every other entry with its checksum.
    $manifest = json_decode($entries['manifest.json'], true, flags: JSON_THROW_ON_ERROR);
    $listed = is_array($manifest) ? at($manifest, 'files') : null;
    expect($manifest)->toMatchArray(['format' => 1, 'installationId' => '019a8b7c-0000-7000-8000-000000000000', 'database' => ['driver' => 'sqlite', 'prefix' => 'croon_', 'file' => 'database.sqlite'], 'reason' => ['kind' => 'manual']])
        ->and($listed)->toHaveCount(count($entries) - 1);

    foreach (is_array($listed) ? $listed : [] as $file) {
        $path = is_array($file) ? at($file, 'path') : null;
        $bytes = is_string($path) ? $entries[$path] ?? '' : '';
        expect($file)->toBe(['path' => $path, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)]);
    }

    // The copy opens, holds the content and people, and no way into an account.
    $copy = tempnam(sys_get_temp_dir(), 'croon-copy');
    file_put_contents($copy, $entries['database.sqlite']);
    $database = new PDO('sqlite:' . $copy);
    $value = static fn(string $sql): mixed => ($database->query($sql) ?: throw new LogicException($sql))->fetchColumn();
    $count = static fn(string $table): mixed => $value("SELECT COUNT(*) FROM croon_{$table}");

    expect($value('PRAGMA integrity_check'))->toBe('ok')
        ->and($count('records'))->toBe(2)
        ->and($count('users'))->toBe(4)
        ->and($count('api_tokens'))->toBe(1)
        ->and($count('sessions'))->toBe(0)
        ->and($count('login_attempts'))->toBe(0)
        ->and($count('user_links'))->toBe(0)
        ->and($count('job_values'))->toBe(0)
        ->and($value('SELECT GROUP_CONCAT(state) FROM croon_jobs'))->toBe('checked')
        // No epoch, so sync cursors from before a restore expire; the log's positions stay.
        ->and($value("SELECT COUNT(*) FROM croon_sync_state WHERE name = 'epoch'"))->toBe(0)
        ->and($value("SELECT COUNT(*) FROM croon_sync_state WHERE name = 'last_change'"))->toBe(1)
        ->and($count('migrations'))->toBeGreaterThan(0);
    unlink($copy);

    // Deleted rows leave no bytes behind: no session's hash, no secret.
    $archive = (string) file_get_contents($paths->storage('backups/' . backupFile($job)));
    expect($archive)->not->toContain(hash('sha256', $as['admin']))
        ->and($archive)->not->toContain(str_repeat('a', 64));
});

it('adds the media library\'s originals in batches, without derived sizes or partial files', function (): void {
    [$content, $as] = backupInstallation();
    $paths = $content->paths;

    for ($index = 0; $index < 450; $index++) {
        $folder = $paths->media(sprintf('019a8b7c-0000-7000-8000-%012x/r1', $index));
        mkdir($folder . '/w640', recursive: true);
        file_put_contents("{$folder}/image-{$index}.jpg", "original {$index}");
        file_put_contents("{$folder}/w640/image-{$index}.webp", "derived {$index}");
    }

    file_put_contents($paths->media('019a8b7c-0000-7000-8000-000000000001/legacy.pdf'), 'stored before revisions');
    file_put_contents($paths->media('019a8b7c-0000-7000-8000-000000000002/r1/upload.jpg.1a2b3c4d.part'), 'half');
    file_put_contents($paths->media('.htaccess'), 'Require all denied');

    $job = backupJob(operation($paths, $as['admin'], 'backups.create', ['media' => true]));
    // One batch copies the database, then a failed batch leaves bytes the next one cuts off.
    $job = backupJob(operation($paths, $as['admin'], 'backups.run', ['id' => jobId($job)]));
    $work = $paths->storage('backups/work/' . jobId($job) . '.zip');
    file_put_contents($work, 'bytes of a batch that never saved', FILE_APPEND);
    [$job, $batches] = runBackupJob($paths, $as['admin'], $job);
    $names = array_keys(backupEntries($paths, backupFile($job)));

    expect(at($job, 'state'))->toBe('done')
        ->and($batches)->toBeGreaterThanOrEqual(2)
        ->and(at($job, 'progress'))->toBe(['processed' => 457, 'total' => 457])
        ->and(at($job, 'report.backup.counts'))->toBe(['schema' => 4, 'project' => 1, 'private' => 0, 'media' => 451])
        ->and(preg_grep('#^media/#', $names))->toHaveCount(451)
        ->and($names)->toContain('media/019a8b7c-0000-7000-8000-000000000001/legacy.pdf', 'media/019a8b7c-0000-7000-8000-0000000001c1/r1/image-449.jpg')
        ->and(preg_grep('#w640|\.part$|\.htaccess#', $names))->toBe([])
        ->and(glob($paths->storage('backups/work/*')))->toBe([]);

    expect(at(verifyBackup($paths, $as['admin'], backupFile($job)), 'report'))->toMatchArray(['valid' => true, 'problemCount' => 0]);
});

it('adds the private files of packages, without work files, partial files, or locks', function (): void {
    [$content, $as] = backupInstallation();
    $paths = $content->paths;
    $id = '019a8b7c-0000-7000-8000-00000000000a';

    foreach (['pro/work', 'acme/kept/work'] as $folder) {
        mkdir($paths->storage('private/' . $folder), recursive: true);
    }

    foreach ([".htaccess", "pro/{$id}", "pro/{$id}.json", 'pro/work/half', 'pro/upload.part', 'pro/run.lock', 'acme/kept/work/report.csv'] as $file) {
        file_put_contents($paths->storage('private/' . $file), $file);
    }

    [$job] = makeBackup($paths, $as['admin']);
    $entries = backupEntries($paths, backupFile($job));

    expect(array_values((array) preg_grep('#^storage/private/#', array_keys($entries))))->toBe(['storage/private/acme/kept/work/report.csv', "storage/private/pro/{$id}", "storage/private/pro/{$id}.json"])
        ->and($entries["storage/private/pro/{$id}"])->toBe("pro/{$id}")
        ->and(at((array) json_decode($entries['manifest.json'], true, flags: JSON_THROW_ON_ERROR), 'contents.private'))->toBe(3)
        ->and(json(operation($paths, $as['admin'], 'backups.list'), 'backups.0.counts.private'))->toBe(3)
        ->and(at(verifyBackup($paths, $as['admin'], backupFile($job)), 'report.valid'))->toBeTrue();
});

it('verifies a backup made before private files were counted, and tells one in a newer format apart', function (): void {
    [$content, $as] = backupInstallation();
    $paths = $content->paths;
    $file = backupFile(makeBackup($paths, $as['admin'])[0]);
    $path = $paths->storage('backups/' . $file);
    $entries = backupEntries($paths, $file);
    $write = static function (callable $change) use ($entries, $path): void {
        $manifest = (array) json_decode($entries['manifest.json'], true, flags: JSON_THROW_ON_ERROR);
        $zip = ZipWriter::open($path . '.new', new ZipProgress());

        foreach (['manifest.json' => (string) json_encode($change($manifest))] + $entries as $name => $bytes) {
            $zip->addString($name, $bytes, time());
        }

        $zip->finish();
        $zip->close();
        rename($path . '.new', $path);
    };
    $summary = (array) json_decode((string) file_get_contents($path . '.json'), true, flags: JSON_THROW_ON_ERROR);
    file_put_contents($path . '.json', json_encode(['counts' => ['schema' => 4, 'project' => 1, 'media' => 0]] + $summary));
    $write(static fn(array $manifest): array => ['contents' => ['media' => false, 'schema' => 4, 'project' => 1]] + $manifest);

    expect(at(verifyBackup($paths, $as['admin'], $file), 'report.valid'))->toBeTrue()
        ->and(json(operation($paths, $as['admin'], 'backups.list'), 'backups.0.counts'))->toBe(['schema' => 4, 'project' => 1, 'private' => 0, 'media' => 0]);

    $write(static fn(array $manifest): array => ['format' => 2] + $manifest);
    $newer = operation($paths, $as['admin'], 'backups.verify', ['file' => $file]);

    expect($newer->getStatusCode())->toBe(409)
        ->and(json($newer, 'reason'))->toBe('backup_newer')
        // It is not marked damaged.
        ->and(json(operation($paths, $as['admin'], 'backups.list'), 'backups.0.verification.valid'))->toBeTrue();

    $write(static fn(array $manifest): array => ['format' => 'two'] + $manifest);
    expect(at(verifyBackup($paths, $as['admin'], $file), 'report.problems'))->toBe([['path' => 'manifest.json', 'problem' => 'unreadable']]);
});

it('says why each backup was made, and lists one made before that was kept without a reason', function (): void {
    [$content, $as] = backupInstallation();
    $paths = $content->paths;
    $file = backupFile(makeBackup($paths, $as['admin'])[0]);
    $listed = json(operation($paths, $as['admin'], 'backups.list'), 'backups.0');

    expect($listed)->toMatchArray(['file' => $file, 'reason' => ['kind' => 'manual']]);

    // A summary written before reasons were kept, or with one this Croon does not know.
    $path = $paths->storage('backups/' . $file . '.json');
    $summary = (array) json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    unset($summary['reason']);
    file_put_contents($path, json_encode($summary));
    $without = json(operation($paths, $as['admin'], 'backups.list'), 'backups.0.reason');
    file_put_contents($path, json_encode(['reason' => ['kind' => 'unheard']] + $summary));
    $unknown = json(operation($paths, $as['admin'], 'backups.list'), 'backups.0');

    expect($without)->toBeNull()
        ->and($unknown)->toMatchArray(['file' => $file, 'reason' => null])
        // Verifying it keeps it as it was, and still verifies.
        ->and(at(verifyBackup($paths, $as['admin'], $file), 'report.valid'))->toBeTrue()
        ->and(json(operation($paths, $as['admin'], 'backups.list'), 'backups.0.reason'))->toBeNull();
});

it('verifies a backup against its manifest and reports what is damaged', function (): void {
    [$content, $as] = backupInstallation();
    $paths = $content->paths;
    [$job] = makeBackup($paths, $as['admin']);
    $file = backupFile($job);
    $path = $paths->storage('backups/' . $file);
    $verify = static fn(): mixed => at(verifyBackup($paths, $as['admin'], $file), 'report');

    expect($verify())->toMatchArray(['valid' => true, 'problems' => [], 'problemCount' => 0])
        ->and(json(operation($paths, $as['admin'], 'backups.list'), 'backups.0.verification.valid'))->toBeTrue();

    // A changed byte in the database copy.
    $bytes = (string) file_get_contents($path);
    $at = strpos($bytes, 'SQLite format 3') + 200;
    $bytes[$at] = chr(ord($bytes[$at]) ^ 0xFF);
    file_put_contents($path, $bytes);

    expect($verify())->toMatchArray(['valid' => false, 'problems' => [['path' => 'database.sqlite', 'problem' => 'checksum']], 'problemCount' => 1])
        ->and(json(operation($paths, $as['admin'], 'backups.list'), 'backups.0.verification.valid'))->toBeFalse();

    // A cut-off archive has no end record.
    file_put_contents($path, substr($bytes, 0, 1000));
    expect($verify())->toMatchArray(['valid' => false, 'problems' => [['path' => '', 'problem' => 'unreadable']]]);
});

it('keeps the number of backups the project chooses, deleting the oldest', function (): void {
    [$content, $as] = backupInstallation();
    $paths = $content->paths;

    expect(json(operation($paths, $as['admin'], 'project.settings.update', ['keepBackups' => 2]), 'settings.keepBackups'))->toBe(2)
        ->and(operation($paths, $as['admin'], 'project.settings.update', ['keepBackups' => 51])->getStatusCode())->toBe(422);

    $files = [];

    foreach (range(1, 3) as $ignored) {
        $files[] = backupFile(makeBackup($paths, $as['admin'])[0]);
    }

    $list = operation($paths, $as['admin'], 'backups.list');
    expect(array_column((array) json($list, 'backups'), 'file'))->toBe([$files[2], $files[1]])
        ->and(json($list, 'keep'))->toBe(2)
        ->and(json($list, 'freeBytes'))->toBeInt()
        ->and(json($list, 'job'))->toBeNull()
        ->and(is_file($paths->storage('backups/' . $files[0])))->toBeFalse();
});

it('runs one backup at a time, and cancels one with its work files', function (): void {
    [$content, $as] = backupInstallation();
    $paths = $content->paths;

    for ($index = 0; $index < 300; $index++) {
        mkdir($paths->media(sprintf('019a8b7c-0000-7000-8000-%012x/r1', $index)), recursive: true);
        file_put_contents($paths->media(sprintf('019a8b7c-0000-7000-8000-%012x/r1/file.txt', $index)), "file {$index}");
    }

    $id = jobId(backupJob(operation($paths, $as['admin'], 'backups.create', ['media' => true])));
    $second = operation($paths, $as['admin'], 'backups.create', ['media' => true]);
    operation($paths, $as['admin'], 'backups.run', ['id' => $id]);

    expect($second->getStatusCode())->toBe(409)
        ->and(json($second, 'reason'))->toBe('backup_running')
        ->and(json(operation($paths, $as['admin'], 'backups.list'), 'job.id'))->toBe($id)
        ->and(glob($paths->storage('backups/work/*')))->not->toBe([]);

    expect(json(operation($paths, $as['admin'], 'backups.cancel', ['id' => $id]), 'job.state'))->toBe('cancelled')
        ->and(glob($paths->storage('backups/work/*')))->toBe([])
        ->and(json(operation($paths, $as['admin'], 'backups.cancel', ['id' => $id]), 'reason'))->toBe('finished')
        ->and(json(operation($paths, $as['admin'], 'backups.list'), 'job'))->toBeNull();
});

it('keeps backup jobs out of the schema jobs operations', function (): void {
    [$content, $as] = backupInstallation();
    $paths = $content->paths;
    $id = jobId(backupJob(operation($paths, $as['admin'], 'backups.create')));

    expect(operation($paths, $as['admin'], 'jobs.get', ['id' => $id])->getStatusCode())->toBe(404)
        ->and(operation($paths, $as['admin'], 'jobs.run', ['id' => $id])->getStatusCode())->toBe(404)
        ->and(json(operation($paths, $as['admin'], 'jobs.list'), 'jobs'))->toBe([]);
});

it('lets only admins make, list, and delete backups', function (): void {
    [$content, $as] = backupInstallation();
    $paths = $content->paths;
    [$job] = makeBackup($paths, $as['token']);
    $file = backupFile($job);

    foreach (['developer', 'editor'] as $role) {
        expect(operation($paths, $as[$role], 'backups.list')->getStatusCode())->toBe(403)
            ->and(operation($paths, $as[$role], 'backups.create')->getStatusCode())->toBe(403)
            ->and(operation($paths, $as[$role], 'backups.delete', ['file' => $file])->getStatusCode())->toBe(403);
    }

    expect(json(operation($paths, $as['admin'], 'backups.delete', ['file' => 'config.php']), 'errors'))->toBe(['file' => 'invalid'])
        ->and(operation($paths, $as['admin'], 'backups.delete', ['file' => 'backup-20260101-000000-000000.zip'])->getStatusCode())->toBe(404)
        ->and(json(operation($paths, $as['admin'], 'backups.delete', ['file' => $file]), 'deleted'))->toBe($file)
        ->and(json(operation($paths, $as['admin'], 'backups.list'), 'backups'))->toBe([]);
});

it('refuses to delete a backup while it is verified', function (): void {
    [$content, $as] = backupInstallation();
    $paths = $content->paths;
    $file = backupFile(makeBackup($paths, $as['admin'])[0]);
    operation($paths, $as['admin'], 'backups.verify', ['file' => $file]);
    $deleted = operation($paths, $as['admin'], 'backups.delete', ['file' => $file]);

    expect($deleted->getStatusCode())->toBe(409)
        ->and(json($deleted, 'reason'))->toBe('verifying');
});

it('downloads backups for admins signed in to the panel only, and logs it', function (): void {
    [$content, $as] = backupInstallation();
    $paths = $content->paths;
    [$job] = makeBackup($paths, $as['admin']);
    $file = backupFile($job);
    $cookie = static fn(string $session): array => [Authenticator::SESSION_COOKIE => $session];

    $response = backupDownload($paths, $file, $cookie($as['admin']));
    ob_start();
    $response->sendContent();
    $bytes = (string) ob_get_clean();

    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Content-Type'))->toBe('application/zip')
        ->and($response->headers->get('Content-Disposition'))->toBe('attachment; filename=' . $file)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($bytes)->toBe(file_get_contents($paths->storage('backups/' . $file)));

    $token = backupDownload($paths, $file, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $as['token']]);
    expect(json($token, 'reason'))->toBe('sessions_only')
        ->and($token->getStatusCode())->toBe(403)
        ->and(backupDownload($paths, $file)->getStatusCode())->toBe(401)
        ->and(backupDownload($paths, $file, $cookie($as['developer']))->getStatusCode())->toBe(403)
        ->and(backupDownload($paths, $file, $cookie($as['admin']), ['HTTP_ORIGIN' => 'https://elsewhere.example'])->getStatusCode())->toBe(403)
        ->and(backupDownload($paths, 'backup-20260101-000000-000000.zip', $cookie($as['admin']))->getStatusCode())->toBe(404)
        ->and(request('GET', '/api/admin/backups/..%2Fdatabase.sqlite', $paths->root, cookies: $cookie($as['admin']))->getStatusCode())->toBe(404);

    // A resumed download is the same download.
    backupDownload($paths, $file, $cookie($as['admin']), ['HTTP_RANGE' => 'bytes=100-']);
    operation($paths, $as['admin'], 'backups.delete', ['file' => $file]);
    $logged = array_filter(array_column((array) json(operation($paths, $as['admin'], 'operations.list'), 'entries'), 'operation'), is_string(...));

    expect(array_count_values($logged))->toMatchArray(['backups.create' => 1, 'backups.run' => 1, 'backups.download' => 1, 'backups.delete' => 1]);
});

it('keeps a batch that cannot go on as the job\'s error, logged, instead of failing every run', function (): void {
    [$content, $as] = backupInstallation();
    $paths = $content->paths;

    for ($index = 0; $index < 300; $index++) {
        mkdir($paths->media(sprintf('019a8b7c-0000-7000-8000-%012x/r1', $index)), recursive: true);
        file_put_contents($paths->media(sprintf('019a8b7c-0000-7000-8000-%012x/r1/file.txt', $index)), "file {$index}");
    }

    $job = backupJob(operation($paths, $as['admin'], 'backups.create', ['media' => true]));
    $job = backupJob(operation($paths, $as['admin'], 'backups.run', ['id' => jobId($job)]));
    unlink($paths->storage('backups/work/' . jobId($job) . '.files'));
    $failed = backupJob(operation($paths, $as['admin'], 'backups.run', ['id' => jobId($job)]));

    expect(at($failed, 'state'))->toBe('converting')
        ->and(at($failed, 'error'))->toBe('unexpected')
        ->and(at($failed, 'progress'))->toBe(at($job, 'progress'));

    // A work file shorter than the work saved is refused, never padded.
    file_put_contents($paths->storage('backups/work/' . jobId($job) . '.zip'), 'short');
    expect(at(backupJob(operation($paths, $as['admin'], 'backups.run', ['id' => jobId($job)])), 'error'))->toBe('write_failed');
});

/**
 * Whether the temporary folder's file system stores a Latin-1 file name.
 */
function acceptsNamesThatAreNotUtf8(): bool
{
    $path = sys_get_temp_dir() . '/croon-name-' . bin2hex(random_bytes(4)) . "-caf\xE9";
    set_error_handler(static fn(): bool => true);
    $created = file_put_contents($path, '') !== false;
    restore_error_handler();

    if ($created) {
        unlink($path);
    }

    return $created;
}

it('leaves out files whose names are not UTF-8, and says so in the manifest', function (): void {
    [$content, $as] = backupInstallation();
    $paths = $content->paths;
    mkdir($paths->media('019a8b7c-0000-7000-8000-00000000000b/r1'), recursive: true);

    file_put_contents($paths->media("019a8b7c-0000-7000-8000-00000000000b/r1/caf\xE9.jpg"), 'latin-1 name');

    [$job] = makeBackup($paths, $as['admin'], media: true);
    $manifest = json_decode(backupEntries($paths, backupFile($job))['manifest.json'], true, flags: JSON_THROW_ON_ERROR);

    expect(is_array($manifest) ? at($manifest, 'skipped') : null)->toBe([['path' => 'media/019a8b7c-0000-7000-8000-00000000000b/r1/caf%E9.jpg', 'reason' => 'name_encoding']])
        ->and(at($job, 'report.skipped'))->toBe(1);
})->skip(! acceptsNamesThatAreNotUtf8(), 'This file system refuses names that are not UTF-8 (APFS does).');
