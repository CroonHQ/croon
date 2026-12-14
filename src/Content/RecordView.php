<?php

declare(strict_types=1);

namespace Croon\Content;

use Croon\Schema\Locales;
use Croon\Support\Lists;

/**
 * Which part of a record a reader asks for, so an agent reads what it needs
 * instead of every language of both versions of a long record, which can
 * run to hundreds of kilobytes: `versions` (`draft`, `published`, or
 * `both`, the default), `fields` (API names; an empty list for no values
 * and no versions),
 * and `locales` (the languages of translated values; others are left
 * out). A record read with `fields` also carries its `title`, so a list
 * read without values still tells its records apart. Read from the input
 * of `records.get` and `records.list`.
 */
final readonly class RecordView
{
    public const string DRAFT = 'draft';

    public const string PUBLISHED = 'published';

    public const string BOTH = 'both';

    /**
     * @param  list<string>|null  $fields  API names, or null for every field
     * @param  list<string>|null  $locales  language codes, or null for every language
     */
    public function __construct(
        public string $versions = self::BOTH,
        public ?array $fields = null,
        public ?array $locales = null,
    ) {}

    /**
     * The view the input asks for, with what is wrong with it added to
     * `$errors` (`versions`, `fields`, `locales`: `invalid`).
     *
     * @param  array<mixed>  $input
     * @param  array<string, string>  $errors
     */
    public static function fromInput(array $input, array &$errors): self
    {
        $versions = $input['versions'] ?? self::BOTH;
        $fields = $input['fields'] ?? null;
        $locales = $input['locales'] ?? null;

        if (! is_string($versions) || ! in_array($versions, [self::DRAFT, self::PUBLISHED, self::BOTH], true)) {
            $errors['versions'] = 'invalid';
            $versions = self::BOTH;
        }

        if ($fields !== null) {
            $fields = Lists::uniqueStrings($fields);

            if ($fields === null) {
                $errors['fields'] = 'invalid';
            }
        }

        if ($locales !== null) {
            $locales = Lists::uniqueStrings($locales);

            if ($locales === null || $locales === [] || array_filter($locales, static fn(string $code): bool => preg_match(Locales::PATTERN, $code) !== 1) !== []) {
                $errors['locales'] = 'invalid';
                $locales = null;
            }
        }

        return new self($versions, $fields, $locales);
    }
}
