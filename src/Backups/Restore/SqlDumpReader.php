<?php

declare(strict_types=1);

namespace Croon\Backups\Restore;

use Croon\Backups\BackupFailed;
use Croon\Backups\SqlDumpWriter;

/**
 * Reads a dump `SqlDumpWriter` wrote, statement by statement, to run it
 * on other table names. A dump may come from someone's computer, and the
 * database may be shared with other applications, so only what the writer
 * writes is accepted: dropping, creating, and filling tables with the
 * backup's prefix, with literal values. Anything else is refused
 * (`database_invalid`) before it runs.
 *
 * The writer escapes the line breaks inside values, so a line that ends
 * with `;` always ends a statement.
 */
final readonly class SqlDumpReader
{
    private const string TABLE = '`([A-Za-z0-9_$-]+)`';

    /** Quoted text and quoted names, which hold data and never SQL. */
    private const string QUOTED = "/'(?:[^'\\\\]++|\\\\.)*+'|`[^`]*+`/s";

    /** What MySQL adds to an encrypted table's definition. */
    private const string ENCRYPTED = "#/\\*!\\d{5,6} ENCRYPTION='[YN]' \\*/#";

    /**
     * What a table's definition has no use for: other statements, other
     * places or engines to keep it in, and whatever could hide them from
     * this check (comments and double quotes).
     */
    private const string FOREIGN = '/[;"#]|--|\/\*|\b(?:SELECT|TABLE|LIKE|UNION|DIRECTORY|CONNECTION|REFERENCES)\b|\bENGINE\s*=\s*(?!InnoDB\b)/i';

    /**
     * @param  string  $prefix  the one the dump's tables have
     * @param  string  $target  the one they are given
     */
    public function __construct(
        private string $file,
        private string $prefix,
        private string $target,
    ) {}

    /**
     * Passes each statement from byte `$position`, ready to run, and the
     * table it is about, as the target names it, to `$run` until it answers
     * false; returns where the next one starts, or null at the end of the
     * dump.
     *
     * @param  callable(string, string): bool  $run
     *
     * @throws BackupFailed `database_invalid`
     */
    public function read(int $position, callable $run): ?int
    {
        $file = @fopen($this->file, 'rb');

        if ($file === false || fseek($file, $position) !== 0) {
            throw new BackupFailed('database_invalid', "Could not read the backup's database.");
        }

        try {
            $statement = '';

            while (($line = fgets($file)) !== false) {
                if ($statement === '' && (trim($line) === '' || str_starts_with($line, '-- '))) {
                    continue;
                }

                $statement .= $line;

                if (! str_ends_with(rtrim($line), ';')) {
                    continue;
                }

                $translated = $this->translate(rtrim($statement));
                $statement = '';

                if ($translated !== null && ! $run(...$translated)) {
                    return (int) ftell($file);
                }
            }

            if ($statement !== '') {
                throw new BackupFailed('database_invalid', "The backup's database ends halfway.");
            }

            return null;
        } finally {
            fclose($file);
        }
    }

    /**
     * The statement on the target's tables, and its table; null for the
     * settings of the dump's connection, which whoever runs it has made
     * already.
     *
     * @return array{string, string}|null
     *
     * @throws BackupFailed `database_invalid`
     */
    private function translate(string $statement): ?array
    {
        if (preg_match('/^SET (?:NAMES utf8mb4|FOREIGN_KEY_CHECKS = [01]|SQL_MODE = \'NO_AUTO_VALUE_ON_ZERO\');$/D', $statement) === 1) {
            return null;
        }

        if (preg_match('/^DROP TABLE IF EXISTS ' . self::TABLE . ';$/D', $statement, $match) === 1) {
            $table = $this->table($match[1]);

            return ['DROP TABLE IF EXISTS ' . SqlDumpWriter::identifier($table), $table];
        }

        $body = substr($statement, 0, -1);

        if (preg_match('/^CREATE TABLE ' . self::TABLE . ' (?=\()/', $body, $match) === 1) {
            $rest = substr($body, strlen($match[0]));

            if (preg_match(self::FOREIGN, self::withoutQuoted((string) preg_replace(self::ENCRYPTED, '', $rest))) === 0) {
                $table = $this->table($match[1]);

                return ['CREATE TABLE ' . SqlDumpWriter::identifier($table) . ' ' . $rest, $table];
            }
        }

        if (preg_match('/^INSERT INTO ' . self::TABLE . ' (\((?:`[^`]+`(?:, )?)+\)) VALUES\n/', $body, $match) === 1) {
            $rest = substr($body, strlen($match[0]));

            if (preg_match('/^(?:NULL|[\s(),0-9.eE+-])*+$/D', self::withoutQuoted($rest)) === 1) {
                $table = $this->table($match[1]);

                // Replaced, not added: a batch that runs again finds its rows there.
                return ['REPLACE INTO ' . SqlDumpWriter::identifier($table) . " {$match[2]} VALUES\n{$rest}", $table];
            }
        }

        throw new BackupFailed('database_invalid', "The backup's database holds a statement Croon does not write.");
    }

    /**
     * @throws BackupFailed `database_invalid` for a table without the dump's prefix
     */
    private function table(string $name): string
    {
        if (! str_starts_with($name, $this->prefix) || $name === $this->prefix) {
            throw new BackupFailed('database_invalid', sprintf('The backup holds "%s", which is not a table of its installation.', $name));
        }

        return $this->target . substr($name, strlen($this->prefix));
    }

    /**
     * @throws BackupFailed `database_invalid`
     */
    private static function withoutQuoted(string $sql): string
    {
        return preg_replace(self::QUOTED, '', $sql) ?? throw new BackupFailed('database_invalid', 'A statement of the backup could not be read.');
    }
}
