<?php

declare(strict_types=1);

namespace Croon\Operations\Connections;

use Croon\OAuth\RedirectUri;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Validation\Input;

/**
 * Judges the authorization request the page received and says who is
 * asking: the client's name and the host it will be sent back to, which
 * the person must see before they agree, and whether that host is this
 * very computer, where another program could pose as the client; and
 * where to send the browser if the person says no (`refusal`). A
 * request that is not right answers what is wrong, and the page sends
 * nobody anywhere.
 */
final readonly class PrepareConnection extends ConnectionOperation
{
    public function name(): string
    {
        return 'connections.prepare';
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Checks an OAuth authorization request and names the client that wants to be connected and where it would be sent back. For the panel\'s authorization page; only people may run it (`users_only`).',
            Shape::object(self::requestProperties()),
        );
    }

    public function parse(array $input): ConnectionRequestInput
    {
        $reader = new Input($input);
        $request = self::request($reader, $input);
        $reader->validate();

        return $request;
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof ConnectionRequest);
        $request = $input->input;

        return [
            'client' => ['name' => $input->client->name],
            'redirectHost' => RedirectUri::host($request->redirectUri),
            'loopback' => RedirectUri::loopback($request->redirectUri),
            'refusal' => $this->answer($request, ['error' => 'access_denied']),
        ];
    }
}
