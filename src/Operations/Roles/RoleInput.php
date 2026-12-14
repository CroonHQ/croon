<?php

declare(strict_types=1);

namespace Croon\Operations\Roles;

use Croon\Auth\ContentAction;
use Croon\Auth\ContentScope;
use Croon\Auth\Permission;
use Croon\Operations\Shape;
use Croon\Schema\Ids;
use Croon\Schema\Locales;
use Croon\Support\Lists;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;

/**
 * Validated input of `roles.create` and `roles.update`: `name` (up to 100
 * characters), `description` (up to 500, optional), `permissions` (names
 * a custom role may grant), and with `content.manage`, `scope`:
 * `{models, locales}`, each null for all, or else a list of
 * `{modelId, actions}` and a list of language codes. Whether models exist,
 * and whether the role may have the languages (`pro_required` without
 * Croon Pro, see `RoleAdministration`), is checked when the role is saved.
 */
final readonly class RoleInput
{
    public const int NAME_MAX_LENGTH = 100;

    public const int DESCRIPTION_MAX_LENGTH = 500;

    /**
     * @param  list<Permission>  $permissions
     */
    public function __construct(
        public ?string $id,
        public string $name,
        public string $description,
        public array $permissions,
        public ContentScope $scope,
    ) {}

    /**
     * The properties of the input of `roles.create` and `roles.update`.
     *
     * @return array<string, Shape>
     */
    public static function properties(): array
    {
        return [
            'name' => Shape::string('Name of the role.', maxLength: self::NAME_MAX_LENGTH),
            'description' => Shape::string('What the role is for.', maxLength: self::DESCRIPTION_MAX_LENGTH)->optional(),
            'permissions' => Shape::list(
                'Permissions the role grants.',
                Shape::enum('A permission.', ['tokens.manage', 'operations.view', 'schema.manage', 'content.manage', 'forms.manage', 'media.manage', 'project.note', 'ai.use', 'deploys.trigger']),
            )->optional(),
            'scope' => Shape::object([
                'models' => Shape::list(
                    'Models the role reaches with the actions allowed on each, or null for all models.',
                    Shape::object([
                        'modelId' => Shape::string('ID of the model.'),
                        'actions' => Shape::list('Actions allowed on the model.', Shape::enum('An action.', ['read', 'create', 'edit', 'publish', 'delete'])),
                    ]),
                )->nullable(),
                'locales' => Shape::list('Language codes whose values the role edits, or null for all languages. Setting a new list needs Croon Pro: without it, only null or, on an update, the role\'s current languages are accepted, and any other list is refused with `pro_required`.', Shape::string('Language code.'))->nullable(),
                'forms' => Shape::list(
                    'Forms whose submissions the role reaches with the actions allowed on each, or null for all forms.',
                    Shape::object([
                        'formId' => Shape::string('ID of the form (a model of kind `form`).'),
                        'actions' => Shape::list('Actions allowed on its submissions.', Shape::enum('An action.', ['read', 'delete'])),
                    ]),
                )->nullable()->optional(),
            ], 'Models and languages the role reaches, required with `content.manage`; and forms, required with `forms.manage`. Each part is ignored without its permission.')->optional(),
        ];
    }

    /**
     * @param  array<mixed>  $input
     *
     * @throws ValidationFailed
     */
    public static function read(array $input, bool $withId): self
    {
        $reader = new Input($input);
        $id = $withId ? $reader->uuid('id') : null;
        $name = $reader->text('name', self::NAME_MAX_LENGTH);
        $description = $reader->optionalText('description', self::DESCRIPTION_MAX_LENGTH);
        $errors = [];

        try {
            $reader->validate();
        } catch (ValidationFailed $exception) {
            $errors = $exception->errors;
        }

        $permissions = self::permissions($input['permissions'] ?? null, $errors);
        $content = in_array(Permission::ManageContent, $permissions, true);
        $forms = in_array(Permission::ManageForms, $permissions, true);
        $scope = $content || $forms
            ? self::scope($input['scope'] ?? null, $content, $forms, $errors)
            : ContentScope::everything();

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return new self($id, $name, $description, $permissions, $scope);
    }

    /**
     * @param  array<string, string>  $errors
     * @return list<Permission>
     */
    private static function permissions(mixed $value, array &$errors): array
    {
        $names = Lists::uniqueStrings($value ?? []);
        $permissions = array_map(Permission::tryFrom(...), $names ?? []);

        if ($names === null || in_array(null, $permissions, true)) {
            $errors['permissions'] = 'invalid';

            return [];
        }

        foreach ($permissions as $permission) {
            if (! $permission->grantableByCustomRoles()) {
                $errors['permissions'] = 'reserved';
            }
        }

        // The media library is read as part of content: managing it without reading it makes no sense.
        if (in_array(Permission::ManageMedia, $permissions, true) && ! in_array(Permission::ManageContent, $permissions, true)) {
            $errors['permissions'] = 'requires_content';
        }

        return $permissions;
    }

    /**
     * The scope of a role with the content permission (`$content`: models
     * and languages) or the forms permission (`$forms`: forms), or both;
     * the part a permission it lacks names is ignored and reaches all.
     *
     * @param  array<string, string>  $errors
     */
    private static function scope(mixed $value, bool $content, bool $forms, array &$errors): ContentScope
    {
        $contentKeys = ! $content || (is_array($value) && array_key_exists('models', $value) && array_key_exists('locales', $value));
        $formKeys = ! $forms || (is_array($value) && array_key_exists('forms', $value));

        if (! is_array($value) || ! $contentKeys || ! $formKeys) {
            $errors['scope'] = $value === null ? 'required' : 'invalid';

            return ContentScope::everything();
        }

        $models = $content ? self::entries($value['models'], 'modelId', ContentAction::cases(), 'scope.models', $errors) : null;
        $locales = $content && $value['locales'] !== null ? Lists::uniqueStrings($value['locales']) : null;

        if ($content && $value['locales'] !== null && ($locales === null || array_filter($locales, static fn(string $code): bool => preg_match(Locales::PATTERN, $code) !== 1) !== [])) {
            $errors['scope.locales'] = 'invalid';
        } elseif ($locales === []) {
            $errors['scope.locales'] = 'required';
        }

        $formScope = $forms ? self::entries($value['forms'], 'formId', [ContentAction::Read, ContentAction::Delete], 'scope.forms', $errors) : null;

        return ContentScope::of($models, $locales, $formScope);
    }

    /**
     * Entries of a scope part (`[{<key>: ID, actions: [...]}]`) as actions
     * by ID, each action among `$allowed`; null for every one. An error goes
     * under `$path`.
     *
     * @param  list<ContentAction>  $allowed
     * @param  array<string, string>  $errors
     * @return array<string, list<ContentAction>>|null
     */
    private static function entries(mixed $value, string $key, array $allowed, string $path, array &$errors): ?array
    {
        if ($value === null) {
            return null;
        }

        $byId = [];

        foreach (is_array($value) && array_is_list($value) ? $value : [false] as $entry) {
            $id = is_array($entry) ? $entry[$key] ?? null : null;
            $actions = is_array($entry) ? Lists::uniqueStrings($entry['actions'] ?? null) : null;
            $cases = array_map(ContentAction::tryFrom(...), $actions ?? []);

            if (! is_string($id) || preg_match(Ids::MODEL_PATTERN, $id) !== 1 || isset($byId[$id]) || $actions === null || $actions === [] || in_array(null, $cases, true) || array_filter($cases, static fn(?ContentAction $action): bool => ! in_array($action, $allowed, true)) !== []) {
                $errors[$path] = 'invalid';

                continue;
            }

            $byId[$id] = $cases;
        }

        if ($byId === [] && ! isset($errors[$path])) {
            $errors[$path] = 'required';
        }

        return $byId;
    }
}
