<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

use Croon\Auth\Permission;
use Croon\Content\MissingTranslations;
use Croon\Operations\Description;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Schema\LiveSchema;
use Croon\Schema\Locales;
use Croon\Validation\ValidationFailed;

/**
 * Says what making a language (`code`) public would show: how many
 * published records in it, per model and with samples, have required
 * fields empty in it, which sites would show empty (or in the primary
 * language, for records written in it) until they are filled.
 * `locales.update` does not refuse to make it public; the panel asks
 * first. A code not yet in the schema counts the records that follow every
 * language or still list it.
 */
final readonly class CheckLocale implements Operation
{
    public function __construct(
        private LiveSchema $schema,
        private MissingTranslations $missing,
    ) {}

    public function name(): string
    {
        return 'locales.check';
    }

    public function permission(): Permission
    {
        return Permission::ManageSchema;
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Says what making a language public would show: how many published records lack required values in it, per model with samples. Changes nothing.',
            Shape::object([
                'code' => Shape::string('Language code, such as `en` or `pt-BR`.'),
            ]),
        );
    }

    public function parse(array $input): LocaleCodeInput
    {
        $code = $input['code'] ?? null;

        if (! is_string($code) || preg_match(Locales::PATTERN, $code) !== 1) {
            throw new ValidationFailed(['code' => $code === null ? 'required' : 'invalid']);
        }

        return new LocaleCodeInput($code);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof LocaleCodeInput);

        return ['code' => $input->code, ...$this->missing->inPublished($this->schema->load(), $input->code)];
    }
}
