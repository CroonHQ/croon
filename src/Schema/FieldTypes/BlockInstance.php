<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

use Croon\Schema\ApiName;
use Croon\Schema\Ids;
use Croon\Support\Uuid;

/**
 * The shape every block instance has, in a modular content field or in
 * any other field whose type holds blocks (`ContainsBlocks`): `id` (a
 * UUID, made on save when it is left out), `type` (its block model: the
 * ID, or in input also the API name, as sites read it; the content layer
 * resolves it against the field's block models and stores the ID), and
 * `values` (an object; keyed by API name in input and by field ID once
 * stored). The two never meet: an ID always starts with `m_` and an API
 * name never holds `_`.
 */
final class BlockInstance
{
    public const string ID = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/';

    private const array KEYS = ['id', 'type', 'values'];

    /**
     * Whether `$item` has the shape of a block instance. Whether its field
     * accepts its model is the content layer's check, which names its place.
     */
    public static function fits(mixed $item): bool
    {
        if (! is_array($item) || ($item !== [] && array_is_list($item)) || array_diff(array_keys($item), self::KEYS) !== []) {
            return false;
        }

        $id = $item['id'] ?? null;
        $type = $item['type'] ?? null;
        $values = $item['values'] ?? [];

        return is_string($type) && (preg_match(Ids::MODEL_PATTERN, $type) === 1 || ApiName::isValid($type))
            && ($id === null || (is_string($id) && preg_match(self::ID, $id) === 1))
            && is_array($values) && ($values === [] || ! array_is_list($values));
    }

    /**
     * An instance that `fits()`, with its keys in order and an ID.
     *
     * @param  array<mixed>  $item
     * @return array{id: string, type: string, values: array<mixed>}
     */
    public static function normalize(array $item): array
    {
        $id = $item['id'] ?? null;
        $type = $item['type'] ?? null;
        $values = $item['values'] ?? [];

        return [
            'id' => is_string($id) ? $id : Uuid::v7(),
            'type' => is_string($type) ? $type : '',
            'values' => is_array($values) ? $values : [],
        ];
    }

    /**
     * Whether the instances that carry an ID carry distinct ones.
     *
     * @param  list<mixed>  $items
     */
    public static function distinctIds(array $items): bool
    {
        $ids = array_values(array_filter(array_column(array_filter($items, is_array(...)), 'id'), is_string(...)));

        return count($ids) === count(array_unique($ids));
    }

    /**
     * A stored instance read back, or null when it does not have the shape
     * (a stored value is trusted, but read defensively).
     *
     * @return array{id: string, type: string, values: array<mixed>}|null
     */
    public static function read(mixed $item): ?array
    {
        if (! is_array($item) || ! is_string($item['id'] ?? null) || ! is_string($item['type'] ?? null)) {
            return null;
        }

        return ['id' => $item['id'], 'type' => $item['type'], 'values' => is_array($item['values'] ?? null) ? $item['values'] : []];
    }
}
