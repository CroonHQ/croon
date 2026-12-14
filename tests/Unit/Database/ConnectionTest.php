<?php

declare(strict_types=1);

use Croon\Config\DatabaseConfig;
use Croon\Database\Connection;
use Croon\Tests\Support\TemporaryInstallation;

it('gives repeated placeholders their own names, as MySQL requires', function (): void {
    expect(Connection::expandRepeatedPlaceholders(
        'INSERT INTO t (a, b, c) VALUES (:now, :actor, :now)',
        ['now' => '2026-11-14', 'actor' => 'x'],
    ))->toBe([
        'INSERT INTO t (a, b, c) VALUES (:now, :actor, :now__2)',
        ['now' => '2026-11-14', 'actor' => 'x', 'now__2' => '2026-11-14'],
    ]);
});

it('leaves single placeholders and casts alone', function (): void {
    $sql = "SELECT a::text FROM t WHERE b = :b AND c = 'x:y'";

    expect(Connection::expandRepeatedPlaceholders($sql, ['b' => 1]))->toBe([$sql, ['b' => 1]]);
});

it('runs work deferred until commit after it, and drops it on rollback', function (): void {
    $connection = Connection::open(DatabaseConfig::sqlite(), TemporaryInstallation::create()->root);
    $ran = [];

    $connection->transaction(static function (Connection $connection) use (&$ran): void {
        $connection->afterCommit(static function () use (&$ran): void {
            $ran[] = 'committed';
        });
        expect($ran)->toBe([]);
    });

    try {
        $connection->transaction(static function (Connection $connection) use (&$ran): void {
            $connection->afterCommit(static function () use (&$ran): void {
                $ran[] = 'rolled back';
            });

            throw new RuntimeException('Rolled back.');
        });
    } catch (RuntimeException) {
    }

    $connection->afterCommit(static function () use (&$ran): void {
        $ran[] = 'outside';
    });

    expect($ran)->toBe(['committed', 'outside']);
});

it('joins a transaction that is open, so its writes are kept or undone with the rest', function (): void {
    $connection = Connection::open(DatabaseConfig::sqlite(), TemporaryInstallation::create()->root);
    $connection->execute('CREATE TABLE notes (text VARCHAR(20) NOT NULL)');
    $notes = static fn(): array => array_column($connection->fetchAll('SELECT text FROM notes ORDER BY text'), 'text');
    $ran = [];

    $inner = $connection->transaction(static function (Connection $connection) use (&$ran): string {
        $connection->execute("INSERT INTO notes (text) VALUES ('outer')");

        return $connection->transaction(static function (Connection $connection) use (&$ran): string {
            $connection->execute("INSERT INTO notes (text) VALUES ('inner')");
            $connection->afterCommit(static function () use (&$ran): void {
                $ran[] = 'committed';
            });
            // Still inside the outer one: nothing is committed yet.
            expect($ran)->toBe([]);

            return 'joined';
        });
    });

    try {
        $connection->transaction(static function (Connection $connection): void {
            $connection->execute("INSERT INTO notes (text) VALUES ('undone')");
            $connection->transaction(static fn() => throw new RuntimeException('Inner failure.'));
        });
    } catch (RuntimeException) {
    }

    expect($inner)->toBe('joined')
        ->and($ran)->toBe(['committed'])
        ->and($notes())->toBe(['inner', 'outer']);
});

it('logs deferred work that fails and still runs the rest, since the commit stands', function (): void {
    $logger = new class extends Psr\Log\AbstractLogger {
        /** @var list<string> */
        public array $messages = [];

        public function log(mixed $level, string|Stringable $message, array $context = []): void
        {
            $this->messages[] = (string) $message;
        }
    };
    $callbacks = new Croon\Database\CommitCallbacks($logger);
    $ran = [];
    $callbacks->add(static function (): void {
        throw new RuntimeException('Disk full.');
    });
    $callbacks->add(static function () use (&$ran): void {
        $ran[] = 'second';
    });

    $callbacks->run();

    expect($ran)->toBe(['second'])
        ->and($logger->messages)->toHaveCount(1);
});
