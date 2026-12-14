<?php

declare(strict_types=1);

namespace Croon\Schema;

/**
 * JSON with the same bytes on every server: pretty-printed, unescaped
 * slashes and Unicode, and floats written with the shortest exact form
 * whatever the host's `serialize_precision` setting. A host that disables
 * `ini_set` keeps its own setting, which is that form unless changed.
 */
final class CanonicalJson
{
    public static function encode(mixed $value, bool $pretty = false): string
    {
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | ($pretty ? JSON_PRETTY_PRINT : 0);

        if (! function_exists('ini_set')) {
            return json_encode($value, $flags);
        }

        $precision = ini_get('serialize_precision');
        ini_set('serialize_precision', '-1');

        try {
            return json_encode($value, $flags);
        } finally {
            ini_set('serialize_precision', $precision === false ? '-1' : $precision);
        }
    }
}
