<?php

declare(strict_types=1);

namespace Croon\Tests\Support;

use Croon\Auth\Actor;
use Croon\Extension\Extension;
use Croon\Extension\RecordWriteRule;
use Croon\Extension\Registry;
use Croon\Schema\Field;
use Croon\Schema\Model;

/**
 * A package whose record write rule refuses every change to a field with
 * the API name `$apiKey`, in any model, block models included, as Pro's
 * rule does for its fields on a domain its activation does not cover.
 */
final readonly class LockedFieldPackage implements Extension, RecordWriteRule
{
    public function __construct(private string $apiKey) {}

    public function register(Registry $registry): void
    {
        $registry->addRecordWriteRule($this);
    }

    public function allowsValue(Actor $actor, Model $model, Field $field, ?string $locale): bool
    {
        return $field->apiKey !== $this->apiKey;
    }

    public function allowsLocale(Actor $actor, Model $model, ?string $locale): bool
    {
        return true;
    }
}
