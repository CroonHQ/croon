<?php

declare(strict_types=1);

namespace Croon\Update;

use DateTimeImmutable;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

/**
 * Replaces an installation's code with a staged release, in one request,
 * in maintenance mode, and undoes it if anything fails:
 *
 * 1. Plans the change (`plan()`) and checks that every file it writes or
 *    removes is writable, before touching anything.
 * 2. Writes a journal (`rollback/rollback.json`): the files it will add,
 *    and copies of those it will replace or remove (`rollback/files/`).
 * 3. Writes each new file beside its target and renames it into place, so
 *    no file is ever half written, then removes the installed version's
 *    files that the release no longer ships.
 * 4. Clears PHP's opcode cache and marks the journal `swapped`.
 *
 * On a failure it restores the copies and deletes the added files. A swap
 * that a timeout stopped halfway is undone from its journal by the next
 * update batch (`recover()`), before anything reads the version. The journal and copies stay until the next update, for a
 * manual rollback (https://croon.dev/docs/updates-and-backups › Rollback).
 *
 * `config.php`, `storage/`, `media/`, `schema/`, and the Pro package and
 * extensions (`pro/`, `extensions/`) belong to the installation and are
 * never written or removed, even when a release ships files there, with
 * one exception: the web server rule files listed in `RuleFiles`, which
 * are written when missing or still as Croon shipped them, and otherwise
 * kept and reported (`SwapPlan::$kept`). Only `src/`, `vendor/`, and
 * `assets/panel/` belong to Croon entirely: files there that the release
 * does not ship are removed.
 */
