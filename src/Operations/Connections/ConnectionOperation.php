<?php

declare(strict_types=1);

namespace Croon\Operations\Connections;

use Croon\Auth\Permission;
use Croon\OAuth\OAuthClients;
use Croon\OAuth\RedirectUri;
use Croon\Operations\ForPeople;
use Croon\Operations\OperationContext;
use Croon\Operations\PreparesAhead;
use Croon\Operations\Shape;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;

/**
 * What the operations of the authorization page share. The page receives
 * an OAuth authorization request in its address and hands it over as it
 * came; these operations judge it. Any person may run them, since anyone
 * may connect an agent that works as they do, and no API token may: an
 * agent cannot connect another.
 */
abstract readonly class ConnectionOperation implements ForPeople, PreparesAhead
{
    /**
     * @param  string  $issuer  the address of this installation, which the client checks answers came from
     * @param  string  $resource  the address of the MCP endpoint, which connections are for
     */
    public function __construct(
        protected OAuthClients $clients,
        protected string $issuer,
        protected string $resource,
    ) {}

    /**
     * The address that sends a browser back to the client with an
     * answer: what the answer holds, the `state` as it came, and `iss`.
     *
     * @param  array<string, string>  $answer
     */
    protected function answer(ConnectionRequestInput $input, array $answer): string
    {
        $query = $answer + ($input->state === '' ? [] : ['state' => $input->state]) + ['iss' => $this->issuer];

        return $input->redirectUri . (str_contains($input->redirectUri, '?') ? '&' : '?') . http_build_query($query, encoding_type: PHP_QUERY_RFC3986);
    }

    public function permission(): ?Permission
    {
        return null;
    }

    /**
     * The parameters of an authorization request, as the page received
     * them.
     *
     * @return array<string, Shape>
     */
    protected static function requestProperties(): array
    {
        return [
            'clientId' => Shape::string('`client_id`: an ID registered here, or the HTTPS address of the client\'s metadata document.', maxLength: RedirectUri::MAX_LENGTH),
            'redirectUri' => Shape::string('`redirect_uri`: one of the addresses the client registered.', maxLength: RedirectUri::MAX_LENGTH),
            'responseType' => Shape::enum('`response_type`.', ['code']),
            'codeChallenge' => Shape::string('`code_challenge`: the SHA-256 of the client\'s verifier, in base64url.', maxLength: 128),
            'codeChallengeMethod' => Shape::enum('`code_challenge_method`.', ['S256']),
            'state' => Shape::string('`state`, returned to the client as it came.', maxLength: 1000)->optional(),
            'resource' => Shape::string('`resource`: the address of this installation\'s MCP endpoint.', maxLength: RedirectUri::MAX_LENGTH)->optional(),
        ];
    }

    /**
     * Reads the request's parameters; what the client and the endpoint
     * must match is checked when the operation runs.
     *
     * @param  array<mixed>  $input
     */
    protected static function request(Input $reader, array $input): ConnectionRequestInput
    {
        $clientId = $reader->text('clientId', RedirectUri::MAX_LENGTH);
        $redirectUri = $reader->text('redirectUri', RedirectUri::MAX_LENGTH);
        $reader->matching('responseType', '/^code$/D');
        $challenge = $reader->matching('codeChallenge', '/^[A-Za-z0-9_-]{43,128}$/D');
        $reader->matching('codeChallengeMethod', '/^S256$/D');
        $state = $reader->optionalText('state', 1000);
        $resource = $reader->optionalText('resource', RedirectUri::MAX_LENGTH);

        return new ConnectionRequestInput($clientId, $redirectUri, $challenge, is_string($input['state'] ?? null) ? $input['state'] : $state, $resource);
    }

    /**
     * Finds the client a request comes from, once the request is one
     * this installation can answer: a known client, an address it
     * registered, and this installation's MCP endpoint as what it wants
     * to reach. Before the transaction, since a client known by its
     * metadata document may have to be read over the network; what was
     * read is kept even if the request is then refused, as the document
     * itself was right.
     *
     * @throws ValidationFailed `clientId: unknown`, `redirectUri: mismatch`, `resource: mismatch`
     */
    public function prepare(object $input, OperationContext $context): ConnectionRequest
    {
        assert($input instanceof ConnectionRequestInput);
        $context->personId();
        $client = $this->clients->find($input->clientId, $context->now) ?? throw new ValidationFailed(['clientId' => 'unknown']);

        if (! RedirectUri::matches($input->redirectUri, $client->redirectUris) || ! RedirectUri::valid($input->redirectUri)) {
            throw new ValidationFailed(['redirectUri' => 'mismatch']);
        }

        if ($input->resource !== '' && rtrim($input->resource, '/') !== $this->resource) {
            throw new ValidationFailed(['resource' => 'mismatch']);
        }

        return new ConnectionRequest($input, $client);
    }
}
