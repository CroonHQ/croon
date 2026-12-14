<?php

declare(strict_types=1);

namespace Croon\Auth;

use Croon\Extension\RecordWriteRule;
use Croon\Schema\Field;
use Croon\Schema\Model;

/**
 * Keeps a role limited to some languages to their values: it changes
 * values and adds or removes languages only within its content scope's
 * languages, and values every language shares only when it edits them all.
 */
final readonly class LanguageScope implements RecordWriteRule
{
    public function allowsValue(Actor $actor, Model $model, Field $field, ?string $locale): bool
    {
        return $actor->access->scope->editsLocale($locale);
    }

    public function allowsLocale(Actor $actor, Model $model, ?string $locale): bool
    {
        return $actor->access->scope->editsLocale($locale);
    }
}
