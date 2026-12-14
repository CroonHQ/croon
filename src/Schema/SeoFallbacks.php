<?php

declare(strict_types=1);

namespace Croon\Schema;

use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\FieldTypes\LongTextFormat;
use Croon\Schema\FieldTypes\LongTextType;
use Croon\Schema\FieldTypes\MediaType;
use Croon\Schema\FieldTypes\TextType;
use Croon\Validation\ValidationFailed;
use JsonSerializable;

/**
 * Fields of a model whose values describe a record's page when its SEO
 * field leaves a part empty, before the project's SEO defaults: a
 * one-line text for the title, a text or plain long text for the
 * description, and a media or gallery field for the sharing image. Each
 * is a field ID, or null.
 */
final readonly class SeoFallbacks implements JsonSerializable
{
    public const array PARTS = ['title', 'description', 'image'];

    public function __construct(
        public ?string $title = null,
        public ?string $description = null,
        public ?string $image = null,
    ) {}

    /**
     * Reads the fallbacks from decoded JSON (a schema file or operation
     * input): `{title, description, image}`, each optional, a field ID of
     * `$model` of a type that fits the part, or null.
     *
     * @throws ValidationFailed keyed by JSON path, such as `seoFallbacks.title`
     */
    public static function read(mixed $data, Model $model, FieldTypes $types): self
    {
        if (! is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new ValidationFailed(['seoFallbacks' => 'invalid']);
        }

        $errors = [];
        $ids = [];

        foreach (self::PARTS as $part) {
            $id = $data[$part] ?? null;
            $field = is_string($id) ? $model->field($id) : null;

            if ($id === null) {
                $ids[$part] = null;
            } elseif ($field === null) {
                $errors["seoFallbacks.{$part}"] = is_string($id) ? 'unknown_field' : 'invalid';
            } elseif ($types->provides($field) && ! self::fits($part, $field, $types)) {
                $errors["seoFallbacks.{$part}"] = 'invalid';
            } else {
                $ids[$part] = $field->id;
            }
        }

        foreach (array_keys($data) as $key) {
            if (! in_array($key, self::PARTS, true)) {
                $errors["seoFallbacks.{$key}"] = 'unknown';
            }
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return new self($ids['title'] ?? null, $ids['description'] ?? null, $ids['image'] ?? null);
    }

    /**
     * Whether a field can stand in for a part: titles are one line of
     * text, descriptions plain text on one or more lines (Markdown and
     * HTML would show their markup), and images come from media fields.
     */
    public static function fits(string $part, Field $field, FieldTypes $types): bool
    {
        $type = $types->find($field->type);

        return match ($part) {
            'title' => $type instanceof TextType,
            'description' => $type instanceof TextType
                || ($type instanceof LongTextType && LongTextFormat::tryFrom(is_string($field->settings['format'] ?? null) ? $field->settings['format'] : '') === LongTextFormat::Plain),
            'image' => $type instanceof MediaType,
            default => false,
        };
    }

    /**
     * The fallbacks without field `$id`, as when it is deleted or no longer
     * fits its part; null when none is left.
     */
    public function without(string $id): ?self
    {
        return self::orNull(new self(
            $this->title === $id ? null : $this->title,
            $this->description === $id ? null : $this->description,
            $this->image === $id ? null : $this->image,
        ));
    }

    /**
     * The fallbacks without the parts `$field` no longer fits, as when it
     * is converted to another type; null when none is left.
     */
    public function fitting(Field $field, FieldTypes $types): ?self
    {
        $keep = static fn(?string $id, string $part): ?string => $id === $field->id && ! self::fits($part, $field, $types) ? null : $id;

        return self::orNull(new self($keep($this->title, 'title'), $keep($this->description, 'description'), $keep($this->image, 'image')));
    }

    /**
     * The fallbacks, or null when they name no field, as files leave them out.
     */
    public static function orNull(self $fallbacks): ?self
    {
        return $fallbacks->title === null && $fallbacks->description === null && $fallbacks->image === null ? null : $fallbacks;
    }

    /**
     * Canonical form, always every part, in this order.
     *
     * @return array{title: string|null, description: string|null, image: string|null}
     */
    public function toArray(): array
    {
        return ['title' => $this->title, 'description' => $this->description, 'image' => $this->image];
    }

    /**
     * @return array{title: string|null, description: string|null, image: string|null}
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
