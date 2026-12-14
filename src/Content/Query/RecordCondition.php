<?php

declare(strict_types=1);

namespace Croon\Content\Query;

use Croon\Content\RecordStatus;
use Croon\Database\Connection;
use Croon\Support\Timestamp;
use DateTimeImmutable;
use DateTimeZone;

/**
 * A filter on a record's own state rather than its values, which only the
 * panel's record list offers (`records.list` with `filter`): its status
 * (`filter.status`: `draft`, `published`, or `changed`, or `in` several),
 * when it was created or last changed (`filter.createdAt`,
 * `filter.updatedAt`: `gt`, `gte`, `lt`, `lte`, or `between`, as ISO 8601
 * instants in UTC, `2026-01-31T23:00:00Z`, as `meta` gives them), or
 * whether it is sample content (`filter.sample`: `true` or `false`). All
 * are read from the record's row, so they add no join; a status is not
 * published, or published with or without changes since (the stored
 * `pending`).
 */
final readonly class RecordCondition implements Filter
{
    /** The filter names of the record dates, and their columns. */
    public const array DATES = ['createdAt' => 'created_at', 'updatedAt' => 'updated_at'];

    public const string STATUS = 'status';

    public const string SAMPLE = 'sample';

    private const string INSTANT = 'Y-m-d\TH:i:s\Z';

    /**
     * @param  list<RecordStatus>  $statuses  any of these, for a status
     * @param  list<int|string>  $bounds  stored values the column is compared with: one, two for `between`
     */
    private function __construct(
        private array $statuses,
        private ?string $column,
        private ?Operator $operator,
        private array $bounds,
    ) {}

    /**
     * The condition a `filter` entry named `$name` asks for, in the same
     * forms as field filters (`published`, `{"in": "draft,changed"}`,
     * `{"gte": "2026-01-01T00:00:00Z"}`); null when `$name` is not a
     * record property this filter knows, or the entry is invalid.
     */
    public static function parse(string $name, mixed $filter): ?self
    {
        if (is_string($filter)) {
            $filter = ['eq' => $filter];
        }

        if (! is_array($filter) || count($filter) !== 1 || ! is_string(reset($filter))) {
            return null;
        }

        $operator = Operator::tryFrom((string) array_key_first($filter));
        $items = explode(',', (string) reset($filter));

        if ($name === self::STATUS) {
            return $operator === Operator::In || ($operator === Operator::Equal && count($items) === 1) ? self::statuses($items) : null;
        }

        if ($name === self::SAMPLE) {
            return $operator === Operator::Equal && in_array($items, [['true'], ['false']], true)
                ? new self([], 'sample', $operator, [$items[0] === 'true' ? 1 : 0])
                : null;
        }

        $comparisons = [Operator::GreaterThan, Operator::GreaterOrEqual, Operator::LessThan, Operator::LessOrEqual, Operator::Between];

        if (! isset(self::DATES[$name]) || ! in_array($operator, $comparisons, true) || count($items) !== $operator->arity()) {
            return null;
        }

        $bounds = [];

        foreach ($items as $item) {
            $date = DateTimeImmutable::createFromFormat('!' . self::INSTANT, $item, new DateTimeZone('UTC'));

            if ($date === false || $date->format(self::INSTANT) !== $item) {
                return null;
            }

            $bounds[] = Timestamp::format($date);
        }

        return new self([], self::DATES[$name], $operator, $bounds);
    }

    /**
     * Any of these statuses, or null when one is no status.
     *
     * @param  list<string>  $names
     */
    private static function statuses(array $names): ?self
    {
        $statuses = [];

        foreach ($names as $name) {
            $status = RecordStatus::tryFrom($name);

            if ($status === null) {
                return null;
            }

            $statuses[] = $status;
        }

        return new self($statuses, null, null, []);
    }

    public function where(Connection $connection, string $alias, string $key, array &$parameters): string
    {
        if ($this->column === null || $this->operator === null) {
            $any = array_map(fn(RecordStatus $status): string => $this->status($alias, $status), $this->statuses);

            return '(' . implode(' OR ', $any) . ')';
        }

        $parameters["{$key}from"] = $this->bounds[0] ?? null;

        if ($this->operator === Operator::Between) {
            $parameters["{$key}to"] = $this->bounds[1] ?? null;

            return "({$alias}.{$this->column} >= :{$key}from AND {$alias}.{$this->column} <= :{$key}to)";
        }

        return "{$alias}.{$this->column} {$this->operator->sql()} :{$key}from";
    }

    private function status(string $alias, RecordStatus $status): string
    {
        return match ($status) {
            RecordStatus::Draft => "{$alias}.published IS NULL",
            RecordStatus::Published => "({$alias}.published IS NOT NULL AND {$alias}.pending = 0)",
            RecordStatus::Changed => "({$alias}.published IS NOT NULL AND {$alias}.pending = 1)",
        };
    }
}
