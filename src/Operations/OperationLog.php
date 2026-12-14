<?php

declare(strict_types=1);

namespace Croon\Operations;

use Croon\Auth\Actor;
use Croon\Database\Connection;
use Croon\Support\Timestamp;
use Croon\Support\Uuid;
use DateTimeImmutable;

/**
 * Audit trail of changes: who ran which operation, with what input, and how
 * it ended. Secrets in the input are never stored.
 */
final readonly class OperationLog
{
    private const string REDACTED = '[redacted]';

    /** Input keys whose values are never stored, matched case-insensitively. */
    private const string SECRET_KEYS = '/^(password|currentpassword|secret|token|apikey|api_key|headers)$/i';

    /** Stored input is cut to this many bytes, so huge bodies fit every driver. */
    public const int MAXIMUM_INPUT_BYTES = 16_000;

    public function __construct(private Connection $connection) {}

    /**
     * @param  array<mixed>  $input
     */
    public function record(
        string $operation,
        Actor $actor,
        Outcome $outcome,
        array $input,
        int $durationMs,
        DateTimeImmutable $at,
        ?string $error = null,
    ): void {
        $this->connection->execute(
            'INSERT INTO ' . $this->connection->table('operation_log')
            . ' (id, operation, actor_type, actor_id, actor_name, outcome, input, error, duration_ms, created_at)'
            . ' VALUES (:id, :operation, :actor_type, :actor_id, :actor_name, :outcome, :input, :error, :duration_ms, :created_at)',
            [
                'id' => Uuid::v7(),
                'operation' => $operation,
                'actor_type' => $actor->type->value,
                'actor_id' => $actor->id,
                'actor_name' => mb_substr($actor->name, 0, 191),
                'outcome' => $outcome->value,
                'input' => self::serialize($input),
                'error' => $error === null ? null : mb_substr($error, 0, 191),
                'duration_ms' => $durationMs,
                'created_at' => Timestamp::format($at),
            ],
        );
    }

    /**
     * Entries newest first. `$before` is the id of the last entry of the
     * previous page; identifiers are time-ordered, so they work as a cursor.
     *
     * @return list<array<string, mixed>>
     */
    public function latest(int $limit, ?string $before = null): array
    {
        $rows = $this->connection->fetchAll(
            'SELECT id, operation, actor_type, actor_id, actor_name, outcome, input, error, duration_ms, created_at'
            . ' FROM ' . $this->connection->table('operation_log')
            . ($before === null ? '' : ' WHERE id < :before')
            . ' ORDER BY id DESC LIMIT ' . max(1, $limit),
            $before === null ? [] : ['before' => $before],
        );

        return array_map(static fn(array $row): array => [
            'id' => $row['id'],
            'operation' => $row['operation'],
            'actor' => ['type' => $row['actor_type'], 'id' => $row['actor_id'], 'name' => $row['actor_name']],
            'outcome' => $row['outcome'],
            'input' => is_string($row['input']) ? json_decode($row['input'], true) : null,
            'error' => $row['error'],
            'durationMs' => is_numeric($row['duration_ms']) ? (int) $row['duration_ms'] : 0,
            'createdAt' => $row['created_at'],
        ], $rows);
    }

    /**
     * JSON of the redacted input; an object even when empty, and a short
     * marker instead of input too large to store.
     *
     * @param  array<mixed>  $input
     */
    private static function serialize(array $input): string
    {
        $json = json_encode((object) self::redact($input), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return strlen($json) <= self::MAXIMUM_INPUT_BYTES ? $json : '{"truncated":true}';
    }

    /**
     * @param  array<mixed>  $input
     * @return array<mixed>
     */
    public static function redact(array $input): array
    {
        foreach ($input as $key => $value) {
            if (is_string($key) && preg_match(self::SECRET_KEYS, $key) === 1) {
                $input[$key] = self::REDACTED;
            } elseif (is_array($value)) {
                $input[$key] = self::redact($value);
            }
        }

        return $input;
    }
}
