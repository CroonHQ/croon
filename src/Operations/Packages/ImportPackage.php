<?php

declare(strict_types=1);

namespace Croon\Operations\Packages;

use Croon\Jobs\JobRepository;
use Croon\Operations\Description;
use Croon\Operations\Destructive;
use Croon\Operations\OperationContext;
use Croon\Operations\ResourceNotFound;
use Croon\Operations\Shape;
use Croon\Packages\PackageImport;
use Croon\Packages\PackagePart;
use Croon\Packages\PackageStore;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;

/**
 * Confirms an inspected import (`id`, the job `packages.inspect` started)
 * after its preview: `parts`, those to take (`project`, `content`,
 * `people`, `secrets`; all the package has when left out), `password` for
 * people and secrets, `confirmation`, the project's name typed in
 * production, and `reimport`, true to take again a part of a package
 * imported before. `packages.run` then imports it, batch by batch. See
 * `PackageImport` for what each part does and its conflicts; the project
 * settings are taken only by those with the project permission.
 */
final readonly class ImportPackage extends PackageOperation implements Destructive
{
    public function __construct(
        private JobRepository $jobs,
        private PackageStore $store,
        private PackageImport $import,
    ) {}

    public function name(): string
    {
        return 'packages.import';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Confirms an inspected import after its preview and returns the `job`; `packages.run` then imports it batch by batch. Project settings are taken only by those with the project permission.',
            Shape::object([
                'id' => Shape::uuid('ID of the job `packages.inspect` started.'),
                'parts' => Shape::list('Parts to take; all the package has when left out.', Shape::enum('Part of the package.', ['project', 'content', 'people', 'secrets']))->optional(),
                'password' => Shape::string('Password of the package, for people and secrets.', maxLength: 1024)->nullable()->optional(),
                'confirmation' => Shape::string('The project\'s name, typed to confirm an import in production.', maxLength: 1024)->nullable()->optional(),
                'reimport' => Shape::boolean('True to take again a part of a package imported before. False by default.')->optional(),
            ]),
        );
    }

    public function consequence(object $input, OperationContext $context): string
    {
        assert($input instanceof ImportPackageInput);
        $job = self::packageJob($this->jobs, $this->store, $input->id, $context->actor);

        if ($job->kind !== PackageImport::KIND) {
            throw new ResourceNotFound(sprintf('Package import "%s" does not exist.', $input->id));
        }

        $package = self::package($this->store, is_string($job->input['file'] ?? null) ? $job->input['file'] : '', $context->actor);
        $parts = $input->parts !== [] ? $input->parts : PackagePart::containedIn($package->contains);
        $taken = array_map(static fn(PackagePart $part): string => match ($part) {
            PackagePart::Project => 'the schema and project settings',
            PackagePart::Content => 'the records and media',
            PackagePart::People => 'the users and roles',
            PackagePart::Secrets => 'the webhooks and API tokens',
        }, $parts);
        $last = array_pop($taken);

        return sprintf(
            'import the package “%s” (from “%s”), taking %s',
            $package->file,
            $package->origin['name'],
            $taken === [] ? ($last ?? 'nothing') : implode(', ', $taken) . ' and ' . $last,
        );
    }

    public function parse(array $input): ImportPackageInput
    {
        $reader = new Input($input);
        $id = $reader->uuid('id');
        $reimport = $reader->bool('reimport');
        $errors = [];
        $parts = [];

        try {
            $reader->validate();
        } catch (ValidationFailed $exception) {
            $errors = $exception->errors;
        }

        $listed = $input['parts'] ?? [];

        foreach (is_array($listed) && array_is_list($listed) ? $listed : [null] as $name) {
            $part = is_string($name) ? PackagePart::tryFrom($name) : null;

            if ($part === null) {
                $errors['parts'] = 'invalid';
            } elseif (! in_array($part, $parts, true)) {
                $parts[] = $part;
            }
        }

        foreach (['password', 'confirmation'] as $key) {
            if (($input[$key] ?? null) !== null && (! is_string($input[$key]) || strlen($input[$key]) > 1024)) {
                $errors[$key] = 'invalid';
            }
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        $password = $input['password'] ?? null;
        $confirmation = $input['confirmation'] ?? null;

        return new ImportPackageInput((string) $id, $parts, is_string($password) ? $password : null, is_string($confirmation) ? $confirmation : null, $reimport);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof ImportPackageInput);
        $job = self::packageJob($this->jobs, $this->store, $input->id, $context->actor, lock: true);

        if ($job->kind !== PackageImport::KIND) {
            throw new ResourceNotFound(sprintf('Package import "%s" does not exist.', $input->id));
        }

        $confirmed = $this->import->confirm($job, $input->parts, $input->password, $input->confirmation, $input->reimport, $context->actor);

        return ['job' => $this->jobs->save($confirmed)->toArray()];
    }
}
