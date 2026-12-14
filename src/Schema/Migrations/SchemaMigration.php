<?php

declare(strict_types=1);

namespace Croon\Schema\Migrations;

use Croon\Validation\ValidationFailed;
use DateTimeImmutable;
use DateTimeZone;
use JsonSerializable;

/**
 * An explicit schema migration: the ordered steps that decide what happens
 * to stored content when a change touches it (a field converted, its
 * translation turned on or off, a model deleted with its records). The
 * installation that made the change writes it to `schema/migrations/`,
 * where it travels with the schema files, and every other installation
 * runs it once, before applying the files. `fromHash` and `toHash` are the
 * schema hashes before and after the change where it was written: kept
 * for the record, never checked, since each step checks the definition it
 * expects instead (see `MigrationPlanner`).
 */
final readonly class SchemaMigration implements JsonSerializable
{
    /** `20261121T214500Z-1a2b3c4d`: when it was made, in UTC, and 8 random hex digits. */
    public const string ID_PATTERN = '/^(\d{8}T\d{6}Z)-[0-9a-f]{8}$/D';

    /**
     * @param  string  $file  path under the schema folder, `migrations/{id}-{slug}.json`
     * @param  non-empty-list<MigrationStep>  $steps
     */
    public function __construct(
        public string $id,
        public string $file,
        public string $createdAt,
        public string $description,
        public ?string $fromHash,
        public ?string $toHash,
        public array $steps,
    ) {}

    /**
     * A new migration with ID `$id` (see `newId()`), named after its
     * description.
     *
     * @param  non-empty-list<MigrationStep>  $steps
     */
    public static function create(string $id, string $description, ?string $fromHash, ?string $toHash, array $steps): self
    {
        $slug = trim(substr(trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($description)), '-'), 0, 60), '-');
        $file = 'migrations/' . $id . ($slug === '' ? '' : '-' . $slug) . '.json';

        return new self($id, $file, self::createdAt($id), $description, $fromHash, $toHash, $steps);
    }

    /**
     * An ID for a migration made at `$at`: file names that start with it
     * sort in the order migrations were made.
     */
    public static function newId(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z') . '-' . bin2hex(random_bytes(4));
    }

    /**
     * Reads a migration file (`$file`, a path under the schema folder),
     * whose name must start with its ID.
     *
     * @throws ValidationFailed with keys as JSON paths of the file
     */
    public static function read(mixed $data, string $file): self
    {
        if (! is_array($data)) {
            throw new ValidationFailed(['id' => 'invalid']);
        }

        $errors = [];
        $id = is_string($data['id'] ?? null) && preg_match(self::ID_PATTERN, $data['id']) === 1 ? $data['id'] : null;
        $hash = static fn(string $key): bool => ($data[$key] ?? null) === null || (is_string($data[$key]) && preg_match('/^[0-9a-f]{64}$/D', $data[$key]) === 1);
        $steps = [];

        if ($id === null) {
            $errors['id'] = 'invalid';
        } elseif (! str_starts_with(basename($file), $id . '-') && basename($file) !== $id . '.json') {
            $errors['id'] = 'file_name_mismatch';
        }

        if (! is_string($data['createdAt'] ?? null) || DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $data['createdAt'], new DateTimeZone('UTC')) === false) {
            $errors['createdAt'] = 'invalid';
        }

        if (! is_string($data['description'] ?? null) || trim($data['description']) === '') {
            $errors['description'] = 'invalid';
        }

        foreach (['fromHash', 'toHash'] as $key) {
            if (! $hash($key)) {
                $errors[$key] = 'invalid';
            }
        }

        foreach (array_diff(array_map(strval(...), array_keys($data)), ['id', 'createdAt', 'description', 'fromHash', 'toHash', 'steps']) as $key) {
            $errors[$key] = 'unknown';
        }

        if (! is_array($data['steps'] ?? null) || $data['steps'] === [] || ! array_is_list($data['steps'])) {
            $errors['steps'] = 'invalid';
        } else {
            foreach ($data['steps'] as $index => $step) {
                try {
                    $steps[] = MigrationStep::read($step, $index);
                } catch (ValidationFailed $exception) {
                    $errors += $exception->errors;
                }
            }
        }

        $createdAt = $data['createdAt'] ?? null;
        $description = $data['description'] ?? null;

        if ($errors !== [] || $id === null || $steps === [] || ! is_string($createdAt) || ! is_string($description)) {
            throw new ValidationFailed($errors);
        }

        return new self(
            $id,
            $file,
            $createdAt,
            $description,
            is_string($data['fromHash'] ?? null) ? $data['fromHash'] : null,
            is_string($data['toHash'] ?? null) ? $data['toHash'] : null,
            $steps,
        );
    }

    /**
     * The file as written, keys in a fixed order.
     *
     * @return array{id: string, createdAt: string, description: string, fromHash: string|null, toHash: string|null, steps: list<MigrationStep>}
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'createdAt' => $this->createdAt,
            'description' => $this->description,
            'fromHash' => $this->fromHash,
            'toHash' => $this->toHash,
            'steps' => $this->steps,
        ];
    }

    /**
     * When a migration with ID `$id` was made, in ISO 8601.
     */
    private static function createdAt(string $id): string
    {
        $made = preg_match(self::ID_PATTERN, $id, $match) === 1
            ? DateTimeImmutable::createFromFormat('!Ymd\THis\Z', $match[1], new DateTimeZone('UTC'))
            : false;

        return $made === false ? '1970-01-01T00:00:00Z' : $made->format('Y-m-d\TH:i:s\Z');
    }
}
