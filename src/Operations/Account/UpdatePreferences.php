<?php

declare(strict_types=1);

namespace Croon\Operations\Account;

use Croon\Operations\Description;
use Croon\Operations\LogsItself;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Users\PreferenceChanges;
use Croon\Users\Preferences;

/**
 * Changes some of the signed-in person's preferences; keys left out keep
 * their value. See `PreferenceChanges` for what each one takes. Personal,
 * so the operation log records only its unexpected failures.
 */
final readonly class UpdatePreferences extends PreferencesOperation implements LogsItself
{
    public function name(): string
    {
        return 'account.preferences.update';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Changes some of the signed-in person\'s preferences; keys left out keep their value, and `language`, `clock24`, and `timeZone` take null to follow the browser again. API tokens are refused with `users_only`.',
            Shape::object([
                'theme' => Shape::enum('Colour theme of the panel.', ['system', 'light', 'dark'])->optional(),
                'language' => Shape::enum('Language of the panel, or null to follow the browser.', Preferences::LANGUAGES)->nullable()->optional(),
                'dateFormat' => Shape::enum('Order of day, month, and year: `dmy`, `mdy`, or `ymd`.', ['dmy', 'mdy', 'ymd'])->optional(),
                'clock24' => Shape::boolean('True for a 24-hour clock, false for 12-hour, or null to follow the browser.')->nullable()->optional(),
                'timeZone' => Shape::string('IANA time zone name such as `Europe/Madrid`, or null to follow the browser.')->nullable()->optional(),
                'listColumns' => Shape::map(
                    'Columns of the record lists, by model ID; a model set to null goes back to its own columns.',
                    Shape::object([
                        'fields' => Shape::list('IDs of the fields to show as columns, at most 50.', Shape::string('Field ID.'))->optional(),
                        'languages' => Shape::boolean('Show the languages column. True by default.')->optional(),
                        'status' => Shape::boolean('Show the status column. True by default.')->optional(),
                        'updated' => Shape::boolean('Show the last updated column. True by default.')->optional(),
                    ])->nullable(),
                )->optional(),
            ]),
        );
    }

    public function parse(array $input): PreferenceChanges
    {
        return PreferenceChanges::read($input);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof PreferenceChanges);

        return ['preferences' => $this->preferences->update($context->personId(), $input)->toArray()];
    }
}
