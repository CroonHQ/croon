<?php

declare(strict_types=1);

namespace Croon\Tests\Support;

use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Validation\ValidationFailed;
use stdClass;

/**
 * An operation of `FormsPackage` that uses what operations of packages
 * are given: it keeps `note` as a setting and as a secret of the package
 * `test`, and answers them read back, the panel's address of `forms`, the
 * installation's of a media file, whether a signature it made verifies,
 * and the forms the schema has.
 */
final readonly class RememberOperation implements Operation
{
    public function name(): string
    {
        return 'testForms.remember';
    }

    public function permission(): Permission
    {
        return Permission::ManageProject;
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description('Keeps a note as a setting and a secret of the test package.', Shape::object([
            'note' => Shape::string('What to keep.'),
        ]));
    }

    public function parse(array $input): stdClass
    {
        if (! is_string($input['note'] ?? null)) {
            throw new ValidationFailed(['note' => 'required']);
        }

        return (object) ['note' => $input['note']];
    }

    public function execute(object $input, OperationContext $context): array
    {
        $note = $input instanceof stdClass && is_string($input->note ?? null) ? $input->note : '';
        $services = $context->services();
        $settings = $services->settings('test');
        $settings->set('note', ['text' => $note]);
        $settings->setSecret('key', $note);
        $signer = $services->signer();

        return [
            'note' => $settings->get('note'),
            'secret' => $settings->secret('key'),
            'panelUrl' => $services->panelUrl('forms'),
            'installationUrl' => $services->installationUrl('media/a/r1/photo.jpg'),
            'verified' => $signer->verify('payload', $signer->sign('payload', 60)),
            'forms' => $services->schema()->formModelIds(),
        ];
    }
}
