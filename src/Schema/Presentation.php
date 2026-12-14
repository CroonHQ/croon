<?php

declare(strict_types=1);

namespace Croon\Schema;

use Croon\Schema\FieldTypes\FieldType;
use Croon\Validation\ValidationFailed;
use JsonSerializable;

/**
 * How the record editor shows a field: help text under it, a placeholder in
 * empty inputs, which of its type's editors it uses, how much of the row it
 * takes (`width`, in percent), and for slugs, a `prefix` shown before the
 * input (such as `products/`). It never changes the stored value.
 */
final readonly class Presentation implements JsonSerializable
{
    public const int MAXIMUM_PLACEHOLDER_LENGTH = 200;

    public const int MAXIMUM_PREFIX_LENGTH = 60;

    /** Types whose input shows a prefix. */
    public const array PREFIX_TYPES = ['slug'];

    /** Widths a field may take, in percent of the row. */
    public const array WIDTHS = [25, 33, 50, 66, 75, 100];

    public function __construct(
        public string $help,
        public string $placeholder,
        public string $editor,
        public int $width = 100,
        public string $prefix = '',
    ) {}

    /**
     * Reads the presentation of a field of `$type` with `$settings`, filling
     * in defaults: no help, placeholder, or prefix, the first editor of the
     * type for those settings, and the full width. Only types in
     * `PREFIX_TYPES` take a prefix. A field whose type is missing (`$type`
     * null) keeps the editor and prefix it has, unchecked, until its type
     * is back.
     *
     * @param  array<string, mixed>  $settings  normalized settings
     *
     * @throws ValidationFailed keyed by JSON path, such as `presentation.width`
     */
    public static function read(mixed $data, ?FieldType $type, array $settings): self
    {
        if (! is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new ValidationFailed(['presentation' => 'invalid']);
        }

        $errors = [];
        $help = self::text($data, 'help', SchemaReader::MAXIMUM_TEXT_LENGTH, $errors);
        $placeholder = self::text($data, 'placeholder', self::MAXIMUM_PLACEHOLDER_LENGTH, $errors);
        $prefix = self::text($data, 'prefix', self::MAXIMUM_PREFIX_LENGTH, $errors);
        $keys = ['help', 'placeholder', 'editor', 'width', ...($type === null || in_array($type->name(), self::PREFIX_TYPES, true) ? ['prefix'] : [])];
        $editors = $type?->editors($settings);
        $editor = $data['editor'] ?? $editors[0] ?? null;
        $width = $data['width'] ?? 100;

        if (! is_string($editor) || ($editors === null ? $editor === '' : ! in_array($editor, $editors, true))) {
            $errors['presentation.editor'] = 'invalid';
        }

        if (! in_array($width, self::WIDTHS, true)) {
            $errors['presentation.width'] = 'invalid';
        }

        foreach (array_keys($data) as $key) {
            if (! in_array($key, $keys, true)) {
                $errors["presentation.{$key}"] = 'unknown';
            }
        }

        if ($errors !== [] || ! is_string($editor) || ! is_int($width)) {
            throw new ValidationFailed($errors);
        }

        return new self($help, $placeholder, $editor, $width, $prefix);
    }

    /**
     * The prefix is left out when there is none, so fields that cannot have
     * one keep their stored shape.
     *
     * @return array{help: string, placeholder: string, editor: string, width: int, prefix?: string}
     */
    public function toArray(): array
    {
        return ['help' => $this->help, 'placeholder' => $this->placeholder, 'editor' => $this->editor, 'width' => $this->width]
            + ($this->prefix === '' ? [] : ['prefix' => $this->prefix]);
    }

    /**
     * @return array{help: string, placeholder: string, editor: string, width: int, prefix?: string}
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * @param  array<mixed>  $data
     * @param  array<string, string>  $errors
     */
    private static function text(array $data, string $key, int $maximum, array &$errors): string
    {
        $value = $data[$key] ?? '';

        if (! is_string($value)) {
            $errors["presentation.{$key}"] = 'invalid';

            return '';
        }

        if (mb_strlen(trim($value)) > $maximum) {
            $errors["presentation.{$key}"] = 'too_long';
        }

        return trim($value);
    }
}
