<?php

declare(strict_types=1);

namespace Croon\Users;

use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\LiveSchema;
use Croon\Schema\SchemaInvalid;

/**
 * Reads and changes a person's preferences, always as they apply to the
 * current schema: columns of models and fields that are gone are left out,
 * and dropped from storage on the next change.
 */
final readonly class PersonalPreferences
{
    public function __construct(
        private PreferencesRepository $preferences,
        private LiveSchema $schema,
        private FieldTypes $types,
    ) {}

    public function get(string $userId): Preferences
    {
        return $this->current($this->preferences->find($userId));
    }

    public function update(string $userId, PreferenceChanges $changes): Preferences
    {
        $updated = $this->current($changes->applyTo($this->preferences->find($userId)));
        $this->preferences->save($userId, $updated);

        return $updated;
    }

    /**
     * A schema that cannot be read leaves the columns as they are: the
     * panel resolves them against the models it can show.
     */
    private function current(Preferences $preferences): Preferences
    {
        try {
            return $preferences->forSchema($this->schema->load(), $this->types);
        } catch (SchemaInvalid) {
            return $preferences;
        }
    }
}
