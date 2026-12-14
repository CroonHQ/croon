<?php

declare(strict_types=1);

namespace Croon\Content;

use Croon\Database\Connection;

/**
 * Who created or edited records, by the actor IDs stored with them: a
 * person by name, or an API token, whose name is only shown to those who
 * manage tokens. Actors that no longer exist are left out, so readers show
 * nobody rather than a stale name.
 */
final readonly class ActorNames
{
    public function __construct(private Connection $connection) {}

    /**
     * The people and API tokens with these IDs, as `{type, name}`: a token's
     * name is null without `$tokenNames`.
     *
     * @param  list<string>  $ids
     * @return array<string, array{type: string, name: string|null}>
     */
    public function find(array $ids, bool $tokenNames): array
    {
        $ids = array_values(array_unique($ids));

        if ($ids === []) {
            return [];
        }

        $parameters = [];

        foreach ($ids as $index => $id) {
            $parameters["actor{$index}"] = $id;
        }

        $in = ':' . implode(', :', array_keys($parameters));
        $actors = [];

        // An agent that signed in acts as a token, under its client's name.
        foreach (['users' => ['user', 'name'], 'api_tokens' => ['token', 'name'], 'agent_connections' => ['token', 'client_name']] as $table => [$type, $column]) {
            foreach ($this->connection->fetchAll("SELECT id, {$column} AS name FROM " . $this->connection->table($table) . " WHERE id IN ({$in})", $parameters) as $row) {
                if (is_string($row['id'] ?? null) && is_string($row['name'] ?? null)) {
                    $actors[$row['id']] = ['type' => $type, 'name' => $type === 'user' || $tokenNames ? $row['name'] : null];
                }
            }
        }

        return $actors;
    }
}
