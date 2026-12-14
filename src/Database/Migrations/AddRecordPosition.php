<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * Each record's place in its model's manual order (`position`), indexed
 * with its model. Existing records are numbered a step apart in the order
 * they were created, per model: a model at a time, its records read a
 * batch at a time after the last one numbered (by creation, then ID), and
 * each batch written in one statement, on SQLite and MySQL alike. Running
 * it again numbers them the same. A model switched to a manual order later
 * is numbered again in the order its list showed.
 */
final readonly class AddRecordPosition implements Migration
{
    private const int BATCH = 200;

    /** `RecordRepository::POSITION_STEP` when this was released; a migration never changes. */
    private const int STEP = 1024;

    public function id(): string
    {
        return '2026_11_19_000022_add_record_position';
    }

    public function up(Connection $connection): void
    {
        $connection->addColumn('records', 'position', 'BIGINT NOT NULL DEFAULT 0');
        $connection->createIndex('records_position', 'records', ['model_id', 'position']);

        $table = $connection->table('records');
        $models = array_filter(array_column($connection->fetchAll("SELECT DISTINCT model_id FROM {$table}"), 'model_id'), is_string(...));

        foreach ($models as $model) {
            $this->number($connection, $table, $model);
        }
    }

    private function number(Connection $connection, string $table, string $model): void
    {
        $position = 0;
        $last = ['created_at' => '', 'id' => ''];

        do {
            $rows = $connection->fetchAll(
                "SELECT id, created_at FROM {$table} WHERE model_id = :model"
                . ' AND (created_at > :created OR (created_at = :created AND id > :id))'
                . ' ORDER BY created_at, id LIMIT ' . self::BATCH,
                ['model' => $model, 'created' => $last['created_at'], 'id' => $last['id']],
            );
            $parameters = [];
            $cases = [];

            foreach ($rows as $index => $row) {
                $id = is_string($row['id'] ?? null) ? $row['id'] : '';
                $position += self::STEP;
                $parameters["id{$index}"] = $id;
                $parameters["position{$index}"] = $position;
                $cases[] = "WHEN :id{$index} THEN :position{$index}";
                $last = ['created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : '', 'id' => $id];
            }

            if ($cases !== []) {
                $ids = implode(', ', array_map(static fn(int $index): string => ":id{$index}", array_keys($rows)));
                $connection->execute(
                    "UPDATE {$table} SET position = CASE id " . implode(' ', $cases) . " END WHERE id IN ({$ids})",
                    $parameters,
                );
            }
        } while (count($rows) === self::BATCH);
    }
}
