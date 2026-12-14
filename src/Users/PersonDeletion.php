<?php

declare(strict_types=1);

namespace Croon\Users;

use Croon\Auth\ActorType;
use Croon\Database\Connection;
use Croon\Schema\CanonicalJson;
use JsonException;

/**
 * What deleting a person does beyond their own account, which
 * `UserRepository::erase()` empties. History is never reassigned: it
 * keeps their ID and loses the name it stored, in its own columns and in
 * the jobs that copy it there, and the operation log forgets the input
 * that held their email or profile. What still runs in their
 * name, their API and content tokens and the publications they planned,
 * goes to another active person, or else the tokens are revoked and the
 * publications fail when due, as a deactivated planner's do. What was
 * theirs alone, their preferences and agent connections, goes. Runs in
 * the operation's transaction.
 */
final readonly class PersonDeletion
{
    /** History tables that store the name their actor had at the time. */
    private const array NAMED_HISTORY = ['operation_log', 'schema_applications', 'schema_migrations', 'schema_seeders', 'package_imports'];

    /** What the operation log keeps of an input that named a deleted person. */
    public const string ERASED_INPUT = '{"erased":true}';

    /** Tables of tokens, which stop working once their creator is not active. */
    private const array TOKENS = ['api_tokens', 'content_tokens'];

    public function __construct(private Connection $connection) {}

    /**
     * What still runs in each person's name, by person ID: the tokens
     * they created, and the publications they planned that have not
     * failed. People with neither are left out.
     *
     * @return array<string, array{tokens: int, schedules: int}>
     */
    public function handovers(): array
    {
        $handovers = [];

        foreach (self::TOKENS as $table) {
            foreach ($this->connection->fetchAll('SELECT created_by AS person, COUNT(*) AS total FROM ' . $this->connection->table($table) . ' GROUP BY created_by') as $row) {
                self::add($handovers, $row, 'tokens');
            }
        }

        $planned = $this->connection->fetchAll(
            'SELECT actor_id AS person, COUNT(*) AS total FROM ' . $this->connection->table('record_schedules')
            . ' WHERE actor_type = :user AND failed_at IS NULL GROUP BY actor_id',
            ['user' => ActorType::User->value],
        );

        foreach ($planned as $row) {
            self::add($handovers, $row, 'schedules');
        }

        return $handovers;
    }

    /**
     * Hands over or ends what runs in the person's name, ends what was
     * theirs alone, and takes their name and email out of history.
     *
     * @param  string|null  $heir  ID of the active person who takes over their tokens and planned publications; null revokes the tokens
     */
    public function clear(User $person, ?string $heir): void
    {
        $id = $person->id;

        foreach (self::TOKENS as $table) {
            $this->connection->execute(
                $heir === null
                    ? 'DELETE FROM ' . $this->connection->table($table) . ' WHERE created_by = :id'
                    : 'UPDATE ' . $this->connection->table($table) . ' SET created_by = :heir WHERE created_by = :id',
                ['id' => $id] + ($heir === null ? [] : ['heir' => $heir]),
            );
        }

        if ($heir !== null) {
            $this->connection->execute(
                'UPDATE ' . $this->connection->table('record_schedules')
                . ' SET actor_id = :heir WHERE actor_type = :user AND actor_id = :id AND failed_at IS NULL',
                ['heir' => $heir, 'user' => ActorType::User->value, 'id' => $id],
            );
        }

        foreach (['agent_connections', 'oauth_codes', 'user_preferences'] as $table) {
            $this->connection->execute('DELETE FROM ' . $this->connection->table($table) . ' WHERE user_id = :id', ['id' => $id]);
        }

        foreach (self::NAMED_HISTORY as $table) {
            $this->connection->execute(
                'UPDATE ' . $this->connection->table($table) . ' SET actor_name = :name WHERE actor_id = :id',
                ['name' => '', 'id' => $id],
            );
        }

        $this->unnameJobs($id);
        $this->eraseLoggedInput($person);
    }

    /**
     * Jobs keep the name of whoever started them, to write it into history
     * as they go; an empty one is written from now on. A new revision makes
     * a batch that read the job before this refuse to save it back
     * (`job_changed`), name and all.
     */
    private function unnameJobs(string $id): void
    {
        $jobs = $this->connection->fetchAll(
            'SELECT id, data FROM ' . $this->connection->table('jobs') . ' WHERE created_by = :id',
            ['id' => $id],
        );

        foreach ($jobs as $job) {
            if (! is_string($job['id'] ?? null)) {
                continue;
            }

            try {
                $data = is_string($job['data']) ? json_decode($job['data'], true, 512, JSON_THROW_ON_ERROR) : null;
            } catch (JsonException) {
                continue;
            }

            if (! is_array($data) || ! is_array($data['actor'] ?? null) || ($data['actor']['id'] ?? null) !== $id) {
                continue;
            }

            $data['actor']['name'] = '';
            $this->connection->execute(
                'UPDATE ' . $this->connection->table('jobs') . ' SET data = :data, revision = revision + 1 WHERE id = :id',
                ['data' => CanonicalJson::encode((object) $data), 'id' => $job['id']],
            );
        }
    }

    /**
     * Inputs the operation log stored with the person's email, such as
     * their invitation, and their own profile changes, which held their
     * name and email (`account.profile.update` up to 0.8.12).
     */
    private function eraseLoggedInput(User $person): void
    {
        $this->connection->execute(
            'UPDATE ' . $this->connection->table('operation_log') . ' SET input = :erased'
            . " WHERE (actor_id = :id AND operation IN ('profile.update', 'account.profile.update')) OR input LIKE :email ESCAPE '!'",
            [
                'erased' => self::ERASED_INPUT,
                'id' => $person->id,
                'email' => '%' . strtr($person->email, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%',
            ],
        );
    }

    /**
     * @param  array<string, array{tokens: int, schedules: int}>  $handovers
     * @param  array<string, mixed>  $row
     * @param  'tokens'|'schedules'  $kind
     */
    private static function add(array &$handovers, array $row, string $kind): void
    {
        if (is_string($row['person'] ?? null) && is_numeric($row['total'] ?? null)) {
            $handovers[$row['person']] ??= ['tokens' => 0, 'schedules' => 0];
            $handovers[$row['person']][$kind] += (int) $row['total'];
        }
    }
}
