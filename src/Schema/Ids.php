<?php

declare(strict_types=1);

namespace Croon\Schema;

/**
 * Internal identifiers of models (`m_…`), fields (`f_…`), the tabs and
 * groups of a model's layout (`s_…`), and the folders and links of the
 * editorial menu (`n_…`). They never change, unlike API names,
 * so files, relations, and migrations can always tell a rename from a
 * removal.
 */
final class Ids
{
    public const string MODEL_PATTERN = '/^m_[a-z0-9]{12}$/D';

    public const string FIELD_PATTERN = '/^f_[a-z0-9]{12}$/D';

    public const string SECTION_PATTERN = '/^s_[a-z0-9]{12}$/D';

    public const string NAVIGATION_PATTERN = '/^n_[a-z0-9]{12}$/D';

    private const string ALPHABET = 'abcdefghijklmnopqrstuvwxyz0123456789';

    public static function model(): string
    {
        return 'm_' . self::random();
    }

    public static function field(): string
    {
        return 'f_' . self::random();
    }

    public static function section(): string
    {
        return 's_' . self::random();
    }

    public static function navigationItem(): string
    {
        return 'n_' . self::random();
    }

    private static function random(): string
    {
        $id = '';

        for ($i = 0; $i < 12; $i++) {
            $id .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $id;
    }
}
