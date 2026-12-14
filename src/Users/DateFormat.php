<?php

declare(strict_types=1);

namespace Croon\Users;

/**
 * How the panel writes dates for a person: in the regional format of their
 * browser, or in a fixed order of day, month, and year (`16/11/2026`,
 * `11/16/2026`, `2026-11-16`).
 */
enum DateFormat: string
{
    case System = 'system';
    case DayMonthYear = 'dmy';
    case MonthDayYear = 'mdy';
    case YearMonthDay = 'ymd';
}
