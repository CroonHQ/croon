<?php

declare(strict_types=1);

namespace Croon\Schema;

/**
 * Public names of models and fields: camelCase, so they read naturally as
 * JSON keys in JavaScript frontends (`heroImage`).
 */
final class ApiName
{
    public const string PATTERN = '/^[a-z][a-zA-Z0-9]{0,62}$/D';

    /** Field names the Content API uses for record metadata. */
    public const array RESERVED_FIELD_NAMES = ['id', 'meta', 'model', 'locale', 'status'];

    /**
     * Names the Content API also gives to a record's dates and place, which
     * operations refuse for new fields and renames. Schema files that
     * already have them stay valid.
     */
    public const array RESERVED_NEW_FIELD_NAMES = ['createdAt', 'updatedAt', 'publishedAt', 'firstPublishedAt', 'position'];

    /**
     * Names of devices on Windows, which no file may have there, as each
     * model's schema file would; refused for new models and renames.
     */
    private const string DEVICE_NAME = '/^(?:con|prn|aux|nul|com[1-9]|lpt[1-9])$/Di';

    public static function isReservedForNewField(string $name): bool
    {
        return in_array($name, self::RESERVED_NEW_FIELD_NAMES, true);
    }

    public static function isReservedForNewModel(string $name): bool
    {
        return preg_match(self::DEVICE_NAME, $name) === 1;
    }

    public static function isValid(string $name): bool
    {
        return preg_match(self::PATTERN, $name) === 1;
    }
}
