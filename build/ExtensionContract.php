<?php

declare(strict_types=1);

namespace Croon\Build;

/**
 * The extension contract by name (see https://croon.dev/docs/extensions › Compatibility):
 * the interfaces a package implements or calls, the classes it makes or
 * reads with the members promised of each, and the enums. The contract
 * test compares their signatures with a saved list, and the extension kit
 * writes PHP stubs of them for authors' editors and analysis
 * (`ContractStubs`).
 */
final readonly class ExtensionContract
{
    /**
     * The interfaces of the extension contract (see https://croon.dev/docs/extensions),
     * which a package implements or calls, with the optional capabilities of field
     * types and operations. Within a major version it only grows, so Pro
     * keeps working with every later Community release of that version.
     */
    public const array INTERFACES = [
        \Croon\Extension\Extension::class,
        \Croon\Extension\Registry::class,
        \Croon\Extension\RecordWriteRule::class,
        \Croon\Extension\RecordWriteGuard::class,
        \Croon\Extension\RoleLanguages::class,
        \Croon\Extension\TeamAccess::class,
        \Croon\Extension\People::class,
        \Croon\Extension\FieldConditions::class,
        \Croon\Extension\LoadsExtensions::class,
        \Croon\Extension\PublicHttp::class,
        \Croon\Extension\PublicEndpoint::class,
        \Croon\Extension\AnswersTooLarge::class,
        \Croon\Extension\ExtensionServices::class,
        \Croon\Extension\PublicServices::class,
        \Croon\Extension\PublicRecords::class,
        \Croon\Extension\PublicThrottle::class,
        \Croon\Extension\PrivateFiles::class,
        \Croon\Extension\ExtensionMail::class,
        \Croon\Extension\ExtensionSettings::class,
        \Croon\Extension\Signer::class,
        \Croon\Extension\RecordWatcher::class,
        \Croon\Extension\Housekeeping::class,
        \Croon\Schema\FieldTypes\FieldType::class,
        \Croon\Schema\FieldTypes\AlwaysAnswered::class,
        \Croon\Schema\FieldTypes\ContainsBlocks::class,
        \Croon\Schema\FieldTypes\DeclaresSiteTypes::class,
        \Croon\Schema\FieldTypes\DescribesPage::class,
        \Croon\Schema\FieldTypes\FitsForms::class,
        \Croon\Schema\FieldTypes\OnlyInForms::class,
        \Croon\Schema\FieldTypes\MakesSamples::class,
        \Croon\Schema\FieldTypes\NamesCopies::class,
        \Croon\Schema\FieldTypes\ReferencesAssets::class,
        \Croon\Schema\FieldTypes\ReferencesRecords::class,
        \Croon\Schema\FieldTypes\SampleSource::class,
        \Croon\Schema\FieldTypes\ServesList::class,
        \Croon\Schema\FieldTypes\ServesRecordLink::class,
        \Croon\Schema\FieldTypes\SiteTypeNames::class,
        \Croon\Schema\FieldTypes\TypedForSites::class,
        \Croon\Operations\Operation::class,
        \Croon\Operations\Destructive::class,
        \Croon\Operations\ForPeople::class,
        \Croon\Operations\LogsItself::class,
        \Croon\Operations\MasksLoggedInput::class,
        \Croon\Operations\PreparesAhead::class,
        \Croon\Operations\RecordsRejection::class,
        \Croon\Schema\Conversions\Converter::class,
        \Croon\Schema\Conversions\RecordModels::class,
        \Croon\Schema\Validations\Validation::class,
        \Croon\Database\Migration::class,
    ];

    /**
     * The interfaces above that Croon implements and packages only call,
     * which may gain methods. A package implements the others, so a new
     * method on one would break the packages already released.
     */
    public const array IMPLEMENTED_BY_CROON = [
        \Croon\Extension\Registry::class,
        \Croon\Extension\People::class,
        \Croon\Extension\PublicHttp::class,
        \Croon\Extension\ExtensionServices::class,
        \Croon\Extension\PublicServices::class,
        \Croon\Extension\PublicRecords::class,
        \Croon\Extension\PublicThrottle::class,
        \Croon\Extension\PrivateFiles::class,
        \Croon\Extension\ExtensionMail::class,
        \Croon\Extension\ExtensionSettings::class,
        \Croon\Extension\Signer::class,
        \Croon\Schema\FieldTypes\SampleSource::class,
        \Croon\Schema\FieldTypes\SiteTypeNames::class,
        \Croon\Schema\Conversions\RecordModels::class,
    ];

    /**
     * The classes extensions construct or call the static methods of: every
     * public member is part of the contract, the constructor too.
     */
    public const array MADE_BY_EXTENSIONS = [
        \Croon\Extension\MailFailed::class,
        \Croon\Extension\PublicAnswer::class,
        \Croon\Extension\RecordHolder::class,
        \Croon\Extension\ScopedRegistry::class,
        \Croon\Operations\Description::class,
        \Croon\Operations\NoInput::class,
        \Croon\Operations\OperationConflict::class,
        \Croon\Operations\OperationDenied::class,
        \Croon\Operations\ResourceNotFound::class,
        \Croon\Operations\Roles\RoleInput::class,
        \Croon\Operations\Shape::class,
        \Croon\Schema\Conversions\ConvertedValue::class,
        \Croon\Schema\FieldTypes\AssetRules::class,
        \Croon\Schema\FieldTypes\IndexValue::class,
        \Croon\Schema\FieldTypes\Settings::class,
        \Croon\Seo\SeoValue::class,
        \Croon\Support\Slugifier::class,
        \Croon\Validation\Input::class,
        \Croon\Validation\ValidationFailed::class,
    ];

    /**
     * The classes Croon makes and extensions read, whose constructors are not
     * part of the contract: every public member (`null`), or of those that do
     * more for the core, the members extensions may use.
     */
    public const array MADE_BY_CROON = [
        \Croon\Auth\Access::class => ['permissions', 'scope', 'permits', 'reachesAllContent', 'reachesAllForms'],
        \Croon\Auth\Actor::class => ['SYSTEM_ID', 'type', 'id', 'name', 'email', 'role', 'readOnly', 'access', 'creatorRole', 'can'],
        \Croon\Auth\ContentScope::class => ['models', 'locales', 'forms', 'reachesAllContent', 'reachesAllForms', 'allows', 'reads', 'allowsForm', 'readsForm', 'editsLocale'],
        \Croon\Content\Record::class => ['id', 'modelId', 'draft', 'published', 'createdAt', 'updatedAt', 'publishedAt', 'draftLocales', 'publishedLocales', 'createdBy', 'updatedBy', 'firstPublishedAt', 'position', 'sample'],
        \Croon\Content\RecordChange::class => null,
        \Croon\Database\Connection::class => ['driver', 'table', 'createIndex', 'addColumn', 'widenColumn', 'folded', 'binaryCollation', 'documentType', 'tableOptions', 'execute', 'fetchAll', 'fetchValue', 'afterCommit', 'transaction'],
        \Croon\Extension\Contract::class => null,
        \Croon\Extension\ImageCopy::class => null,
        \Croon\Extension\InstalledExtension::class => null,
        \Croon\Extension\PrivateFile::class => null,
        \Croon\Extension\PublicRequest::class => null,
        \Croon\Extension\PublicResponse::class => null,
        \Croon\Extension\PublicUpload::class => null,
        \Croon\Extension\SubmissionRefused::class => null,
        \Croon\Operations\OperationContext::class => ['actor', 'now', 'http', 'services', 'read', 'personId'],
        \Croon\Schema\Condition::class => ['field', 'values'],
        \Croon\Schema\Field::class => ['id', 'apiKey', 'type', 'label', 'required', 'localized', 'default', 'settings', 'validations', 'presentation', 'condition', 'generation', 'hasValidation'],
        \Croon\Schema\FieldTypes\BlockInstance::class => null,
        \Croon\Schema\FieldTypes\Toolbar::class => ['OPTIONS', 'DEFAULT'],
        \Croon\Schema\Generation::class => ['fields', 'instruction', 'limit'],
        \Croon\Schema\Ids::class => ['MODEL_PATTERN', 'FIELD_PATTERN', 'SECTION_PATTERN'],
        \Croon\Schema\Layout::class => ['items', 'hasSections', 'fieldIds', 'groups', 'groupOf'],
        \Croon\Schema\Locale::class => ['code', 'name', 'status', 'isPublic'],
        \Croon\Schema\Model::class => ['id', 'apiKey', 'kind', 'label', 'description', 'fields', 'layout', 'personalData', 'publicRead', 'titleField', 'publishOnSave', 'field', 'hasConditions'],
        \Croon\Schema\Presentation::class => ['help', 'placeholder', 'editor', 'width', 'prefix'],
        \Croon\Schema\Schema::class => ['locales', 'primaryLocale', 'localeCodes', 'publicLocaleCodes', 'locale', 'modelByApiKey', 'models', 'model'],
        \Croon\Schema\Section::class => ['id', 'kind', 'label', 'items', 'condition', 'fieldIds'],
        \Croon\Users\Roles::class => ['idPattern'],
        \Croon\Users\User::class => ['MAXIMUM_TEXT_LENGTH'],
    ];

    /**
     * The enums of the contract, with their cases: none is removed, and any of
     * them may gain one.
     */
    public const array ENUMS = [
        \Croon\Auth\ActorType::class,
        \Croon\Auth\ContentAction::class,
        \Croon\Auth\Permission::class,
        \Croon\Config\DatabaseDriver::class,
        \Croon\Content\ChangeOrigin::class,
        \Croon\Content\RecordChangeKind::class,
        \Croon\Media\AssetKind::class,
        \Croon\Schema\Conversions\ValueOutcome::class,
        \Croon\Schema\FieldTypes\IndexKind::class,
        \Croon\Schema\LocaleStatus::class,
        \Croon\Schema\ModelKind::class,
        \Croon\Schema\SectionKind::class,
    ];
}
