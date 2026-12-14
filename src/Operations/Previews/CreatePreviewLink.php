<?php

declare(strict_types=1);

namespace Croon\Operations\Previews;

use Croon\Auth\Permission;
use Croon\Content\RecordLocales;
use Croon\Content\RecordRepository;
use Croon\Content\Version;
use Croon\Operations\Description;
use Croon\Operations\Operation;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationContext;
use Croon\Operations\ResourceNotFound;
use Croon\Operations\Shape;
use Croon\Previews\PreviewCredentials;
use Croon\Previews\PreviewEntry;
use Croon\Previews\PreviewSettings;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\FieldTypes\SlugType;
use Croon\Schema\LiveSchema;
use Croon\Schema\Locales;
use Croon\Schema\ModelKind;
use Croon\Support\Timestamp;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;

/**
 * The link that opens a record's draft on the site (`id`, and `locale`,
 * the primary language by default): the site's preview entry address with
 * the record's model API name, ID, language, and slug in that language,
 * and a preview credential for the actor, which reads drafts of the models
 * their role reads for an hour. The site builds the page's address from
 * them with its own routes. Only for records of a model with a slug field
 * or a singleton (`409 no_page`), once previews are set up
 * (`409 previews_off`).
 */
final readonly class CreatePreviewLink implements Operation
{
    public function __construct(
        private LiveSchema $schema,
        private RecordRepository $records,
        private FieldTypes $types,
        private PreviewSettings $settings,
        private PreviewCredentials $credentials,
    ) {}

    public function name(): string
    {
        return 'previews.link';
    }

    public function permission(): Permission
    {
        return Permission::ManageContent;
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            "Returns the link that opens a record's draft on the site, with a preview credential for the actor that expires in an hour. Refuses with `no_page` for a model without a slug field that is not a singleton, and with `previews_off` when previews are not set up.",
            Shape::object([
                'id' => Shape::uuid('ID of the record.'),
                'locale' => Shape::string('Language code of the record to preview, such as `en`; the primary language by default.')->nullable()->optional(),
            ]),
        );
    }

    public function parse(array $input): CreatePreviewLinkInput
    {
        $reader = new Input($input);
        $id = $reader->uuid('id');
        $errors = [];
        $locale = $input['locale'] ?? null;

        try {
            $reader->validate();
        } catch (ValidationFailed $exception) {
            $errors = $exception->errors;
        }

        if ($locale !== null && (! is_string($locale) || preg_match(Locales::PATTERN, $locale) !== 1)) {
            $errors['locale'] = 'invalid';
        }

        if ($errors !== [] || ($locale !== null && ! is_string($locale))) {
            throw new ValidationFailed($errors);
        }

        return new CreatePreviewLinkInput((string) $id, $locale);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof CreatePreviewLinkInput);
        $record = $this->records->find($input->id);

        $schema = $this->schema->load();
        $model = $record === null ? null : $schema->model($record->modelId);

        // A record of a model the actor cannot read, or a form's submission, which has no page, is answered as missing, as everywhere.
        if ($record === null || $model === null || $model->kind->holdsSubmissions() || ! $context->actor->access->scope->reads($record->modelId)) {
            throw new ResourceNotFound(sprintf('Record "%s" does not exist.', $input->id));
        }

        $locale = $input->locale ?? $schema->primaryLocale();

        if ($schema->locale($locale) === null || ! RecordLocales::includes($record->locales(Version::Draft), $locale, $schema)) {
            throw new ValidationFailed(['locale' => 'invalid']);
        }

        $slugField = null;

        foreach ($model->fields as $field) {
            if ($this->types->find($field->type) instanceof SlugType) {
                $slugField = $field;

                break;
            }
        }

        if ($slugField === null && $model->kind !== ModelKind::Singleton) {
            throw new OperationConflict('no_page');
        }

        $entryUrl = $this->settings->entryUrl() ?? throw new OperationConflict('previews_off');
        $value = $slugField === null ? null : ($record->values(Version::Draft) ?? [])[$slugField->id] ?? null;
        $slug = $slugField?->localized === true && is_array($value) ? $value[$locale] ?? null : $value;
        $issued = $this->credentials->issue($context->actor);

        return [
            'url' => PreviewEntry::link($entryUrl, [
                'model' => $model->apiKey,
                'id' => $record->id,
                'locale' => $locale,
                'slug' => is_string($slug) && $slug !== '' ? $slug : null,
                'token' => $issued['credential'],
            ]),
            'expiresAt' => Timestamp::format($issued['expiresAt']),
        ];
    }
}
