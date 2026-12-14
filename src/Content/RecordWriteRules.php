<?php

declare(strict_types=1);

namespace Croon\Content;

use Croon\Auth\Actor;
use Croon\Extension\ExtensionServices;
use Croon\Extension\RecordHolder;
use Croon\Extension\RecordWriteGuard;
use Croon\Extension\RecordWriteRule;
use Croon\Schema\Field;
use Croon\Schema\Model;

/**
 * Every registered record write rule, asked as one: a change passes only
 * when none of them refuses it; and every record write guard, which may
 * keep a record to the person editing it.
 */
final readonly class RecordWriteRules
{
    /**
     * @param  list<RecordWriteRule>  $rules
     * @param  list<RecordWriteGuard>  $guards
     */
    public function __construct(private array $rules, private array $guards = []) {}

    /**
     * Who holds the record when it is not `$actor`, by the first guard
     * that names someone; `$services` is read only when a guard is
     * registered.
     *
     * @param  callable(): ExtensionServices  $services
     */
    public function holder(Actor $actor, string $recordId, callable $services): ?RecordHolder
    {
        foreach ($this->guards as $guard) {
            $holder = $guard->holder($actor, $recordId, $services());

            if ($holder !== null) {
                return $holder;
            }
        }

        return null;
    }

    /**
     * Whether `$actor` may change the values of `$field` in `$locale`, or
     * with null, its values shared by every language.
     */
    public function allowsValue(Actor $actor, Model $model, Field $field, ?string $locale): bool
    {
        foreach ($this->rules as $rule) {
            if (! $rule->allowsValue($actor, $model, $field, $locale)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether `$actor` may add `$locale` to a record of `$model` or remove
     * it; null asks about following every language.
     */
    public function allowsLocale(Actor $actor, Model $model, ?string $locale): bool
    {
        foreach ($this->rules as $rule) {
            if (! $rule->allowsLocale($actor, $model, $locale)) {
                return false;
            }
        }

        return true;
    }
}
