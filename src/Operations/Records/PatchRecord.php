<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

use Croon\Auth\ContentAction;
use Croon\Content\Record;
use Croon\Content\RecordLocales;
use Croon\Http\JsonBody;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Schema\Field;
use Croon\Schema\FieldTypes\ContainsBlocks;
use Croon\Schema\Locales;
use Croon\Schema\Model;
use Croon\Schema\Schema;
use Croon\Support\JsonObjects;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;

/**
 * Changes a few words of a record's draft (`id`) without sending its values
 * again: each of `edits` replaces the text `find`, which must occur exactly
 * once (`not_found` or `ambiguous` otherwise), with `replace`, in the text
 * at `field`, a place written as error keys write it (`body`, or inside
 * blocks `sections.2.heading`), in `locale` for a translated field. Edits
 * apply in order, so a later one sees what an earlier one wrote. The
 * values changed are then saved as `records.update` saves them, through the
 * same checks, rules, and log, with `publish` and `response` as there.
 * Matching is byte for byte, so an agent changes one word of a long text
 * without retyping the rest, and without the slips retyping brings: a
 * no-break space stays one. `version` is optional: a `find` already
 * fails when someone changed that text, but with it any change to the
 * draft since it was read refuses the edits (see
 * `RecordOperation::assertCurrent()`).
 */
