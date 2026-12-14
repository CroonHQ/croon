<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

use Croon\Schema\Ids;
use Croon\Validation\ValidationFailed;

/**
 * Input of a schema operation: the IDs it targets and the model or field
 * data it carries, in the same shape as the schema files.
 */
final readonly class SchemaInput
{
    public const string MODEL_ID = Ids::MODEL_PATTERN;

    public const string FIELD_ID = Ids::FIELD_PATTERN;

    /**
     * @param  array<string, string>  $ids  target IDs, such as `modelId`
     * @param  array<mixed>  $data  model or field properties
     */
    public function __construct(
        public array $ids,
        public array $data,
        public ?int $position = null,
    ) {}

    public function id(string $key): string
    {
        return $this->ids[$key] ?? '';
    }

    /**
     * Splits raw input into target IDs and data, checking the ID formats.
     *
     * @param  array<mixed>  $input
     * @param  array<string, string>  $idKeys  input key => pattern
     *
     * @throws ValidationFailed
     */
    public static function from(array $input, array $idKeys, bool $acceptsPosition = false): self
    {
        $errors = [];
        $ids = [];

        foreach ($idKeys as $key => $pattern) {
            $value = $input[$key] ?? null;

            if (! is_string($value) || preg_match($pattern, $value) !== 1) {
                $errors[$key] = $value === null ? 'required' : 'invalid';
            } else {
                $ids[$key] = $value;
            }

            unset($input[$key]);
        }

        $position = null;

        if ($acceptsPosition && array_key_exists('position', $input)) {
            $position = $input['position'];
            unset($input['position']);

            if (! is_int($position) || $position < 0) {
                $errors['position'] = 'invalid';
            }
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return new self($ids, $input, is_int($position) ? $position : null);
    }
}
