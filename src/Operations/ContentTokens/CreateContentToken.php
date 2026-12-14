<?php

declare(strict_types=1);

namespace Croon\Operations\ContentTokens;

use Croon\Operations\Description;
use Croon\Operations\ForPeople;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Validation\Input;

/**
 * Creates a content token for a site (`name`, `preview` to also read drafts)
 * and returns its secret, which is never shown again. Only people with
 * full content access create tokens, and a token stops working while its
 * creator is not active.
 */
final readonly class CreateContentToken extends ContentTokenOperation implements ForPeople
{
    public function name(): string
    {
        return 'contentTokens.create';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Creates a content token for a site to read the Content API and returns its secret, shown only this once. Needs full content access (every model and language) and a person, not an API token.',
            Shape::object([
                'name' => Shape::string('Name that tells the token apart in the panel, such as the site that uses it.', maxLength: 100),
                'preview' => Shape::boolean('True for a token that also reads drafts. False by default.')->optional(),
            ]),
        );
    }

    public function parse(array $input): CreateContentTokenInput
    {
        $reader = new Input($input);
        $name = $reader->text('name', maxLength: 100);
        $preview = $reader->bool('preview');
        $reader->validate();

        return new CreateContentTokenInput($name, $preview);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof CreateContentTokenInput);

        $creator = $context->personId();
        self::requireFullContent($context);
        [$token, $secret] = $this->tokens->create($input->name, $input->preview, $creator);

        return ['token' => $token->toArray(), 'secret' => $secret];
    }
}
