<?php

declare(strict_types=1);

namespace Croon\Support;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Converts between dates and the `Y-m-d H:i:s` UTC text stored in the
 * database, which sorts and compares the same on SQLite and MySQL.
 */
final class Timestamp
{
    private const string FORMAT = 'Y-m-d H:i:s';

    public static function format(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format(self::FORMAT);
    }

    public static function parse(string $value): DateTimeImmutable
    {
        return DateTimeImmutable::createFromFormat(self::FORMAT, $value, new DateTimeZone('UTC'))
            ?: throw new InvalidArgumentException(sprintf('"%s" is not a stored timestamp.', $value));
    }
}
