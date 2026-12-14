<?php

declare(strict_types=1);

namespace Croon\Content;

use Closure;

/**
 * Which version of its records each model shows to a reader of the Content
 * API: published versions, drafts of every model (a preview token), or
 * drafts only of the models a person's role reads and published versions
 * of the rest (a preview credential), so a previewed page renders whole
 * without showing drafts the panel would not show that person.
 */
final readonly class Versions
{
    /**
     * @param  Closure(string): bool  $drafts  whether a model, by ID, shows its drafts
     */
    private function __construct(private Closure $drafts) {}

    public static function published(): self
    {
        return new self(static fn(string $modelId): bool => false);
    }

    public static function drafts(): self
    {
        return new self(static fn(string $modelId): bool => true);
    }

    /**
     * @param  callable(string): bool  $drafts  whether a model, by ID, shows its drafts
     */
    public static function draftsOf(callable $drafts): self
    {
        return new self($drafts(...));
    }

    /** The version a model's records show. */
    public function of(string $modelId): Version
    {
        return ($this->drafts)($modelId) ? Version::Draft : Version::Published;
    }
}
