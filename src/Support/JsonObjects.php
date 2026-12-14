<?php

declare(strict_types=1);

namespace Croon\Support;

use JsonException;
use stdClass;

/**
 * JSON objects that a PHP array cannot tell from a list: an empty one, and
 * one whose keys are all whole numbers (`{"0": "a"}`). Decoded JSON holds
 * such an object as `{"$object": [["0", "a"], …]}`, its keys and values in
 * order, and everything else as plain arrays, so values that must come
 * back exactly as they were sent (a JSON field's) survive being decoded,
 * stored, and compared as arrays. An object that itself has `$object` as
 * its only key is held the same way, so nothing sent is mistaken for one.
 */
final class JsonObjects
{
    private const string KEY = '$object';

    /**
     * Decodes JSON with those objects held.
     *
     * @param  int<1, max>  $depth
     *
     * @throws JsonException
     */
    public static function decode(string $json, int $depth): mixed
    {
        try {
            return self::hold(json_decode($json, false, $depth, JSON_THROW_ON_ERROR));
        } catch (JsonException $exception) {
            // A key no PHP object can have, though an array can.
            if ($exception->getCode() === JSON_ERROR_INVALID_PROPERTY_NAME) {
                return json_decode($json, true, $depth, JSON_THROW_ON_ERROR);
            }

            throw $exception;
        }
    }

    /**
     * A value with its PHP objects as arrays, those an array cannot tell
     * from a list held.
     */
    public static function hold(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::hold(...), $value);
        }

        if (! $value instanceof stdClass) {
            return $value;
        }

        $members = array_map(self::hold(...), (array) $value);

        if (array_filter(array_keys($members), is_string(...)) !== [] && array_keys($members) !== [self::KEY]) {
            return $members;
        }

        return [self::KEY => array_map(
            static fn(int|string $key, mixed $member): array => [(string) $key, $member],
            array_keys($members),
            array_values($members),
        )];
    }

    /**
     * A value ready to encode, with each held object as an object again.
     */
    public static function open(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $members = self::members($value);
        $opened = is_array($members) ? array_map(self::open(...), $members) : $members;

        return $members === $value ? $opened : (object) $opened;
    }

    /**
     * A value as plain decoding to arrays gives it: held objects are
     * arrays, which no longer tell an object from a list.
     */
    public static function plain(mixed $value): mixed
    {
        $members = self::members($value);

        return is_array($members) ? array_map(self::plain(...), $members) : $members;
    }

    /**
     * The members of a held object as an array; any other value as it is.
     */
    public static function members(mixed $value): mixed
    {
        if (! is_array($value) || array_keys($value) !== [self::KEY] || ! is_array($value[self::KEY]) || ! array_is_list($value[self::KEY])) {
            return $value;
        }

        $members = [];

        foreach ($value[self::KEY] as $pair) {
            if (! is_array($pair) || array_keys($pair) !== [0, 1] || ! is_string($pair[0])) {
                return $value;
            }

            $members[$pair[0]] = $pair[1];
        }

        return $members;
    }
}
