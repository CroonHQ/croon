<?php

declare(strict_types=1);

namespace Croon\Content\Query;

use Croon\Schema\Field;
use Croon\Schema\FieldTypes\ContainsBlocks;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\FieldTypes\ServesRecordLink;
use Croon\Schema\Model;
use Croon\Schema\Schema;
use Croon\Support\Uuid;
use Croon\Validation\ValidationFailed;

/**
 * The query string of a Content API request, checked against the model:
 *
 * - `locale=ca`: language of translated fields (default: the primary one);
 *   hidden languages only with `preview=true`
 * - `fields=title,slug`: values to return (default: all)
 * - `filter[state]=done`, `filter[price][gte]=10`, `filter[tags][in]=a,b`,
 *   `filter[price][between]=10,20`, `filter[title][contains]=news`,
 *   `filter[cover][exists]=false`, `filter[id][in]=…` (see `Condition::parse()`)
 * - `sort=-publishedAt,title`: fields or dates, `-` for descending;
 *   `position` is the order editors gave the records of a model with a
 *   manual order
 * - `limit` (1–100, default 20) and `offset`
 * - `include=author,tags`: relation fields to return as records
 * - `preview=true`: drafts instead of published versions (preview tokens and
 *   preview credentials)
 * - `placeholders=true`: assets with their `placeholder`
 *
 * Any other parameter is refused (`unknown`), and so are the list's own
 * (`filter`, `sort`, `limit`, `offset`) where one record is read; an empty
 * one is `invalid`.
 */
