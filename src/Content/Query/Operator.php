<?php

declare(strict_types=1);

namespace Croon\Content\Query;

/**
 * Filter operators of the Content API: `filter[price][gte]=10`. A filter
 * without an operator (`filter[state]=done`) means `eq`.
 */
enum Operator: string
{
    case Equal = 'eq';
    case NotEqual = 'ne';
    case In = 'in';
    case GreaterThan = 'gt';
    case GreaterOrEqual = 'gte';
    case LessThan = 'lt';
    case LessOrEqual = 'lte';
    case Between = 'between';
    case Contains = 'contains';
    case Exists = 'exists';

    /**
     * SQL comparison of the operators that compare with one value.
     */
    public function sql(): string
    {
        return match ($this) {
            self::GreaterThan => '>',
            self::GreaterOrEqual => '>=',
            self::LessThan => '<',
            self::LessOrEqual => '<=',
            default => '=',
        };
    }

    /**
     * How many comma-separated values the operator takes: `in` any number
     * (null), `between` two, `exists` none (it takes `true` or `false`),
     * the others one.
     */
    public function arity(): ?int
    {
        return match ($this) {
            self::In => null,
            self::Between => 2,
            self::Exists => 0,
            default => 1,
        };
    }
}