final readonly class PatchRecord extends RecordOperation
{
    protected const array AGENT_DEFAULTS = ['response' => RecordResponse::Summary->value];

    /** The most edits one call makes. */
    public const int MAX_EDITS = 100;

    public function name(): string
    {
        return 'records.patch';
    }

    public function describe(): Description
    {
        return new Description(
            'Replaces short texts inside the draft values of a record, each `find` occurring exactly once in its field, and saves them as `records.update` does: use it to change a few words of a long text without sending it again.',
            Shape::object([
                'id' => Shape::uuid('ID of the record.'),
                'version' => self::versionShape(false),
                'edits' => Shape::list('The replacements, made in order, at most 100.', Shape::object([
                    'field' => Shape::string('API name of a text field of the record (`body`), or the place of one inside its blocks, as error keys write it (`sections.2.heading`).'),
                    'locale' => Shape::string('Language of the value, for a translated field only.')->optional(),
                    'find' => Shape::string('Text to replace, exactly as stored, which must occur exactly once in the value (`not_found`, `ambiguous`): include enough of its surroundings.'),
                    'replace' => Shape::string('Text to put in its place; empty removes it.'),
                ])),
                'publish' => Shape::boolean('True to publish the record once saved, which needs the publish action. False by default.')->optional(),
                'response' => self::responseShape(),
            ]),
        );
    }

    public function parse(array $input): PatchRecordInput
    {
        $reader = new Input($input);
        $id = $reader->uuid('id');
        $sent = $input['edits'] ?? null;
        $publish = $input['publish'] ?? false;
        $response = RecordResponse::fromInput($input);
        $errors = [];
        $edits = [];

        try {
            $reader->validate();
        } catch (ValidationFailed $exception) {
            $errors = $exception->errors;
        }

        if (! is_array($sent) || $sent === [] || ! array_is_list($sent)) {
            $errors['edits'] = $sent === null ? 'required' : 'invalid';
        } elseif (count($sent) > self::MAX_EDITS) {
            $errors['edits'] = 'too_many';
        } else {
            foreach ($sent as $index => $edit) {
                $parsed = self::edit($edit, "edits.{$index}", $errors);

                if ($parsed !== null) {
                    $edits[] = $parsed;
                }
            }
        }

        if (! is_bool($publish)) {
            $errors['publish'] = 'invalid';
        }

        $version = self::version($input, false, $errors);

        if ($response === null) {
            $errors['response'] = 'invalid';
        }

        if ($errors !== [] || $edits === [] || ! is_bool($publish) || $response === null) {
            throw new ValidationFailed($errors);
        }

        return new PatchRecordInput((string) $id, $edits, $publish, $response, $version);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof PatchRecordInput);
        [$record, $model, $schema] = $this->load($input->targetId, $context, ContentAction::Edit);
        $this->assertCurrent($record, $input->version, $context);

        if ($input->publish) {
            self::authorize($context, $model->id, ContentAction::Publish);
        }

        $values = $this->edited($record, $model, $schema, $input->edits);

        return $this->saveValues($record, $model, $schema, $values, $input->publish, $input->response, $context);
    }

    /**
     * The values the edits change, by API name and, for a translated field,
     * by language, as `records.update` takes them. They start from the
     * draft as `records.get` answers it, which is ready to send back, so a
     * value's other parts are sent as they are and do not change.
     *
     * @param  non-empty-list<TextEdit>  $edits
     * @return array<string, mixed>
     *
     * @throws ValidationFailed keyed by `edits.N.field`, `edits.N.locale`, or `edits.N.find`
     */
    private function edited(Record $record, Model $model, Schema $schema, array $edits): array
    {
        $draft = JsonObjects::members(JsonObjects::decode(
            json_encode($this->presenter->forEditor($record, $model, $schema)['draft'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            JsonBody::MAXIMUM_DEPTH,
        ));
        $draft = is_array($draft) ? $draft : [];
        $locales = RecordLocales::codes($record->draftLocales, $schema);
        $values = [];
        $errors = [];

        foreach ($edits as $index => $edit) {
            $key = "edits.{$index}";
            $field = self::field($model, $edit->path[0]);

            if ($field === null) {
                $errors["{$key}.field"] = 'unknown';

                continue;
            }

            $locale = $edit->locale;

            if ($field->localized && $locale === null) {
                $errors["{$key}.locale"] = 'required';

                continue;
            }

            if (! $field->localized && $locale !== null) {
                $errors["{$key}.locale"] = 'invalid';

                continue;
            }

            if ($locale !== null && ! in_array($locale, $locales, true)) {
                $errors["{$key}.locale"] = 'unknown_locale';

                continue;
            }

            $apiKey = $field->apiKey;
            $byLocale = is_array($values[$apiKey] ?? null) ? $values[$apiKey] : [];
            $current = $locale === null
                ? (array_key_exists($apiKey, $values) ? $values[$apiKey] : $draft[$apiKey] ?? null)
                : (array_key_exists($locale, $byLocale) ? $byLocale[$locale] : self::member($draft[$apiKey] ?? null, $locale));

            try {
                $changed = self::replaced($current, array_slice($edit->path, 1), $edit, $this->types->find($field->type) instanceof ContainsBlocks);
            } catch (ValidationFailed $exception) {
                foreach ($exception->errors as $name => $code) {
                    $errors["{$key}.{$name}"] = $code;
                }

                continue;
            }

            if ($locale === null) {
                $values[$apiKey] = $changed;
            } else {
                $values[$apiKey] = [...$byLocale, $locale => $changed];
            }
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return $values;
    }

    /**
     * `$value` with the text of its edit replaced at `$path` inside it. In
     * the value of a field that holds blocks (`$blocks`), a block
     * (`{id, type, values}`) is entered by the names of the fields among
     * its `values`, as error keys write them, so a field named `values`
     * is reached too; its `id` and `type` are not text to edit.
     *
     * @param  list<string>  $path
     *
     * @throws ValidationFailed `field` → `not_found` (nothing at the place), `not_text`; `find` → `not_found`, `ambiguous`
     */
    private static function replaced(mixed $value, array $path, TextEdit $edit, bool $blocks): mixed
    {
        if ($path === []) {
            if (! is_string($value)) {
                throw new ValidationFailed(['field' => $value === null ? 'not_found' : 'not_text']);
            }

            $count = substr_count($value, $edit->find);

            if ($count !== 1) {
                throw new ValidationFailed(['find' => $count === 0 ? 'not_found' : 'ambiguous']);
            }

            return substr_replace($value, $edit->replace, (int) strpos($value, $edit->find), strlen($edit->find));
        }

        $members = JsonObjects::members($value);

        if (! is_array($members)) {
            throw new ValidationFailed(['field' => 'not_found']);
        }

        $held = $members !== $value;
        $segment = array_shift($path);

        if ($blocks && ! $held && is_string($members['type'] ?? null) && is_array($members['values'] ?? null)) {
            if (in_array($segment, ['id', 'type'], true)) {
                throw new ValidationFailed(['field' => 'not_found']);
            }

            $fields = JsonObjects::members($members['values']);

            if (! is_array($fields) || ! array_key_exists($segment, $fields)) {
                throw new ValidationFailed(['field' => 'not_found']);
            }

            $fields[$segment] = self::replaced($fields[$segment], $path, $edit, $blocks);
            $members['values'] = $fields;

            return $members;
        }

        if (! array_key_exists($segment, $members)) {
            throw new ValidationFailed(['field' => 'not_found']);
        }

        $members[$segment] = self::replaced($members[$segment], $path, $edit, $blocks);

        return $held ? JsonObjects::hold((object) $members) : $members;
    }

    /**
     * The member `$key` of a value that is an object; null when it has none.
     */
    private static function member(mixed $value, string $key): mixed
    {
        $members = JsonObjects::members($value);

        return is_array($members) ? $members[$key] ?? null : null;
    }

    private static function field(Model $model, string $apiKey): ?Field
    {
        foreach ($model->fields as $field) {
            if ($field->apiKey === $apiKey) {
                return $field;
            }
        }

        return null;
    }

    /**
     * One edit of the input, or null when it is not one, with what is
     * wrong with it added to `$errors` under `$key`.
     *
     * @param  array<string, string>  $errors
     */
    private static function edit(mixed $edit, string $key, array &$errors): ?TextEdit
    {
        if (! is_array($edit) || ($edit !== [] && array_is_list($edit))) {
            $errors[$key] = 'invalid';

            return null;
        }

        $field = $edit['field'] ?? null;
        $locale = $edit['locale'] ?? null;
        $find = $edit['find'] ?? null;
        $replace = $edit['replace'] ?? null;
        $path = is_string($field) ? explode('.', $field) : [];
        $before = count($errors);

        if (! is_string($field) || in_array('', $path, true)) {
            $errors["{$key}.field"] = $field === null ? 'required' : 'invalid';
        }

        if ($locale !== null && (! is_string($locale) || preg_match(Locales::PATTERN, $locale) !== 1)) {
            $errors["{$key}.locale"] = 'invalid';
        }

        if (! is_string($find) || $find === '') {
            $errors["{$key}.find"] = $find === null || $find === '' ? 'required' : 'invalid';
        }

        if (! is_string($replace)) {
            $errors["{$key}.replace"] = $replace === null ? 'required' : 'invalid';
        }

        if (count($errors) > $before || $path === [] || ! is_string($find) || ! is_string($replace) || ($locale !== null && ! is_string($locale))) {
            return null;
        }

        return new TextEdit($path, $locale, $find, $replace);
    }
}
