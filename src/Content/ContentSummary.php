<?php

declare(strict_types=1);

namespace Croon\Content;

use Croon\Database\Connection;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Schema\Schema;
use Croon\Support\Timestamp;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;

/**
 * An overview of the content of the models someone may read, for the
 * dashboard: how many records each model has by status (or the status of a
 * singleton's record), the latest edited records and who edited them, and
 * how many records were created and published each week. Each part takes
 * a few small queries; records with changes not published are counted by
 * the pending state stored with each record (`Record::pending()`), so the
 * dashboard, the editor, and Pending changes always agree.
 */
final readonly class ContentSummary
{
    /** Records listed as recent activity. */
    public const int RECENT = 8;

    /** Weeks counted, the current one last. */
    public const int WEEKS = 12;

    public function __construct(
        private Connection $connection,
        private RecordRepository $records,
        private ActorNames $actors,
        private RecordPresenter $presenter,
    ) {}

    /**
     * @param  list<Model>  $models  the models to summarize, of `$schema`; blocks and forms are left out
     * @param  bool  $tokenNames  whether API tokens that edited records are named, or only said to be tokens
     * @return array{models: list<array<string, mixed>>, recent: list<array<string, mixed>>, weeks: list<array{start: string, created: int, published: int}>}
     */
    public function summarize(array $models, Schema $schema, DateTimeImmutable $now, bool $tokenNames): array
    {
        $models = array_values(array_filter($models, static fn(Model $model): bool => $model->kind->holdsContent()));
        $byId = array_column($models, null, 'id');

        return [
            'models' => $this->counts($models, $schema),
            'recent' => $this->recent($byId, $schema, $tokenNames),
            'weeks' => $this->weeks(array_keys($byId), $now),
        ];
    }

    /**
     * Records of each model by status, and a singleton's one record.
     *
     * @param  list<Model>  $models
     * @return list<array<string, mixed>>
     */
    private function counts(array $models, Schema $schema): array
    {
        if ($models === []) {
            return [];
        }

        [$in, $parameters] = self::in(array_map(static fn(Model $model): string => $model->id, $models));
        $table = $this->connection->table('records');
        $rows = $this->connection->fetchAll(
            'SELECT model_id, COUNT(*) AS total, SUM(CASE WHEN published IS NULL THEN 1 ELSE 0 END) AS drafts,'
            . " SUM(CASE WHEN published IS NOT NULL AND pending = 1 THEN 1 ELSE 0 END) AS changed FROM {$table} WHERE model_id IN ({$in}) GROUP BY model_id",
            $parameters,
        );
        $totals = array_column($rows, null, 'model_id');
        $summary = [];

        foreach ($models as $model) {
            $total = self::number($totals[$model->id]['total'] ?? 0);
            $drafts = self::number($totals[$model->id]['drafts'] ?? 0);
            $changed = self::number($totals[$model->id]['changed'] ?? 0);
            $record = $model->kind === ModelKind::Singleton && $total > 0 ? ($this->records->latest($model->id, 1, 0)[0] ?? null) : null;
            $summary[] = [
                'id' => $model->id,
                'apiKey' => $model->apiKey,
                'label' => $model->label,
                'kind' => $model->kind->value,
                'records' => [
                    'total' => $total,
                    'draft' => $drafts,
                    'published' => $total - $drafts - $changed,
                    'changed' => $changed,
                ],
                'record' => $record === null ? null : ['id' => $record->id, 'status' => $record->status($schema)->value],
            ];
        }

        return $summary;
    }

    /**
     * The latest edited records, newest first, for editors, without their
     * values (a long record in many languages would make the dashboard
     * weigh megabytes) but with their `title`, and with who last changed
     * them while they still exist: a person by name, or an API token,
     * named only with `$tokenNames`.
     *
     * @param  array<string, Model>  $models  by ID
     * @return list<array<string, mixed>>
     */
    private function recent(array $models, Schema $schema, bool $tokenNames): array
    {
        if ($models === []) {
            return [];
        }

        [$in, $parameters] = self::in(array_keys($models));
        $rows = $this->connection->fetchAll(
            'SELECT id, updated_by FROM ' . $this->connection->table('records')
            . " WHERE model_id IN ({$in}) ORDER BY updated_at DESC, id DESC LIMIT " . self::RECENT,
            $parameters,
        );
        $records = $this->records->findMany(array_values(array_filter(array_column($rows, 'id'), is_string(...))));
        $editors = $this->actors->find(array_values(array_filter(array_column($rows, 'updated_by'), is_string(...))), $tokenNames);
        $recent = [];

        foreach ($rows as $row) {
            $record = is_string($row['id'] ?? null) ? $records[$row['id']] ?? null : null;
            $model = $record === null ? null : ($models[$record->modelId] ?? null);

            if ($record === null || $model === null) {
                continue;
            }

            $by = is_string($row['updated_by'] ?? null) ? $row['updated_by'] : '';
            $recent[] = [
                ...$this->presenter->listed($record, $model, $schema),
                'updatedBy' => $editors[$by] ?? null,
            ];
        }

        return $recent;
    }

    /**
     * Records created and published in each of the last weeks (Monday to
     * Sunday, UTC), oldest first. A record counts as published in the week
     * of its latest publication.
     *
     * @param  list<string>  $modelIds
     * @return list<array{start: string, created: int, published: int}>
     */
    private function weeks(array $modelIds, DateTimeImmutable $now): array
    {
        $today = $now->setTimezone(new DateTimeZone('UTC'))->setTime(0, 0);
        $first = $today->modify('monday this week')->sub(new DateInterval('P' . (self::WEEKS - 1) . 'W'));
        $weeks = [];

        for ($index = 0; $index < self::WEEKS; $index++) {
            $weeks[] = ['start' => $first->add(new DateInterval("P{$index}W"))->format('Y-m-d'), 'created' => 0, 'published' => 0];
        }

        if ($modelIds === []) {
            return $weeks;
        }

        [$in, $parameters] = self::in($modelIds);
        $since = Timestamp::format($first);
        $rows = $this->connection->fetchAll(
            'SELECT created_at, published_at FROM ' . $this->connection->table('records')
            . " WHERE model_id IN ({$in}) AND (created_at >= :created OR published_at >= :published)",
            [...$parameters, 'created' => $since, 'published' => $since],
        );

        foreach ($rows as $row) {
            foreach (['created' => $row['created_at'] ?? null, 'published' => $row['published_at'] ?? null] as $key => $stored) {
                if (! is_string($stored) || $stored < $since) {
                    continue;
                }

                $week = intdiv((int) $first->diff(Timestamp::parse($stored))->days, 7);

                if (isset($weeks[$week])) {
                    $weeks[$week][$key]++;
                }
            }
        }

        return $weeks;
    }

    /**
     * Placeholders and parameters for `IN (…)`.
     *
     * @param  list<string>  $values
     * @return array{0: string, 1: array<string, string>}
     */
    private static function in(array $values): array
    {
        $parameters = [];

        foreach ($values as $index => $value) {
            $parameters["in{$index}"] = $value;
        }

        return [':' . implode(', :', array_keys($parameters)), $parameters];
    }

    private static function number(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
