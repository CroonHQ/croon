<?php

declare(strict_types=1);

namespace Croon\Operations\Deploys;

use Croon\Operations\Description;
use Croon\Operations\MasksLoggedInput;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Support\Timestamp;

/**
 * Changes a deploy (`id`): the keys `deploys.create` takes, each optional;
 * those left out keep their value. The URL is sent only to change it (it
 * is never shown again); it is resolved again only when it or
 * `allowPrivateNetwork` changes.
 */
final readonly class UpdateDeploy extends DeployOperation implements MasksLoggedInput
{
    public function name(): string
    {
        return 'deploys.update';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Changes a deploy; keys left out keep their value. `url` is sent only to change it.',
            Shape::object([
                'id' => Shape::uuid('ID of the deploy.'),
                'name' => Shape::string('Name of the deploy.', maxLength: 100)->optional(),
                'url' => Shape::string('The build hook address; never shown again once saved.', maxLength: 2000)->optional(),
                'allowPrivateNetwork' => Shape::boolean('True lets the URL point to a private network address.')->optional(),
                'runOnPublish' => Shape::boolean('True runs it whenever what sites see changes, 30 seconds after the first change.')->optional(),
            ]),
        );
    }

    public function parse(array $input): DeployInput
    {
        return DeployInput::parse($input, true, $this->guard);
    }

    public function loggedInput(array $input): array
    {
        return DeployInput::masked($input);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof DeployInput);
        $before = $this->deploy((string) $input->id);
        $deploy = $input->applyTo($before, Timestamp::format($context->now));

        if ($input->url !== null || $deploy->allowPrivateNetwork !== $before->allowPrivateNetwork) {
            $this->check($deploy);
        }

        $this->deploys->save($deploy, $context->actor->id);

        return ['deploy' => $this->listed($deploy)];
    }
}
