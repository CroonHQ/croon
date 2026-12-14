<?php

declare(strict_types=1);

namespace Croon\Operations\Deploys;

use Croon\Deploys\Deploy;
use Croon\Operations\Description;
use Croon\Operations\MasksLoggedInput;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Support\Timestamp;
use Croon\Support\Uuid;

/**
 * Adds a deploy: `name`, `url` (the build hook), and optionally
 * `allowPrivateNetwork` and `runOnPublish`. The URL is checked as it
 * would be called.
 */
final readonly class CreateDeploy extends DeployOperation implements MasksLoggedInput
{
    public function name(): string
    {
        return 'deploys.create';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Adds a deploy, a build hook that rebuilds the site. The URL is checked as it would be called and refused when unsafe.',
            Shape::object([
                'name' => Shape::string('Name of the deploy.', maxLength: 100),
                'url' => Shape::string('The build hook address; never shown again once saved.', maxLength: 2000),
                'allowPrivateNetwork' => Shape::boolean('True lets the URL point to a private network address. False by default.')->optional(),
                'runOnPublish' => Shape::boolean('True runs it whenever what sites see changes (publish, unpublish, delete, move, scheduled publication), 30 seconds after the first change so a burst makes one build. False by default.')->optional(),
            ]),
        );
    }

    public function parse(array $input): DeployInput
    {
        return DeployInput::parse($input, false, $this->guard);
    }

    public function loggedInput(array $input): array
    {
        return DeployInput::masked($input);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof DeployInput);
        $now = Timestamp::format($context->now);
        $blank = new Deploy(Uuid::v7(), '', null, '', false, false, $now, $now);
        $deploy = $input->applyTo($blank, $now);
        $this->check($deploy);
        $this->deploys->save($deploy, $context->actor->id);

        return ['deploy' => $this->listed($deploy)];
    }
}
