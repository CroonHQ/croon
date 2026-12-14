<?php

declare(strict_types=1);

namespace Croon\Schema;

use Croon\Support\Lists;
use Croon\Validation\ValidationFailed;
use JsonSerializable;

/**
 * The order developers arrange models in, as the panel's Schema area
 * lists them: one list of IDs for the collections and singletons
 * (`models`) and another for the blocks (`blocks`). It is structure, kept
 * in `project.json` as `modelOrder`, so it travels with the project and
 * every installation lists models alike. A list stays out of the file
 * while it is API name order, so an installation nobody arranged keeps
 * that order and its files. The editorial menu has its own order.
 */
final readonly class ModelOrder implements JsonSerializable
{
    /** The keys of the two lists, in file order. */
    public const array LISTS = ['models', 'blocks'];

    /**
     * @param  list<string>  $models  collections and singletons, by ID
     * @param  list<string>  $blocks  blocks, by ID
     */
    public function __construct(
        public array $models = [],
        public array $blocks = [],
    ) {}

    /**
     * Reads the order from decoded JSON: an object with `models` and
     * `blocks`, each optional, as lists of distinct model IDs. Whether
     * those models exist is not checked here (see `within()`).
     *
     * @throws ValidationFailed `modelOrder: invalid` when it is no object, or keyed by list, such as `models: invalid`
     */
    public static function read(mixed $data): self
    {
        if (! is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new ValidationFailed(['modelOrder' => 'invalid']);
        }

        $errors = [];
        $lists = [];

        foreach (array_keys($data) as $key) {
            if (! in_array($key, self::LISTS, true)) {
                $errors[(string) $key] = 'unknown';
            }
        }

        foreach (self::LISTS as $key) {
            $ids = Lists::uniqueStrings($data[$key] ?? []);

            if ($ids === null || array_filter($ids, static fn(string $id): bool => preg_match(Ids::MODEL_PATTERN, $id) !== 1) !== []) {
                $errors[$key] = 'invalid';
            }

            $lists[$key] = $ids ?? [];
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return new self($lists['models'], $lists['blocks']);
    }

    /**
     * The same order with only the collections and singletons `$models`
     * in `models` and the blocks `$blocks` in `blocks`: models the schema
     * no longer has, or of the other kind (a file edited by hand), go.
     *
     * @param  list<string>  $models
     * @param  list<string>  $blocks
     */
    public function within(array $models, array $blocks): self
    {
        return new self(
            array_values(array_intersect($this->models, $models)),
            array_values(array_intersect($this->blocks, $blocks)),
        );
    }

    /**
     * The same order with the models each list leaves out at its end, in
     * the order given (API name order): a new model, or every model of a
     * list nobody arranged.
     *
     * @param  list<string>  $models
     * @param  list<string>  $blocks
     */
    public function completedWith(array $models, array $blocks): self
    {
        return new self(
            [...$this->models, ...array_values(array_diff($models, $this->models))],
            [...$this->blocks, ...array_values(array_diff($blocks, $this->blocks))],
        );
    }

    /**
     * The order as `project.json` keeps it: each list unless, completed,
     * it is the API name order `$models` or `$blocks` that it would be
     * without one.
     *
     * @param  list<string>  $models
     * @param  list<string>  $blocks
     */
    public function storedFor(array $models, array $blocks): self
    {
        $completed = $this->completedWith($models, $blocks);

        return new self(
            $completed->models === $models ? [] : $this->models,
            $completed->blocks === $blocks ? [] : $this->blocks,
        );
    }

    public function isEmpty(): bool
    {
        return $this->models === [] && $this->blocks === [];
    }

    /**
     * Canonical form: the lists that arrange anything, `models` first.
     *
     * @return array{models?: list<string>, blocks?: list<string>}
     */
    public function toArray(): array
    {
        $lists = [];

        if ($this->models !== []) {
            $lists['models'] = $this->models;
        }

        if ($this->blocks !== []) {
            $lists['blocks'] = $this->blocks;
        }

        return $lists;
    }

    /**
     * @return array{models?: list<string>, blocks?: list<string>}
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