final readonly class ContentQuery
{
    public const int DEFAULT_LIMIT = 20;

    public const int MAXIMUM_LIMIT = 100;

    /** What every request takes. */
    private const array PARAMETERS = ['locale', 'fields', 'include', 'preview', 'placeholders'];

    /** What only a list takes. */
    private const array LIST_PARAMETERS = ['filter', 'sort', 'limit', 'offset'];

    /**
     * @param  list<string>|null  $fields
     * @param  list<Condition>  $conditions
     * @param  list<Sort>  $sorts
     * @param  list<Field>  $include
     * @param  list<string>|null  $ids
     */
    private function __construct(
        public string $locale,
        public ?array $fields,
        public array $conditions,
        public array $sorts,
        public int $limit,
        public int $offset,
        public array $include,
        public bool $preview,
        public ?array $ids,
        public bool $placeholders,
    ) {}

    /**
     * @param  array<mixed>  $query  decoded query string
     * @param  bool  $list  whether it reads a list, rather than one record
     *
     * @throws ValidationFailed keyed by parameter, such as `filter.price`
     */
    public static function parse(array $query, Model $model, Schema $schema, FieldTypes $types, bool $list = true): self
    {
        $errors = self::unknown($query, [...self::PARAMETERS, ...($list ? self::LIST_PARAMETERS : [])]);
        $query = array_diff_key($query, $errors);
        // A field whose type is missing is not served, so a query cannot name it.
        $byApiKey = array_column(array_filter($model->fields, $types->provides(...)), null, 'apiKey');

        // Parameters other than `filter` take one text value; `locale[]=x`,
        // `locale=`, and the like are refused rather than silently ignored.
        foreach (array_diff([...self::PARAMETERS, ...self::LIST_PARAMETERS], ['filter']) as $key) {
            if (array_key_exists($key, $query) && (! is_string($query[$key]) || trim($query[$key], ', ') === '')) {
                $errors[$key] = 'invalid';
            }
        }

        $preview = self::text($query, 'preview') ?? 'false';

        if (! in_array($preview, ['true', 'false'], true)) {
            $errors['preview'] = 'invalid';
        }

        $placeholders = self::text($query, 'placeholders') ?? 'false';

        if (! in_array($placeholders, ['true', 'false'], true)) {
            $errors['placeholders'] = 'invalid';
        }

        // Hidden languages are read only in previews, so sites can try them.
        $locale = self::text($query, 'locale') ?? $schema->primaryLocale();
        $known = $schema->locale($locale);

        if ($known === null || (! $known->isPublic() && $preview !== 'true')) {
            $errors['locale'] = 'invalid';
        }

        $fields = self::list($query, 'fields');

        if ($fields !== null && array_diff($fields, array_keys($byApiKey)) !== []) {
            $errors['fields'] = 'invalid';
        }

        $ids = null;
        $filters = $query['filter'] ?? [];

        if (! is_array($filters)) {
            $errors['filter'] = 'invalid';
            $filters = [];
        }

        if (array_key_exists('id', $filters)) {
            $ids = self::ids($filters['id']);
            unset($filters['id']);

            if ($ids === null) {
                $errors['filter.id'] = 'invalid';
            }
        }

        try {
            $conditions = Condition::parse($filters, $model, $types, $locale);
        } catch (ValidationFailed $exception) {
            $errors += $exception->errors;
            $conditions = [];
        }

        try {
            $sorts = Sort::parse(self::text($query, 'sort'), $model, $types, $locale);
        } catch (ValidationFailed $exception) {
            $errors += $exception->errors;
            $sorts = [];
        }

        $limit = self::integer($query, 'limit', self::DEFAULT_LIMIT, 1, self::MAXIMUM_LIMIT, $errors);
        $offset = self::integer($query, 'offset', 0, 0, PHP_INT_MAX, $errors);

        $include = [];

        foreach (self::list($query, 'include') ?? [] as $name) {
            $field = $byApiKey[$name] ?? null;

            if ($field === null || ! self::canInclude($field, $types)) {
                $errors['include'] = 'invalid';
            } else {
                $include[] = $field;
            }
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return new self($locale, $fields, $conditions, $sorts, $limit, $offset, $include, $preview === 'true', $ids, $placeholders === 'true');
    }

    /**
     * The parameters of a decoded query string that are none of `$known`,
     * each with its error.
     *
     * @param  array<mixed>  $query
     * @param  list<string>  $known
     * @return array<string, string>
     */
    public static function unknown(array $query, array $known): array
    {
        $errors = [];

        foreach (array_diff(array_map(strval(...), array_keys($query)), $known) as $name) {
            $errors[$name] = 'unknown';
        }

        return $errors;
    }

    /**
     * Whether `include` takes a field: one that names models, so relations
     * become records, and fields that hold blocks get the relations inside
     * their blocks; never a link without blocks, which is always served
     * with what a site needs.
     */
    public static function canInclude(Field $field, FieldTypes $types): bool
    {
        $type = $types->find($field->type);

        return $type !== null && (! $type instanceof ServesRecordLink || $type instanceof ContainsBlocks) && $type->referencedModels($field->settings) !== [];
    }

    /**
     * @return list<string>|null
     */
    private static function ids(mixed $filter): ?array
    {
        $raw = is_array($filter) && array_keys($filter) === ['in'] ? $filter['in'] : $filter;

        if (! is_string($raw)) {
            return null;
        }

        $ids = explode(',', $raw);

        foreach ($ids as $id) {
            if (preg_match(Uuid::PATTERN, $id) !== 1) {
                return null;
            }
        }

        return $ids;
    }

    /**
     * @param  array<mixed>  $query
     */
    private static function text(array $query, string $key): ?string
    {
        $value = $query[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * A comma-separated list, or null when the parameter is absent.
     *
     * @param  array<mixed>  $query
     * @return list<string>|null
     */
    private static function list(array $query, string $key): ?array
    {
        $value = self::text($query, $key);

        return $value === null ? null : array_values(array_filter(array_map(trim(...), explode(',', $value)), static fn(string $item): bool => $item !== ''));
    }

    /**
     * @param  array<mixed>  $query
     * @param  array<string, string>  $errors
     */
    private static function integer(array $query, string $key, int $default, int $min, int $max, array &$errors): int
    {
        $value = self::text($query, $key);

        if ($value === null) {
            return $default;
        }

        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);

        if (! is_int($number)) {
            $errors[$key] = 'invalid';

            return $default;
        }

        return $number;
    }
}
