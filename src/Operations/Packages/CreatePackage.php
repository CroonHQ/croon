<?php

declare(strict_types=1);

namespace Croon\Operations\Packages;

use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationDenied;
use Croon\Operations\PreparesAhead;
use Croon\Operations\Shape;
use Croon\Packages\PackageBuilder;
use Croon\Packages\PackageOptions;
use Croon\Packages\PackageRelease;
use Croon\Packages\PackageType;
use Croon\Packages\PasswordBox;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;

/**
 * Starts an export: `type` (`project`, `content`, or `complete`), and for
 * content, `media` (the media library's originals, true by default) and
 * `personalData` (records of models marked as holding personal data). A
 * complete package needs a `password` of at least ten characters
 * (`too_short`), which the installer asks for to start a new installation
 * from it and which seals the `users` and `secrets` it may hold; it may
 * also carry the signed Croon `release` that installs a new server from
 * it, true by default (`release_unavailable` when the release feed offers
 * none).
 * It is made by `packages.run`, batch by batch, one at a time with
 * backups (`backup_running`). Only types the actor handles may be made
 * (`forbidden`, see `PackageType::handledBy()`).
 */
final readonly class CreatePackage extends PackageOperation implements PreparesAhead
{
    public function __construct(
        private PackageBuilder $builder,
        private PackageRelease $release,
    ) {}

    public function name(): string
    {
        return 'packages.create';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Starts an export of a `project`, `content`, or `complete` package and returns the `job`; `packages.run` makes it batch by batch, one at a time with backups (`backup_running`). Only types the actor handles may be made (`forbidden`).',
            Shape::object([
                'type' => Shape::enum('What the package holds: the schema and settings, the content, or both with optional people and secrets.', ['project', 'content', 'complete']),
                'media' => Shape::boolean('For content, true to include the media library\'s originals. True by default.')->optional(),
                'personalData' => Shape::boolean('For content, true to include records of models marked as holding personal data. False by default.')->optional(),
                'users' => Shape::boolean('For a complete package, true to include people, sealed with `password`. False by default.')->optional(),
                'secrets' => Shape::boolean('For a complete package, true to include secrets, sealed with `password`. False by default.')->optional(),
                'release' => Shape::boolean('For a complete package, true to carry the signed Croon release, so the single-file installer installs a new server from the package alone. True by default.')->optional(),
                'password' => Shape::string('For a complete package, required: at least 10 characters. The installer asks for it to start a new installation from the package, and it seals people and secrets.', maxLength: 1024)->optional(),
            ]),
        );
    }

    public function parse(array $input): CreatePackageInput
    {
        $reader = new Input($input);
        $type = $reader->enum('type', PackageType::class);
        $media = $reader->bool('media', true);
        $users = $reader->bool('users');
        $secrets = $reader->bool('secrets');
        $personalData = $reader->bool('personalData');
        $release = $reader->bool('release', true);
        $password = $input['password'] ?? null;
        $errors = [];

        try {
            $reader->validate();
        } catch (ValidationFailed $exception) {
            $errors = $exception->errors;
        }

        if (! $type instanceof PackageType) {
            $errors['type'] ??= 'required';
        } elseif (($users || $secrets) && $type !== PackageType::Complete) {
            $errors[$users ? 'users' : 'secrets'] = 'invalid';
        }

        $complete = $type === PackageType::Complete;

        if ($complete) {
            if (! is_string($password) || $password === '') {
                $errors['password'] = 'required';
            } elseif (mb_strlen($password) < PasswordBox::PASSWORD_MIN_LENGTH) {
                $errors['password'] = 'too_short';
            } elseif (strlen($password) > 1024) {
                $errors['password'] = 'too_long';
            }
        }

        if ($errors !== [] || ! $type instanceof PackageType) {
            throw new ValidationFailed($errors);
        }

        return new CreatePackageInput(
            new PackageOptions($type, $type->hasContent() && $media, $users, $secrets, $type->hasContent() && $personalData, $complete && $release),
            $complete && is_string($password) ? $password : null,
        );
    }

    /**
     * Chooses the release a complete package carries from the release feed,
     * a request over the network that must not keep the transaction open.
     */
    public function prepare(object $input, OperationContext $context): CreatePackageInput
    {
        assert($input instanceof CreatePackageInput);
        self::ensureHandled($input, $context);

        return $input->options->release ? new CreatePackageInput($input->options, $input->password, $this->release->choose()) : $input;
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof CreatePackageInput);
        self::ensureHandled($input, $context);

        $prunes = array_values(array_filter(PackageType::cases(), static fn(PackageType $type): bool => $type->handledBy($context->actor->access)));

        return ['job' => $this->builder->start($input->options, $input->password, $input->release, $context->actor->id, $prunes, $context->now, $context->actor->access->reachesAllForms())->toArray()];
    }

    /**
     * @throws OperationDenied `forbidden` for a type the actor does not handle
     */
    private static function ensureHandled(CreatePackageInput $input, OperationContext $context): void
    {
        if (! $input->options->type->handledBy($context->actor->access)) {
            throw new OperationDenied('forbidden');
        }
    }
}