final readonly class CodeSwap
{
    /** @var list<string> top-level paths an update never touches */
    public const array PROTECTED = ['config.php', 'storage', 'media', 'schema', 'pro', 'extensions'];

    /** @var list<string> folders whose files all come from the release */
    public const array MANAGED = ['src', 'vendor', 'assets/panel'];

    private const string JOURNAL = 'rollback/rollback.json';

    public function __construct(
        private string $root,
        private UpdateStore $store,
        private Maintenance $maintenance,
    ) {}

    public static function isProtected(string $path): bool
    {
        return in_array(explode('/', $path, 2)[0], self::PROTECTED, true);
    }

    /**
     * The release's files that an update may write, by path: protected
     * paths left out, except the rule files (`RuleFiles`).
     *
     * @return array<string, array{string, int}>
     */
    public static function writtenFiles(ReleaseManifest $manifest): array
    {
        return array_filter($manifest->files, static fn(string $path): bool => ! self::isProtected($path) || RuleFiles::isRuleFile($path), ARRAY_FILTER_USE_KEY);
    }

    public function plan(ReleaseManifest $manifest): SwapPlan
    {
        $files = self::writtenFiles($manifest);
        [$changed, $added, $removed, $kept] = [[], [], [], []];

        foreach ($files as $path => [$sha256]) {
            $target = $this->root . '/' . $path;

            if (! is_file($target)) {
                if (RuleFiles::isRuleFile($path) && ! is_writable(dirname($target))) {
                    $kept[] = $path;
                } else {
                    $added[] = $path;
                }
            } elseif (hash_equals($sha256, (string) @hash_file('sha256', $target))) {
                continue;
            } elseif (RuleFiles::isRuleFile($path) && (! RuleFiles::isShipped($path, $target) || ! is_writable($target) || ! is_writable(dirname($target)))) {
                // Edited, or made read only (it or its folder) on purpose: the owner's rules stay, and are named.
                $kept[] = $path;
            } else {
                $changed[] = $path;
            }
        }

        foreach (self::MANAGED as $folder) {
            foreach ($this->filesIn($folder) as $path) {
                if (! isset($files[$path])) {
                    $removed[] = $path;
                }
            }
        }

        return new SwapPlan($changed, $added, $removed, $kept);
    }

    /**
     * Whether the installation folder is a Git repository, whose updated
     * files are committed and deployed afterwards.
     */
    public function isRepository(): bool
    {
        return file_exists($this->root . '/.git');
    }

    /**
     * Whether the code is a development copy, which an update must never
     * overwrite: Croon's own source (with the panel's sources, which
     * releases never ship), or code folders linked from elsewhere, where an update
     * would write into another folder. A project's repository that holds
     * Croon's released code is not one: the update changes its files,
     * which are then committed and deployed.
     */
    public function isDevelopmentCopy(): bool
    {
        if (is_dir($this->root . '/panel/src') && is_file($this->root . '/panel/install.html')) {
            return true;
        }

        foreach (['index.php', ...self::MANAGED] as $path) {
            if (is_link($this->root . '/' . $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Replaces the code with the release staged in `$staging` for job
     * `$job`. Running it again for the same job after it finished changes
     * nothing.
     *
     * @throws UpdateFailed `development_checkout`, `not_writable`, or
     *                      `archive_mismatch` (a staged file changed) before
     *                      anything changed; `swap_failed` once undone;
     *                      `rollback_failed` when undoing failed too, with
     *                      maintenance mode kept on and the copies kept
     */
    public function swap(string $job, ReleaseManifest $manifest, string $staging, string $from, DateTimeImmutable $now): SwapPlan
    {
        if ($this->isSwapped($job)) {
            return new SwapPlan([], [], [], []);
        }

        $this->recover($now);

        if ($this->isDevelopmentCopy()) {
            throw new UpdateFailed('development_checkout', 'This installation is a development copy of Croon; update the source it comes from.');
        }

        $plan = $this->plan($manifest);
        $this->checkWritable($plan);
        $this->checkStaged($plan, $manifest, $staging);
        $this->store->delete('rollback');
        $this->maintenance->enter($now, 'update');

        try {
            $this->backUp($job, $plan, $from, $manifest->version);

            foreach ([...$plan->changed, ...$plan->added] as $path) {
                $this->place($staging . '/' . $path, $path);
            }

            foreach ($plan->removed as $path) {
                if (! @unlink($this->root . '/' . $path)) {
                    throw new UpdateFailed('write_failed', sprintf('Could not remove %s.', $path));
                }
            }

            $this->removeEmptyFolders();
            self::clearOpcache();
            $this->writeJournal($job, $plan, $from, $manifest->version, 'swapped');
        } catch (Throwable $exception) {
            if (! $this->restore()) {
                // The site may run mixed code: it stays in maintenance until
                // someone restores the copies by FTP.
                $this->maintenance->enter($now, Maintenance::ROLLBACK_FAILED);

                throw new UpdateFailed('rollback_failed', 'Replacing the code failed and could not be undone: ' . $exception->getMessage(), $exception);
            }

            $this->maintenance->leave();

            throw new UpdateFailed('swap_failed', 'Replacing the code failed: ' . $exception->getMessage(), $exception);
        }

        return $plan;
    }

    /**
     * Undoes a swap that stopped halfway, whichever update it was, and
     * answers whether there was one. Until then the code may be partly the
     * release's, so this comes before anything that reads the version.
     *
     * @throws UpdateFailed `rollback_failed` when it cannot be undone: its
     *                      copies are then the only ones and stay, with
     *                      maintenance mode kept on
     */
    public function recover(DateTimeImmutable $now): bool
    {
        if (! $this->isSwapping()) {
            return false;
        }

        if (! $this->restore()) {
            $this->maintenance->enter($now, Maintenance::ROLLBACK_FAILED);

            throw new UpdateFailed('rollback_failed', 'An interrupted update could not be undone.');
        }

        $this->maintenance->leave();

        return true;
    }

    /**
     * Whether job `$job` replaced the code already.
     */
    public function isSwapped(string $job): bool
    {
        $journal = $this->store->readJson(self::JOURNAL);

        return $journal !== null && ($journal['job'] ?? null) === $job && ($journal['state'] ?? null) === 'swapped';
    }

    /**
     * Whether a swap started and did not finish: its journal says
     * `swapping`.
     */
    public function isSwapping(): bool
    {
        return ($this->store->readJson(self::JOURNAL)['state'] ?? null) === 'swapping';
    }

    /**
     * Checks every staged file the swap writes against the manifest again,
     * just before writing it, so nothing changed in `staging/` since it was
     * extracted reaches the code.
     *
     * @throws UpdateFailed `archive_mismatch`
     */
    private function checkStaged(SwapPlan $plan, ReleaseManifest $manifest, string $staging): void
    {
        foreach ([...$plan->changed, ...$plan->added] as $path) {
            $file = $staging . '/' . $path;
            [$sha256, $bytes] = $manifest->files[$path];

            if (is_link($file) || ! is_file($file) || filesize($file) !== $bytes || ! hash_equals($sha256, (string) hash_file('sha256', $file))) {
                throw new UpdateFailed('archive_mismatch', sprintf('The staged %s does not match its signed manifest.', $path));
            }
        }
    }

    /**
     * Puts back what the journal's swap replaced or removed, and deletes
     * what it added. Returns whether every file was restored.
     */
    public function restore(): bool
    {
        $journal = $this->store->readJson(self::JOURNAL);

        if ($journal === null) {
            return true;
        }

        $restored = true;
        $added = is_array($journal['added'] ?? null) ? $journal['added'] : [];
        $replaced = is_array($journal['replaced'] ?? null) ? $journal['replaced'] : [];

        foreach ($added as $path) {
            if (is_string($path) && ReleaseManifest::isSafePath($path) && is_file($this->root . '/' . $path)) {
                $restored = @unlink($this->root . '/' . $path) && $restored;
            }
        }

        // Every copy is made before any file changes: a file without one
        // was never touched.
        foreach ($replaced as $path) {
            if (is_string($path) && ReleaseManifest::isSafePath($path) && is_file($this->store->path('rollback/files/' . $path))) {
                try {
                    $this->place($this->store->path('rollback/files/' . $path), $path);
                } catch (UpdateFailed) {
                    $restored = false;
                }
            }
        }

        self::clearOpcache();

        if ($restored) {
            $this->store->delete('rollback');
        }

        return $restored;
    }

    /**
     * @throws UpdateFailed `not_writable`
     */
    private function checkWritable(SwapPlan $plan): void
    {
        $blocked = [];

        foreach ([...$plan->changed, ...$plan->removed] as $path) {
            if (! is_writable($this->root . '/' . $path) || ! is_writable(dirname($this->root . '/' . $path))) {
                $blocked[] = $path;
            }
        }

        foreach ($plan->added as $path) {
            $folder = dirname($this->root . '/' . $path);

            while (! is_dir($folder) && $folder !== $this->root) {
                $folder = dirname($folder);
            }

            if (! is_writable($folder)) {
                $blocked[] = $path;
            }
        }

        if ($blocked !== []) {
            throw new UpdateFailed('not_writable', 'The web server cannot write ' . implode(', ', array_slice($blocked, 0, 5)) . (count($blocked) > 5 ? ', …' : '') . '.');
        }
    }

    /**
     * @throws UpdateFailed `write_failed`
     */
    private function backUp(string $job, SwapPlan $plan, string $from, string $to): void
    {
        $this->writeJournal($job, $plan, $from, $to, 'swapping');

        // Each copy is written aside and renamed into place, so a copy that
        // exists is whole: one a timeout cut short never replaces a file.
        foreach ([...$plan->changed, ...$plan->removed] as $path) {
            $copy = $this->store->path('rollback/files/' . $path);
            $partial = $copy . '.' . bin2hex(random_bytes(4)) . '.partial';
            UpdateStore::ensureDirectory(dirname($copy));

            if (! @copy($this->root . '/' . $path, $partial) || ! @rename($partial, $copy)) {
                if (is_file($partial)) {
                    unlink($partial);
                }

                throw new UpdateFailed('write_failed', sprintf('Could not keep a copy of %s.', $path));
            }
        }
    }

    /**
     * @throws UpdateFailed `write_failed`
     */
    private function writeJournal(string $job, SwapPlan $plan, string $from, string $to, string $state): void
    {
        $this->store->writeJson(self::JOURNAL, [
            'job' => $job,
            'state' => $state,
            'from' => $from,
            'to' => $to,
            'added' => $plan->added,
            'replaced' => [...$plan->changed, ...$plan->removed],
        ]);
    }

    /**
     * Copies `$source` beside the installation's `$path` and renames it
     * into place.
     *
     * @throws UpdateFailed `write_failed`
     */
    private function place(string $source, string $path): void
    {
        $target = $this->root . '/' . $path;
        $partial = $target . '.' . bin2hex(random_bytes(4)) . '.update';
        UpdateStore::ensureDirectory(dirname($target));

        if (! is_file($source) || ! is_writable(dirname($target)) || ! @copy($source, $partial) || ! @rename($partial, $target)) {
            if (is_file($partial)) {
                unlink($partial);
            }

            throw new UpdateFailed('write_failed', sprintf('Could not write %s.', $path));
        }
    }

    /**
     * Files under one of the managed folders, by path from the root.
     *
     * @return list<string>
     */
    private function filesIn(string $folder): array
    {
        $directory = $this->root . '/' . $folder;

        if (! is_dir($directory) || is_link($directory)) {
            return [];
        }

        $files = [];
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

        foreach ($entries as $entry) {
            if ($entry instanceof SplFileInfo && ($entry->isFile() || $entry->isLink())) {
                $files[] = substr($entry->getPathname(), strlen($this->root) + 1);
            }
        }

        sort($files);

        return $files;
    }

    private function removeEmptyFolders(): void
    {
        foreach (self::MANAGED as $folder) {
            $directory = $this->root . '/' . $folder;

            if (! is_dir($directory) || is_link($directory)) {
                continue;
            }

            $entries = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );

            foreach ($entries as $entry) {
                if ($entry instanceof SplFileInfo && $entry->isDir() && ! $entry->isLink() && scandir($entry->getPathname()) === ['.', '..']) {
                    rmdir($entry->getPathname());
                }
            }
        }
    }

    private static function clearOpcache(): void
    {
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }
}
