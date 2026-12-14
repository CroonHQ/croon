<?php

declare(strict_types=1);

namespace Croon\Operations\Describe;

use Croon\Application;
use Croon\Auth\Authenticator;
use Croon\Operations\Catalog;
use Croon\Operations\ForPeople;
use Croon\Operations\Operation;

/**
 * The admin API as an OpenAPI 3.1 document, built from what the operations
 * say of themselves, so it is never written by hand and cannot fall behind
 * the code. Every operation is a `POST` to `/api/admin/{name}`; results are
 * described in the documentation, not here.
 */
final readonly class OpenApiDocument
{
    public function __construct(private Catalog $catalog) {}

    /**
     * @param  string  $baseUrl  where the installation is served, without a trailing slash
     * @return array<string, mixed>
     */
    public function toArray(string $baseUrl): array
    {
        $operations = $this->catalog->all();
        usort($operations, static fn(Operation $a, Operation $b): int => $a->name() <=> $b->name());
        $paths = [];

        foreach ($operations as $operation) {
            $paths['/api/admin/' . $operation->name()] = ['post' => self::operation($operation)];
        }

        return [
            'openapi' => '3.1.0',
            'info' => [
                'title' => 'Croon admin API',
                'version' => Application::VERSION,
                'description' => 'Every operation of this installation: the body of the request is the input of the operation, and the response is its result. An operation answers 403 to an actor whose role lacks its permission (`x-permission`), to a read-only token when it changes data (`x-changes-data`), and to any API token or connected agent when only a signed-in person runs it (`x-people-only`).',
            ],
            'servers' => [['url' => $baseUrl]],
            'security' => [['token' => []], ['session' => []]],
            'paths' => $paths,
            'components' => [
                'securitySchemes' => [
                    'token' => [
                        'type' => 'http',
                        'scheme' => 'bearer',
                        'description' => 'An API token created in the panel or with `tokens.create`.',
                    ],
                    'session' => [
                        'type' => 'apiKey',
                        'in' => 'cookie',
                        'name' => Authenticator::SESSION_COOKIE,
                        'description' => 'The session of a person signed in to the panel; requests must come from the same origin.',
                    ],
                ],
                'schemas' => [
                    'Problem' => [
                        'type' => 'object',
                        'description' => 'Problem details (RFC 9457) with the members of each error: `reason` for a refusal, `errors` for invalid input.',
                        'properties' => [
                            'type' => ['type' => 'string'],
                            'title' => ['type' => 'string'],
                            'status' => ['type' => 'integer'],
                            'detail' => ['type' => 'string'],
                            'reason' => ['type' => 'string'],
                            'errors' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
                        ],
                        'required' => ['type', 'title', 'status'],
                    ],
                ],
                'responses' => [
                    'Problem' => [
                        'description' => 'The operation did not run: invalid JSON or query (400), not signed in (401), refused (403), not found (404), in conflict with the current state (409), invalid input (422), throttled (429), or Croon is not installed or is being updated (503).',
                        'content' => ['application/problem+json' => ['schema' => ['$ref' => '#/components/schemas/Problem']]],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function operation(Operation $operation): array
    {
        $description = $operation->describe();

        return [
            'operationId' => $operation->name(),
            'tags' => [explode('.', $operation->name())[0]],
            'description' => $description->summary,
            'x-permission' => $operation->permission()?->value,
            'x-changes-data' => $operation->changesData(),
            'x-people-only' => $operation instanceof ForPeople,
            'requestBody' => [
                'required' => $description->input->requiredProperties() !== [],
                'content' => ['application/json' => ['schema' => $description->input->toArray()]],
            ],
            'responses' => [
                '200' => [
                    'description' => 'The result of the operation.',
                    'content' => ['application/json' => ['schema' => ['type' => 'object']]],
                ],
                'default' => ['$ref' => '#/components/responses/Problem'],
            ],
        ];
    }
}
