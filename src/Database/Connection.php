<?php

declare(strict_types=1);

namespace Croon\Database;

use Croon\Config\DatabaseConfig;
use Croon\Config\DatabaseDriver;
use Croon\Support\TextFold;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

/**
 * Thin layer over PDO: one place for connection options, table prefixes,
 * parameter binding, and transactions on SQLite and MySQL.
 */
final readonly class Connection
{
    /** The SQLite function that folds text as `TextFold` does. */
    private const string FOLD_FUNCTION = 'croon_fold';

    /**
     * The collation MySQL compares folded text with: it ignores case and
     * accents, and exists on MySQL 5.7 and later and on MariaDB alike.
     */
    private const string FOLD_COLLATION = 'utf8mb4_unicode_ci';

    /** The collation of every table, and so of the IDs in them. */
    private const string TABLE_COLLATION = 'utf8mb4_unicode_ci';

    private function __construct(
        private PDO $pdo,
        public DatabaseDriver $driver,
        private string $prefix,
        private CommitCallbacks $afterCommit = new CommitCallbacks(),
    ) {}

    /**
     * Opens a connection; a relative SQLite path is resolved from `$root`.
     *
     * @throws PDOException when the database cannot be reached
     */
    public static function open(DatabaseConfig $config, string $root): self
    {
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            // Fail fast on unreachable servers, within shared-hosting time limits.
            PDO::ATTR_TIMEOUT => 5,
        ];

        if ($config->driver === DatabaseDriver::Sqlite) {
            $path = str_starts_with($config->path, '/') ? $config->path : $root . '/' . $config->path;
            $pdo = self::openSqlite('sqlite:' . $path, $options);
            // Rollback journal rather than WAL: WAL is unreliable on the network
            // file systems that many shared hosts use.
            $pdo->exec('PRAGMA foreign_keys = ON');
            $pdo->exec('PRAGMA busy_timeout = 5000');
            // SQLite lowers only ASCII letters: searches compare text folded in PHP.
            $fold = new TextFold();
            self::registerFunction(
                $pdo,
                self::FOLD_FUNCTION,
                static fn(mixed $text): ?string => is_string($text) ? $fold->fold($text) : null,
            );

            return new self($pdo, $config->driver, $config->prefix);
        }

        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $config->host, $config->port, $config->name);

        return new self(new PDO($dsn, $config->user, $config->password, $options), $config->driver, $config->prefix);
    }

    /**
     * Opens SQLite as `Pdo\Sqlite` where PHP has it (8.4 and later), so the
     * driver-specific methods are not the ones PHP 8.5 deprecates on `PDO`.
     *
     * @param  array<int, mixed>  $options
     */
    private static function openSqlite(string $dsn, array $options): PDO
    {
        $connect = [PDO::class, 'connect'];

        if (is_callable($connect)) {
            $pdo = $connect($dsn, null, null, $options);

            if ($pdo instanceof PDO) {
                return $pdo;
            }
        }

        return new PDO($dsn, options: $options);
    }

    /**
     * Registers a deterministic SQL function: `Pdo\Sqlite::createFunction` on
     * PHP 8.4 and later, `PDO::sqliteCreateFunction` before it.
     */
    private static function registerFunction(PDO $pdo, string $name, callable $function): void
    {
        $modern = [$pdo, 'createFunction'];
        // 2048 is SQLite's SQLITE_DETERMINISTIC flag under both constant names.
        $deterministic = 2048;

        if (is_callable($modern)) {
            $modern($name, $function, 1, $deterministic);

            return;
        }

        $pdo->sqliteCreateFunction($name, $function, 1, $deterministic);
    }

    /**
     * Prefixed table name, quoted for the current driver.
     */
    public function table(string $name): string
    {
        $quote = $this->driver === DatabaseDriver::Mysql ? '`' : '"';

        return $quote . $this->prefix . $name . $quote;
    }

    /**
     * Creates an index unless it exists, so migrations can be rerun. Index
     * names carry the table prefix: SQLite names are global to the database.
     * A unique index refuses two rows with the same values, but not with
     * NULL, on both drivers.
     *
     * @param  list<string>  $columns
     */
    public function createIndex(string $name, string $table, array $columns, bool $unique = false): void
    {
        $columnList = implode(', ', $columns);
        $kind = $unique ? 'UNIQUE INDEX' : 'INDEX';

        if ($this->driver === DatabaseDriver::Sqlite) {
            $this->execute("CREATE {$kind} IF NOT EXISTS {$this->table($name)} ON {$this->table($table)} ({$columnList})");

            return;
        }

        $exists = $this->fetchValue(
            'SELECT COUNT(*) FROM information_schema.statistics'
            . ' WHERE table_schema = DATABASE() AND table_name = :table AND index_name = :name',
            ['table' => $this->prefix . $table, 'name' => $this->prefix . $name],
        );

        if ((int) (is_numeric($exists) ? $exists : 0) === 0) {
            $this->execute("CREATE {$kind} {$this->table($name)} ON {$this->table($table)} ({$columnList})");
        }
    }

    /**
     * Adds a column unless the table has it, so migrations can be rerun:
     * MySQL commits schema statements at once, so a failed migration may
     * leave the column behind. `$definition` is the column's type and
     * nullability, such as `VARCHAR(500) NULL`.
     */
    public function addColumn(string $table, string $column, string $definition): void
    {
        $exists = $this->driver === DatabaseDriver::Sqlite
            ? $this->fetchValue('SELECT COUNT(*) FROM pragma_table_info(:table) WHERE name = :column', ['table' => $this->prefix . $table, 'column' => $column])
            : $this->fetchValue(
                'SELECT COUNT(*) FROM information_schema.columns'
                . ' WHERE table_schema = DATABASE() AND table_name = :table AND column_name = :column',
                ['table' => $this->prefix . $table, 'column' => $column],
            );

        if ((int) (is_numeric($exists) ? $exists : 0) === 0) {
            $this->execute("ALTER TABLE {$this->table($table)} ADD COLUMN {$column} {$definition}");
        }
    }

    /**
     * Gives an existing column a larger type, such as a longer `VARCHAR`.
     * Only MySQL needs it: SQLite never enforces the length of text
     * columns. `$definition` is the column's new type and nullability.
     */
    public function widenColumn(string $table, string $column, string $definition): void
    {
        if ($this->driver === DatabaseDriver::Mysql) {
            $this->execute("ALTER TABLE {$this->table($table)} MODIFY {$column} {$definition}");
        }
    }

    /**
     * `$column` as compared with text folded by `TextFold`, such as a
     * search: folded by the same function on SQLite, and compared without
     * case or accents on MySQL.
     */
    public function folded(string $column): string
    {
        return $this->driver === DatabaseDriver::Sqlite
            ? self::FOLD_FUNCTION . "({$column})"
            : "{$column} COLLATE " . self::FOLD_COLLATION;
    }

    /**
     * Collation clause for indexed text, so MySQL compares and sorts it byte
     * by byte as SQLite does, instead of ignoring case and accents.
     */
    public function binaryCollation(): string
    {
        return $this->driver === DatabaseDriver::Mysql ? ' COLLATE utf8mb4_bin' : '';
    }

    /**
     * Indexed text that holds IDs (`$column`), as compared with an ID
     * column to join its table: MySQL looks IDs up in their index only in
     * the collation of that index, and would otherwise read every row.
     */
    public function asId(string $column): string
    {
        return $this->driver === DatabaseDriver::Mysql ? "{$column} COLLATE " . self::TABLE_COLLATION : $column;
    }

    /**
     * Column type for JSON documents of any size: TEXT has no limit on
     * SQLite, but stops at 64 KB on MySQL.
     */
    public function documentType(): string
    {
        return $this->driver === DatabaseDriver::Mysql ? 'LONGTEXT' : 'TEXT';
    }

    /**
     * Options appended to CREATE TABLE so MySQL tables behave the same on
     * every server: transactional engine and full Unicode.
     */
    public function tableOptions(): string
    {
        return $this->driver === DatabaseDriver::Mysql
            ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=' . self::TABLE_COLLATION
            : '';
    }

    /**
     * @param  array<string, scalar|null>  $parameters
     */
    public function execute(string $sql, array $parameters = []): int
    {
        return $this->run($sql, $parameters)->rowCount();
    }

    /**
     * Runs a statement whose values are literals in its text, as a dump
     * has them, without looking for placeholders in it.
     */
    public function executeLiteral(string $sql): void
    {
        $this->pdo->exec($sql);
    }

    /**
     * @param  array<string, scalar|null>  $parameters
     * @return list<array<string, mixed>>
     */
    public function fetchAll(string $sql, array $parameters = []): array
    {
        /** @var list<array<string, mixed>> */
        return $this->run($sql, $parameters)->fetchAll();
    }

    /**
     * @param  array<string, scalar|null>  $parameters
     */
    public function fetchValue(string $sql, array $parameters = []): mixed
    {
        $value = $this->run($sql, $parameters)->fetchColumn();

        return $value === false ? null : $value;
    }

    /**
     * Runs `$callback` once the current transaction commits, or at once
     * outside one; a rollback drops it. For writes outside the database
     * that must follow what it keeps (seeder files).
     *
     * @param  callable(): void  $callback
     */
    public function afterCommit(callable $callback): void
    {
        if ($this->pdo->inTransaction()) {
            $this->afterCommit->add($callback);

            return;
        }

        $callback();
    }

    /**
     * Runs `$callback` in a transaction and returns its result, then what
     * was deferred until it commits (`afterCommit()`). Called while one is
     * open, it joins it: the callback's writes are kept or undone with the
     * rest, so a service that needs its writes to go together works alike
     * inside an operation, which runs in one, and outside. On MySQL,
     * schema statements commit implicitly and cannot be rolled back.
     *
     * @template T
     *
     * @param  callable(self): T  $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        return $this->pdo->inTransaction() ? $callback($this) : $this->inNewTransaction($callback);
    }

    /**
     * @template T
     *
     * @param  callable(self): T  $callback
     * @return T
     */
    private function inNewTransaction(callable $callback): mixed
    {
        $this->pdo->beginTransaction();

        try {
            $result = $callback($this);

            if ($this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            $this->afterCommit->clear();

            throw $exception;
        }

        $this->afterCommit->run();

        return $result;
    }

    /**
     * @param  array<string, scalar|null>  $parameters
     */
    private function run(string $sql, array $parameters): PDOStatement
    {
        [$sql, $parameters] = self::expandRepeatedPlaceholders($sql, $parameters);
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);

        return $statement;
    }

    /**
     * Native MySQL prepared statements refuse a named placeholder used twice
     * (`:now, :now`); SQLite accepts it. Later uses are renamed with their own
     * copy of the value, so queries can repeat placeholders on both drivers.
     * Croon queries pass values only as parameters, never as quoted
     * literals, so text such as `':name'` inside quotes is not expected here.
     *
     * @param  array<string, scalar|null>  $parameters
     * @return array{0: string, 1: array<string, scalar|null>}
     */
    public static function expandRepeatedPlaceholders(string $sql, array $parameters): array
    {
        $seen = [];

        $sql = (string) preg_replace_callback(
            '/(?<![:\w]):([A-Za-z_]\w*)/',
            static function (array $match) use (&$seen, &$parameters): string {
                $name = $match[1];
                $seen[$name] = ($seen[$name] ?? 0) + 1;

                if ($seen[$name] === 1 || ! array_key_exists($name, $parameters)) {
                    return $match[0];
                }

                $alias = "{$name}__{$seen[$name]}";
                $parameters[$alias] = $parameters[$name];

                return ':' . $alias;
            },
            $sql,
        );

        return [$sql, $parameters];
    }
}
