<?php

declare(strict_types=1);

namespace Croon\Backups;

/**
 * Opens a work file of a backup in progress to continue it after its first
 * `$bytes`, the size the last saved batch recorded: anything a failed
 * batch wrote after them is cut off. A file shorter than that has lost
 * what earlier batches wrote, so it is refused rather than padded.
 */
final class WorkFile
{
    /**
     * @return resource
     *
     * @throws BackupFailed `write_failed`
     */
    public static function open(string $path, int $bytes)
    {
        $file = @fopen($path, 'c+b');
        $stat = $file === false ? false : fstat($file);

        if ($file === false || $stat === false) {
            throw new BackupFailed('write_failed', sprintf('Could not open "%s" for writing.', basename($path)));
        }

        if ($stat['size'] < $bytes || ! ftruncate($file, max(0, $bytes)) || fseek($file, 0, SEEK_END) !== 0) {
            fclose($file);

            throw new BackupFailed('write_failed', sprintf('"%s" is shorter than the work saved so far.', basename($path)));
        }

        return $file;
    }
}
